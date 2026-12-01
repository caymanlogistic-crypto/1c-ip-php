<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{DB,SafeErrors};
use Modules\Integrations\Support;
use PDO;
use RuntimeException;

final class UpdClosingBatch
{
    private const FACT='rental_upd_closing_batch';
    private const START_WINDOW=20;

    public static function current(PDO $db,string $month): ?array
    {
        return UpdEvidence::fact($db,self::FACT,$month) ?: null;
    }

    public static function state(PDO $db,string $month,?array $batch): ?string
    {
        $state=$batch['state'] ?? null;
        if ($state!=='starting' && $state!=='running') return $state;
        $lock=$db->prepare('SELECT IS_USED_LOCK(?)');
        $lock->execute([self::lockName($month)]);
        if ($lock->fetchColumn()!==null) return 'running';
        return $state==='starting' && time()-(int)$batch['created']<self::START_WINDOW ? 'starting' : 'paused';
    }

    public static function reserve(PDO $db,string $month,array $actor,array $items,string $kind='batch'): array
    {
        if (!$items) return ['message'=>'Готовых счетов для массового выпуска нет.'];
        $batch=['key'=>Support::uuid(),'actor'=>(int)$actor['id'],'auth_version'=>(int)$actor['auth_version'],
            'created'=>time(),'state'=>'starting','kind'=>$kind,'items'=>$items];
        self::write($db,$month,$batch);
        return ['batch'=>$batch['key'],'message'=>'Очередь УПД запущена.'];
    }

    public static function launch(string $month,string $key): void
    {
        $php=PHP_BINDIR.'/php';
        if (!is_executable($php) || !is_readable(APP_ROOT.'/bin/upd-closing-batch.php') || !function_exists('proc_open')) {
            throw new RuntimeException('Сервер не запустил очередь. Повторите запуск после проверки.',409);
        }
        $process=proc_open(['/bin/sh','-c','"$@" </dev/null >/dev/null 2>&1 &','upd-closing',
            $php,APP_ROOT.'/bin/upd-closing-batch.php',$month,$key],[],$pipes,APP_ROOT);
        if (!is_resource($process) || proc_close($process)!==0) {
            throw new RuntimeException('Сервер не запустил очередь. Повторите запуск после проверки.',409);
        }
    }

    public static function work(string $month,string $key): void
    {
        if (PHP_SAPI!=='cli') throw new RuntimeException('Недоступная команда.',403);
        $db=DB::pdo();
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([self::lockName($month)]);
        if (!(int)$lock->fetchColumn()) return;
        try {
            $batch=self::current($db,$month);
            if (($batch['key'] ?? null)!==$key || !in_array($batch['state'],['starting','running'],true)) return;
            $_SESSION=['user_id'=>$batch['actor'],'auth_version'=>$batch['auth_version']];
            $batch['state']='running';
            self::write($db,$month,$batch);
            try {
                while (true) {
                    $next=Service::command(UpdClosing::NEXT,['month'=>$month,'batch'=>$key,'command_key'=>Support::uuid()]);
                    if (!isset($next['next'])) break;
                    $rollback=!empty($next['rollback']);
                    $result=self::process(static fn(bool $willRetry): array=>UpdClosing::run($month,$next['next'],$next['operation'],
                        rollback:$rollback,batchStep:true,willRetry:$willRetry,rollbackRun:$rollback ? $key : null));
                    if (isset($result['processed']) && !$result['processed']) {
                        throw new RuntimeException('Выполняется другая операция по УПД. Продолжите очередь после её завершения.',409);
                    }
                }
                $batch['state']='finished';
            } catch (\Throwable $error) {
                $batch['state']='paused';
                $batch['notice']=in_array($error->getCode(),[401,403,404,409,422],true) && !($error instanceof \PDOException)
                    ? $error->getMessage() : 'Не удалось продолжить выпуск. Код обращения '.SafeErrors::record($error).'.';
            }
            self::write($db,$month,$batch);
        } finally {
            unset($_SESSION);
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::lockName($month)]);
        }
    }

    private static function process(callable $run): array
    {
        foreach ([1,3,7] as $delay) {
            $result=$run(true);
            if (empty($result['retryable'])) return $result;
            sleep($delay);
        }
        return $run(false);
    }

    private static function lockName(string $month): string
    {
        return 'rental-upd-batch:'.$month;
    }

    private static function write(PDO $db,string $month,array $batch): void
    {
        $json=Importer::json($batch);
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=?,operative=1')->execute([self::FACT,$month,$json,$json]);
    }
}
