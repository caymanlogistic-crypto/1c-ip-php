<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB,SafeErrors};
use Modules\Integrations\{Support,YakovlevDiadocApi,YakovlevOnecHttpError,YakovlevSandbox,YakovlevTestProgress};
use PDO;
use RuntimeException;

final class VariableExpenseIssue
{
    public const START='invoice.variable-expenses-start';
    public const RESUME='invoice.variable-expenses-resume';
    public const ROLLBACK='invoice.variable-expenses-rollback';
    public const ACTIONS=[self::START,self::RESUME,self::ROLLBACK];
    public const START_MESSAGE='Выпуск счетов запущен.';
    private const FACT='rental_variable_expense_issue';
    public const LOCK='rental-variable-expense-issue';

    public static function current(PDO $db,VariableExpenseScope $scope=VariableExpenseScope::First): array
    {
        return UpdEvidence::fact($db,$scope->namespace(self::FACT),VariableExpenses::MONTH);
    }

    public static function busy(PDO $db,array $batch): bool
    {
        if (($batch['state'] ?? '')==='starting' && time()-(int)$batch['requested']<20) return true;
        $query=$db->prepare('SELECT IS_USED_LOCK(?)');
        $query->execute([self::LOCK]);
        return $query->fetchColumn()!==null;
    }

    public static function operationsBusy(PDO $db): bool
    {
        foreach (VariableExpenseScope::cases() as $scope) {
            if (self::busy($db,self::current($db,$scope)) || self::busy($db,VariableExpenseUpd::current($db,$scope))) return true;
        }
        return false;
    }

    public static function selection(array $groups,array $jobs,string $mode,int $party=0,?int $trialContract=null): array
    {
        if ($trialContract!==null) {
            if ($mode!=='one') return [];
            $groups=array_intersect_key($groups,[$trialContract=>true]);
        }
        $ready=array_filter($groups,static fn(array $group,int $id): bool=>$group['ready']
            && empty($group['invoice_profile_stale'])
            && (($group['type'] ?? null)!==VariableExpenseScope::Second->value || isset($group['invoice_lines']))
            && !isset($group['saved']['invoice_number']) && bccomp(VariableExpenses::confirmedAmount($group) ?? '0','0',2)>0
            && (!isset($jobs[$id]) || $jobs[$id]['state']==='rolled_back'),
            ARRAY_FILTER_USE_BOTH);
        if ($mode==='mass') return $ready;
        if (!in_array($mode,['one','five'],true)) throw new RuntimeException('Выберите способ выпуска счетов.',422);
        $parties=$mode==='one' ? [$party] : array_slice(array_unique(array_map(
            static fn(array $group): int=>(int)$group['contract']['party_id'],$ready)),0,5);
        if ($mode==='five' && count($parties)!==5) return [];
        return array_filter($ready,static fn(array $group): bool=>in_array((int)$group['contract']['party_id'],$parties,true));
    }

    public static function roomDays(array $group,array $shares): array
    {
        $rooms=array_filter($group['rooms'],static fn(array $room): bool=>
            bccomp(array_reduce($shares[$room['name']] ?? [],static fn(string $sum,array $share): string =>
                bcadd($sum,$share['amount'],2),'0.00'),'0',2)>0);
        return array_map(static fn(array $room): array=>$room['days'],$rooms);
    }

    public static function reserve(PDO $db,array $actor,string $action,array $input): array
    {
        $scope=VariableExpenseScope::fromInput($input['type'] ?? null);
        $settings=YakovlevSandbox::expenseSettings($scope);
        if (($input['month'] ?? null)!==VariableExpenses::MONTH || !$settings) {
            throw new RuntimeException('Подключение для выставления счетов за ноябрь пока не настроено.',409);
        }
        $batch=self::current($db,$scope);
        if (self::operationsBusy($db)) {
            throw new RuntimeException('Выпуск или откат уже выполняется.',409);
        }
        if (($input['batch'] ?? '')!==($batch['key'] ?? '')) {
            throw new RuntimeException('Очередь уже изменилась. Откройте расчёт заново.',409);
        }
        $jobs=$batch['jobs'] ?? [];
        $trialContract=$settings['trial_contract'] ?? null;
        $scopedJobs=$trialContract===null ? $jobs : array_intersect_key($jobs,[$trialContract=>true]);
        $rollback=$action===self::ROLLBACK || ($action===self::RESUME && !empty($batch['rollback']));
        if ($action===self::START) {
            $groups=array_intersect_key(VariableExpenses::registry($db,VariableExpenses::MONTH,$scope)['groups'],$settings['billing']);
            $mode=(string)($input['mode'] ?? '');
            if ($trialContract!==null && $mode!=='one') {
                throw new RuntimeException('Сейчас разрешён пробный выпуск только по одному договору.',409);
            }
            $selected=self::selection($groups,$jobs,$mode,(int)($input['party'] ?? 0),$trialContract);
            if (!$selected) throw new RuntimeException(($input['mode'] ?? null)==='five'
                ? 'Для пробы нужны подтверждённые счета у пяти разных контрагентов.'
                : 'Нет подтверждённых счетов, готовых к выпуску.',409);
            foreach ($selected as $id=>$group) {
                $jobs[$id]=['key'=>Support::uuid(),'state'=>'queued','contract'=>$id,'number'=>$group['contract']['number'],
                    'party'=>(int)$group['contract']['party_id'],'basis'=>$group['basis'],'amount'=>VariableExpenses::confirmedAmount($group)];
            }
            $targets=array_keys($selected);
        } elseif ($action===self::ROLLBACK) {
            $options=array_filter($scopedJobs,static fn(array $job): bool=>$job['state']!=='rolled_back');
            $targets=array_keys($options);
            if ($scope===VariableExpenseScope::Second) {
                $requested=$input['invoice_targets'] ?? [];
                if (!is_array($requested) || !$requested) throw new RuntimeException('Выберите счета для отката.',422);
                foreach ($requested as $id) {
                    if (!is_scalar($id) || !ctype_digit((string)$id) || !isset($options[(int)$id])) {
                        throw new RuntimeException('Список счетов изменился. Откройте откат заново.',409);
                    }
                }
                $targets=array_values(array_unique(array_map('intval',$requested)));
            }
        } else {
            $targets=$rollback && $scope===VariableExpenseScope::Second
                ? array_values(array_filter($batch['targets'] ?? [],static fn(int $id): bool => isset($scopedJobs[$id]) && $scopedJobs[$id]['state']!=='rolled_back'))
                : array_keys(array_filter($scopedJobs,static fn(array $job): bool=>!in_array(
                    $job['state'],['complete','rolled_back'],true)));
        }
        if (!$targets) throw new RuntimeException('Нет счетов для продолжения операции.',409);
        if ($rollback) VariableExpenseUpd::assertCanUndoInvoices($db,$jobs,$targets,$scope);
        $key=Support::uuid();
        $next=['key'=>$key,'state'=>'starting','requested'=>time(),'requested_ms'=>(int)(microtime(true)*1000),
            'actor'=>(int)$actor['id'],'auth_version'=>(int)$actor['auth_version'],
            'jobs'=>$jobs,'targets'=>$targets,'rollback'=>$rollback,'type'=>$scope->value];
        self::write($db,$next);
        $message=$rollback ? 'Откат счетов запущен.' : self::START_MESSAGE;
        Service::event($db,$actor,$action,$message,metadata:['batch'=>$key,'contracts'=>$targets,'type'=>$scope->value,'month'=>VariableExpenses::MONTH]);
        return ['batch'=>$key,'message'=>$message,
            'suppress_notice'=>!$rollback];
    }

    public static function launch(string $key,bool $upd=false,VariableExpenseScope $scope=VariableExpenseScope::First): void
    {
        $php=PHP_BINDIR.'/php';
        $script=APP_ROOT.'/bin/variable-expense-issue.php';
        if (!is_executable($php) || !is_readable($script) || !function_exists('proc_open')) {
            throw new RuntimeException('Сервер не запустил очередь. Повторите запуск после проверки.',409);
        }
        $process=proc_open(['/bin/sh','-c','"$@" </dev/null >/dev/null 2>&1 &','variable-expense',$php,$script,$key,$upd?'upd':'invoice',$scope->value],[],$pipes,APP_ROOT);
        if (!is_resource($process) || proc_close($process)!==0) throw new RuntimeException('Сервер не запустил очередь.',409);
    }

    public static function work(string $key,VariableExpenseScope $scope=VariableExpenseScope::First): void
    {
        $db=DB::pdo();
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([self::LOCK]);
        if (!(int)$lock->fetchColumn()) return;
        try {
            $batch=self::current($db,$scope);
            if (($batch['key'] ?? '')!==$key || !in_array($batch['state'],['starting','running'],true)) return;
            if ($batch['rollback']) VariableExpenseUpd::assertCanUndoInvoices($db,$batch['jobs'],$batch['targets'],$scope);
            $_SESSION=['user_id'=>$batch['actor'],'auth_version'=>$batch['auth_version']];
            $batch['state']='running';
            self::write($db,$batch);
            try {
                $settings=YakovlevSandbox::expenseSettings($scope);
                if (!$settings) throw new RuntimeException('Подключение для выставления счетов не настроено.',409);
                $transport=new VariableExpenseInvoice($db,$settings,$batch['actor']);
                foreach ($batch['targets'] as $id) {
                    if (isset($settings['trial_contract']) && $settings['trial_contract']!==$id) {
                        throw new RuntimeException('Для этого договора пробный выпуск закрыт.',409);
                    }
                    RegularInvoice::requireAccess(2);
                    Auth::requirePermission('rental.read');
                    self::process($db,$batch,$id,$transport);
                }
                $batch['state']='finished';
            } catch (\Throwable $error) {
                $batch['state']='paused';
                $batch['notice']=self::error($error);
            }
            $batch['finished_ms']=(int)(microtime(true)*1000);
            self::write($db,$batch);
        } finally {
            unset($_SESSION);
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK]);
        }
    }

    private static function process(PDO $db,array &$batch,int $id,VariableExpenseInvoice $transport): void
    {
        $scope=VariableExpenseScope::fromInput($batch['type'] ?? null);
        $job=$batch['jobs'][$id];
        if ($job['state']==='rolled_back' || (!$batch['rollback'] && $job['state']==='complete')) return;
        $save=static function(array $job) use (&$batch,$id,$scope): void {
            $batch['jobs'][$id]=$job;
            DB::transaction(static function(PDO $db) use ($batch,$job,$scope): void {
                self::write($db,$batch);
                $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
                    ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')
                    ->execute([$scope->namespace(self::FACT.'_receipt'),$job['key'],Importer::json($job)]);
            });
        };
        unset($job['error']);
        $job['state']='running';
        $job['progress']=['batch'=>$batch['key'],'started_at'=>(int)(microtime(true)*1000),'events'=>[]];
        $progress=YakovlevTestProgress::recording(static function(array $event) use (&$job,$save): void {
            if ($event['type']==='heartbeat') return;
            $job['progress']['events'][]=$event;
            $save($job);
        });
        $transport->reportProgress($progress);
        $save($job);
        try {
            if ($batch['rollback']) {
                $transport->rollback($job);
                $job['state']='rolled_back';
            } else {
                if (!isset($job['data'])) {
                    $registry=VariableExpenses::registry($db,VariableExpenses::MONTH,$scope);
                    $group=$registry['groups'][$id] ?? [];
                    if (empty($group['ready']) || $group['basis']!==$job['basis']
                        || VariableExpenses::confirmedAmount($group)!==$job['amount'] || !empty($group['invoice_profile_stale'])
                        || isset($group['saved']['invoice_number'])) {
                        throw new RuntimeException('Сумму или основание изменили после запуска. Сверьте договор.',409);
                    }
                    $job['room_days']=self::roomDays($group,$registry['accountShares'][$id]);
                    if (isset($group['invoice_lines'])) $job['calculated_lines']=$group['invoice_lines'];
                    if ($scope===VariableExpenseScope::Second) {
                        $job['calculation']=['basis'=>$group['basis'],'rooms'=>$group['rooms'],'contract'=>$group['contract'],
                            'amount'=>$job['amount'],'rounding'=>$group['invoice_rounding'] ?? null];
                    }
                    $prepared=$progress->measure('Проверка реквизитов и строк в 1С',fn()=>$transport->prepare($job));
                    $job=array_replace($prepared,['progress'=>$job['progress']]);
                    $save($job);
                }
                if (!isset($job['invoice'])) {
                    $job['invoice']=$transport->issue($job);
                    $save($job);
                }
                $draft=$transport->draft($job,static function(array $updated) use (&$job,$save): void {
                    $job=array_replace($updated,['progress'=>$job['progress']]);
                    $save($job);
                });
                $job=array_replace($draft,['progress'=>$job['progress']]);
                $job['state']='complete';
            }
        } catch (\Throwable $error) {
            $job=$batch['jobs'][$id];
            $job['state']='failed';
            $job['error']=self::error($error);
        }
        $save($job);
    }

    public static function error(\Throwable $error,bool $upd=false): string
    {
        if ($error instanceof YakovlevOnecHttpError) {
            $detail=$error->details['messages'][0] ?? '';
            return '1С вернула ошибку HTTP '.$error->details['http'].'.'.($detail!=='' ? ' '.$detail : '');
        }
        if ($error->getMessage()==='ONEC_SANDBOX_NETWORK_28') {
            return $upd ? '1С не ответила вовремя. ERP сверит те же документы при продолжении.'
                : '1С не ответила вовремя. При продолжении ERP сначала сверит состояние того же счёта.';
        }
        if ($error instanceof RuntimeException && str_starts_with($error->getMessage(),'DIADOC_LOCAL_')) {
            return match ($error->getMessage()) {
                'DIADOC_LOCAL_NETWORK','DIADOC_LOCAL_RECEIPT' => 'Диадок не подтвердил результат. При продолжении ERP проверит тот же черновик.',
                'DIADOC_LOCAL_DRAFT_CHANGED' => 'PDF этого счёта отличается от сохранённой копии. Сверьте черновик в Диадоке.',
                default => YakovlevDiadocApi::describe($error),
            };
        }
        return $error instanceof RuntimeException && in_array($error->getCode(),[403,409,422],true)
            && preg_match('/[А-Яа-яЁё]/u',$error->getMessage())
            ? $error->getMessage() : 'Операцию нужно проверить. Код обращения '.SafeErrors::record($error).'.';
    }

    private static function write(PDO $db,array $batch): void
    {
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')
            ->execute([VariableExpenseScope::fromInput($batch['type'] ?? null)->namespace(self::FACT),VariableExpenses::MONTH,Importer::json($batch)]);
    }
}
