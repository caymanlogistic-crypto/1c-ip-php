<?php
declare(strict_types=1);

use Modules\Rental\{VariableExpenseIssue, VariableExpenseScope};

function expectWorkerCli(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

if (PHP_OS_FAMILY !== 'Linux') {
    fwrite(STDERR,"Run this test on Linux, where the queue launcher uses /bin/sh.\n");
    exit(1);
}

$root=dirname(__DIR__);
$fixture=sys_get_temp_dir().'/variable-expense-worker-'.bin2hex(random_bytes(8));
$files=['app/bootstrap.php','bin/variable-expense-issue.php','modules/rental/VariableExpenseIssue.php',
    'modules/rental/VariableExpenseUpd.php','modules/rental/VariableExpenseScope.php','queues.json','queues.json.next'];
foreach (['app','bin','modules/rental'] as $directory) mkdir($fixture.'/'.$directory,0700,true);

try {
    foreach (array_slice($files,1,4) as $file) copy($root.'/'.$file,$fixture.'/'.$file);
    file_put_contents($fixture.'/app/bootstrap.php', <<<'PHP'
<?php
namespace App {
    define('APP_ROOT',dirname(__DIR__));
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class,'Modules\\Rental\\')) require APP_ROOT.'/modules/rental/'.substr($class,15).'.php';
    });

    final class DB {
        public static function pdo(): \PDO {
            return new class extends \PDO {
                public function __construct() {}
                public function prepare(string $query,array $options=[]): \PDOStatement|false {
                    return new class($query) extends \PDOStatement {
                        public function __construct(private string $query) {}
                        public function execute(?array $params=null): bool {
                            if (str_starts_with($this->query,'INSERT INTO rental_facts')) {
                                [$namespace,,$json]=$params;
                                $path=APP_ROOT.'/queues.json';
                                $queues=json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
                                $queues[$namespace]=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
                                file_put_contents($path.'.next',json_encode($queues,JSON_THROW_ON_ERROR));
                                rename($path.'.next',$path);
                            }
                            return true;
                        }
                        public function fetchColumn(int $column=0): mixed { return 1; }
                    };
                }
            };
        }
    }

    final class SafeErrors {
        public static function record(\Throwable $error): void { fwrite(STDERR,$error->getMessage()."\n"); }
    }
}
namespace Modules\Integrations {
    final class YakovlevSandbox {
        public static function expenseSettings(\Modules\Rental\VariableExpenseScope $scope): array {
            return ['billing'=>[],'fixture_scope'=>$scope->value];
        }
    }
}
namespace Modules\Rental {
    final class UpdEvidence {
        public static function fact(\PDO $db,string $namespace,string $month): array {
            return json_decode(file_get_contents(APP_ROOT.'/queues.json'),true,flags:JSON_THROW_ON_ERROR)[$namespace] ?? [];
        }
    }
    final class VariableExpenses { public const MONTH='2026-11'; }
    final class Importer {
        public static function json(array $data): string { return json_encode($data,JSON_THROW_ON_ERROR); }
    }
    final class VariableExpenseInvoice {
        public function __construct(\PDO $db,array $settings,int $actor) {}
    }
}
PHP);
    require $fixture.'/app/bootstrap.php';
    putenv('APP_STAND=ui');

    $readQueues=static fn(): array=>json_decode(file_get_contents($fixture.'/queues.json'),true,flags:JSON_THROW_ON_ERROR);
    $queues=[];
    foreach (VariableExpenseScope::cases() as $scope) {
        foreach (['invoice','upd'] as $mode) {
            $namespace=$scope->namespace('rental_variable_expense_'.($mode==='upd' ? 'upd' : 'issue'));
            $queues[$namespace]=['key'=>sprintf('00000000-0000-4000-8000-%012d',count($queues)+1),'type'=>$scope->value,
                'state'=>'starting','actor'=>1,'auth_version'=>1,'rollback'=>false,'targets'=>[],'jobs'=>[]];
        }
    }
    file_put_contents($fixture.'/queues.json',json_encode($queues,JSON_THROW_ON_ERROR));
    foreach ($queues as $namespace=>$batch) {
        $before=$readQueues();
        $upd=str_starts_with($namespace,'rental_variable_expense_upd');
        VariableExpenseIssue::launch($batch['key'],$upd,VariableExpenseScope::from($batch['type']));
        $deadline=microtime(true)+4;
        do {
            usleep(25000);
            $after=$readQueues();
        } while ($after[$namespace]['state']!=='finished' && microtime(true)<$deadline);
        $before[$namespace]['state']='finished';
        $before[$namespace]['finished_ms']=$after[$namespace]['finished_ms'] ?? null;
        expectWorkerCli(is_int($before[$namespace]['finished_ms']) && $after===$before,'Launcher must finish only its '.$namespace.' batch.');
    }

    $runCli=static function (array $arguments) use ($fixture): int {
        $process=proc_open([PHP_BINARY,$fixture.'/bin/variable-expense-issue.php',...$arguments],[],$pipes,$fixture);
        expectWorkerCli(is_resource($process),'CLI process must start.');
        return proc_close($process);
    };
    foreach (['invoice'=>'rental_variable_expense_issue','upd'=>'rental_variable_expense_upd'] as $mode=>$namespace) {
        $before=$readQueues();
        $before[$namespace]['state']='starting';
        unset($before[$namespace]['type']);
        file_put_contents($fixture.'/queues.json',json_encode($before,JSON_THROW_ON_ERROR));
        $arguments=[$before[$namespace]['key']];
        if ($mode==='upd') $arguments[]='upd';
        expectWorkerCli($runCli($arguments)===0,'Call without a scope must remain valid.');
        $after=$readQueues();
        $before[$namespace]['state']='finished';
        $before[$namespace]['finished_ms']=$after[$namespace]['finished_ms'] ?? null;
        expectWorkerCli(is_int($before[$namespace]['finished_ms']) && $after===$before,'Legacy call must finish only the part 1 '.$mode.' batch.');
    }
    $before=$readQueues();
    $key=$before['rental_variable_expense_issue']['key'];
    expectWorkerCli($runCli([$key,'invoice','variable-1','unexpected'])===1
        && $runCli([$key,'unknown','variable-1'])===1 && $readQueues()===$before,
        'Invalid CLI arguments must be rejected before processing a batch.');
    echo "Variable expense worker CLI OK (four scoped launcher calls and both legacy calls).\n";
} finally {
    foreach ($files as $file) if (is_file($fixture.'/'.$file)) unlink($fixture.'/'.$file);
    foreach (['modules/rental','modules','bin','app',''] as $directory) rmdir($fixture.($directory!=='' ? '/'.$directory : ''));
}
