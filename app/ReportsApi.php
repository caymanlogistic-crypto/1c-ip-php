<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use Modules\Rental\{MonthlyRentInvoiceReport, VacantAreasReport, VariableExpenseAnalytics, VariableExpenseReport, VariableExpenses};
use RuntimeException;
use Throwable;

final class ReportsApi
{
    private const PREFIX = '/api/v1/reports';
    private const REPORTS = [
        'vacant-areas' => [
            'title' => 'Свободные площади',
            'schema_version' => 1,
            'parameters' => [],
            'authorize' => [VacantAreasReport::class,'authorize'],
            'generate' => [VacantAreasReport::class,'generate'],
        ],
        'variable-expenses' => [
            'title' => 'Переменные расходы',
            'schema_version' => 1,
            'parameters' => [VariableExpenseAnalytics::class,'parameters'],
            'scopes' => ['variable-expenses-part-one','variable-expenses-part-two'],
            'authorize' => [VariableExpenseReport::class,'authorize'],
            'generate' => [VariableExpenseAnalytics::class,'generateCombined'],
        ],
        'variable-expenses-part-one' => [
            'title' => 'Переменные расходы · часть 1',
            'schema_version' => 1,
            'parameters' => ['month'=>['default'=>VariableExpenses::MONTH,'values'=>[VariableExpenses::MONTH]],
                'source_basis'=>['default'=>'legacy','values'=>['legacy','onec','erp'],'optional'=>true],
                'amount_basis'=>['default'=>'gross','values'=>['gross','net'],'optional'=>true]],
            'authorize' => [VariableExpenseReport::class,'authorize'],
            'generate' => [VariableExpenseReport::class,'generate'],
        ],
        'variable-expenses-part-two' => [
            'title' => 'Переменные расходы · часть 2',
            'schema_version' => 1,
            'parameters' => [VariableExpenseReport::class,'partTwoParameters'],
            'authorize' => [VariableExpenseReport::class,'authorize'],
            'generate' => [VariableExpenseReport::class,'generatePartTwo'],
        ],
        'monthly-rent-invoices' => [
            'title' => 'Счета за аренду по месяцам',
            'schema_version' => 1,
            'parameters' => [MonthlyRentInvoiceReport::class,'parameters'],
            'authorize' => [MonthlyRentInvoiceReport::class,'authorize'],
            'generate' => [MonthlyRentInvoiceReport::class,'generate'],
        ],
    ];

    public static function handle(string $path,string $method,array $query): never
    {
        header('Cache-Control: no-store');
        if ($method !== 'GET') {
            header('Allow: GET');
            self::error(405,'method_not_allowed','Доступен только GET.');
        }
        try {
            $result = self::get($path,$query);
        } catch (Throwable $error) {
            $status = $error instanceof RuntimeException ? $error->getCode() : 0;
            $code = match ($status) {401=>'unauthorized',403=>'forbidden',404=>'report_not_found',422=>'invalid_parameters',default=>null};
            if ($code !== null) {
                if ($status === 401) header('WWW-Authenticate: Bearer realm="reports"');
                self::error($status,$code,$error->getMessage());
            }
            self::error(503,'report_unavailable','Отчёт временно недоступен.',SafeErrors::record($error));
        }
        Http::json($result);
    }

    private static function get(string $path,array $query): array
    {
        $credential = self::authenticate($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $db = DB::pdo();
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $actor = Auth::activeUser($credential['actor_id']);
            if (!$actor || (int)$actor['auth_version'] !== $credential['auth_version']) {
                self::unauthorized();
            }
            $now = new DateTimeImmutable();
            if ($path === self::PREFIX) {
                self::parameters($query,[]);
                $reports = [];
                foreach (self::REPORTS as $id=>$report) {
                    if (self::allowed($id,$report,$credential['reports'],$actor)) {
                        $reports[] = self::describe($id,$report,$now);
                    }
                }
                return ['api_version'=>1,'reports'=>$reports];
            }
            $id = substr($path,strlen(self::PREFIX)+1);
            $report = self::REPORTS[$id] ?? throw new RuntimeException('Отчёт не найден.',404);
            if (!self::allowed($id,$report,$credential['reports'],$actor)) {
                throw new RuntimeException('Нет доступа к этому отчёту.',403);
            }
            $parameters = self::parameters($query,self::parameterDefinitions($report,$now));
            return [
                'api_version'=>1,
                'report_id'=>$id,
                'schema_version'=>$report['schema_version'],
                'generated_at'=>$now->format(DATE_ATOM),
                'parameters'=>(object)$parameters,
                'data'=>($report['generate'])($now->format('Y-m-d'),$parameters,$actor),
            ];
        } finally {
            $db->rollBack();
        }
    }

    private static function describe(string $id,array $report,DateTimeImmutable $now): array
    {
        return ['id'=>$id,'title'=>$report['title'],'schema_version'=>$report['schema_version'],
            'url'=>self::PREFIX.'/'.$id,'parameters'=>(object)self::parameterDefinitions($report,$now)];
    }

    private static function parameterDefinitions(array $report,DateTimeImmutable $now): array
    {
        $definitions = $report['parameters'];
        $definitions = is_callable($definitions) ? $definitions($now) : $definitions;
        return $definitions + ['source_basis'=>['default'=>'legacy','values'=>['legacy','onec'],'optional'=>true]];
    }

    private static function parameters(array $query,array $definitions): array
    {
        if (array_diff_key($query,$definitions)) {
            throw new RuntimeException('Запрос содержит неизвестные параметры.',422);
        }
        $validated = [];
        foreach ($definitions as $key=>$rule) {
            if (!array_key_exists($key,$query) && ($rule['optional'] ?? false)) continue;
            $value = $query[$key] ?? $rule['default'];
            if (!is_string($value) || (isset($rule['values']) && !in_array($value,$rule['values'],true))) {
                throw new RuntimeException('Значение параметра не поддерживается.',422);
            }
            $validated[$key] = $value;
        }
        return $validated;
    }

    private static function allowed(string $id,array $report,array $scopes,array $actor): bool
    {
        if (array_diff($report['scopes']??[$id],$scopes)) return false;
        try {
            ($report['authorize'])($actor);
            return true;
        } catch (RuntimeException $error) {
            if ($error->getCode() === 403) return false;
            throw $error;
        }
    }

    private static function authenticate(string $authorization): array
    {
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/iD',$authorization,$matches)) self::unauthorized();
        $path = APP_ROOT.'/.local/reports-api.json';
        if (!is_file($path)) self::unauthorized();
        $json = file_get_contents($path);
        $config = $json === false ? null : json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($config['tokens'] ?? null) || !array_is_list($config['tokens'])) {
            throw new RuntimeException('Invalid reports API configuration.');
        }
        $hash = hash('sha256',$matches[1]);
        $credential = null;
        foreach ($config['tokens'] as $entry) {
            if (!is_string($entry['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$entry['sha256'])
                || !is_int($entry['actor_id'] ?? null) || $entry['actor_id'] < 1
                || !is_int($entry['auth_version'] ?? null) || $entry['auth_version'] < 0
                || !is_array($entry['reports'] ?? null) || !array_is_list($entry['reports'])) {
                throw new RuntimeException('Invalid reports API credential.');
            }
            if (hash_equals($entry['sha256'],$hash)) {
                if ($credential !== null) throw new RuntimeException('Duplicate reports API credential.');
                $credential = $entry;
            }
        }
        return $credential ?? self::unauthorized();
    }

    private static function unauthorized(): never
    {
        throw new RuntimeException('Требуется действующий токен отчётов.',401);
    }

    private static function error(int $status,string $code,string $message,?string $reference=null): never
    {
        $error = compact('code','message');
        if ($reference !== null) $error['reference'] = $reference;
        Http::json(['api_version'=>1,'error'=>$error],$status);
    }
}
