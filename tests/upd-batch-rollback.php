<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\Support;
use Modules\Rental\{Service,UpdCard,UpdClosing,UpdClosingBatch};

$db=DB::pdo();
if (PHP_SAPI!=='cli' || getenv('APP_STAND')
    || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn())) {
    throw new RuntimeException('An isolated rollback test database is required.');
}
$expect=static function(bool $valid,string $label): void {
    if (!$valid) throw new RuntimeException($label);
    echo "PASS $label\n";
};
$reject=static function(Closure $operation,int $status,string $label) use ($expect): void {
    try {
        $operation();
    } catch (RuntimeException $error) {
        $expect($error->getCode()===$status,$label);
        return;
    }
    throw new LogicException($label);
};
$accountant=$db->query("SELECT u.id AS user_id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role
    WHERE p.kind='accountant' AND u.active=1 ORDER BY u.id LIMIT 1")->fetch();
$manager=$db->query("SELECT u.id AS user_id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role
    WHERE p.kind='manager' AND u.active=1 ORDER BY u.id LIMIT 1")->fetch();
if (!$accountant || !$manager) throw new RuntimeException('Accountant and manager fixture roles are required.');

$month='2035-09';
$profile=APP_ROOT.'/.local/onec-yakovlev-monthly-closing-'.$month.'.json';
$handle=fopen($profile,'xb');
if (!$handle) throw new RuntimeException('An unused local monthly closing profile is required.');
fwrite($handle,Support::json(['scope'=>'yakovlev-monthly-rent-draft','month'=>$month,
    'samples'=>[Support::uuid()=>Support::uuid()]]));
fclose($handle);
putenv('APP_STAND=ui');
$_SESSION=$accountant;
$db->beginTransaction();
try {
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $contract=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $first=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM invoices')->fetchColumn();
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Проверка отката УПД','{}')")->execute([$party]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,template_type,source_json)
        VALUES(?,?,?,'2035-09-01','2035-09-01','2035-09-30',100,'active',1,'office','{}')")
        ->execute([$contract,'ROLLBACK-'.bin2hex(random_bytes(6)),$party]);
    $invoice=$db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,paid,issued,due,status,vat,source_json,payer_snapshot)
        VALUES(?,?,?,'Аренда',?,105,105,'2035-09-01','2035-09-30','active',5,'{\"regular_invoice\":{}}','{\"party_type\":\"company\"}')");
    $upsert=$db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
        ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)');
    $journal=[];
    foreach ([
        ['batch','saved',null],['batch','error',null],['batch','saved','sent'],['trial','saved',null],
        ['sample','saved',null],['batch','rolled_back',null],
    ] as $offset=>[$mode,$state,$edo]) {
        $id=$first+$offset;
        $invoice->execute([$id,'TEST-ROLLBACK-'.$id,$contract,$month]);
        $entry=['invoice_id'=>$id,'month'=>$month,'date'=>'2035-09-30','mode'=>$mode,'state'=>$state,
            'stage'=>'preflight','operation'=>Support::uuid(),'basis'=>['amount'=>'105.00'],
            'error'=>'Проверка до записи','edo'=>['status'=>$edo]];
        $upsert->execute(['rental_upd_closing',$month.':'.$id,Support::json($entry)]);
        $journal[$id]=$entry;
    }
    $selection=UpdClosing::batchRollbackSelection($journal);
    $expect($selection['items']===[$first=>$journal[$first]['operation'],$first+1=>$journal[$first+1]['operation']],
        'Only the current month’s unsent batch operations are selected, including an incomplete release.');
    $_GET=['month'=>$month,'view'=>'prepare'];
    $html=UpdCard::page();
    $expect(substr_count($html,'data-upd-closing-action="upd.closing-batch-rollback"')===1
        && str_contains($html,'>Откатить массовый выпуск</button>')
        && str_contains($html,'name="rollback_token" value="'.$selection['token'].'"'),
        'The accountant sees one confirmed batch rollback action for the exact operations.');

    $request=['month'=>$month,'confirmed'=>'1','rollback_token'=>$selection['token'],'command_key'=>Support::uuid()];
    $_SESSION=$manager;
    $reject(static fn()=>Service::command(UpdClosing::BATCH_ROLLBACK,$request),403,'A manager cannot start a batch rollback.');
    $_SESSION=$accountant;
    $reject(static fn()=>Service::command(UpdClosing::BATCH_ROLLBACK,array_replace($request,['confirmed'=>'0'])),
        422,'The command requires explicit confirmation.');
    $reject(static fn()=>Service::command(UpdClosing::BATCH_ROLLBACK,array_replace($request,['rollback_token'=>'stale'])),
        409,'A changed batch selection cannot be rolled back from a stale confirmation.');
    $result=Service::command(UpdClosing::BATCH_ROLLBACK,$request);
    $batch=UpdClosingBatch::current($db,$month);
    $expect($batch['kind']==='batch-rollback' && $batch['items']===$selection['items'] && $batch['key']===$result['batch']
        && Service::command(UpdClosing::BATCH_ROLLBACK,$request)===$result,
        'Reservation is idempotent and keeps the original operation references.');
    $reject(static fn()=>Service::command(UpdClosing::BATCH_ROLLBACK,array_replace($request,['command_key'=>Support::uuid()])),
        409,'A second command cannot replace a starting rollback queue.');
    $batch['state']='running';
    $upsert->execute(['rental_upd_closing_batch',$month,Support::json($batch)]);
    $next=Service::command(UpdClosing::NEXT,['month'=>$month,'batch'=>$batch['key'],'command_key'=>Support::uuid()]);
    $expect($next['next']===$first && $next['operation']===$journal[$first]['operation'] && $next['rollback'],
        'The real queue command dispatches the first selected operation to rollback.');
    $reject(static fn()=>UpdClosing::run($month,$first,$journal[$first]['operation'],rollback:true,rollbackRun:Support::uuid()),
        409,'A worker with a different rollback key cannot touch the operation.');
    $failed=array_replace($journal[$first],['state'=>'error','rollback_run'=>$batch['key']]);
    $upsert->execute(['rental_upd_closing',$month.':'.$first,Support::json($failed)]);
    $next=Service::command(UpdClosing::NEXT,['month'=>$month,'batch'=>$batch['key'],'command_key'=>Support::uuid()]);
    $expect($next['next']===$first+1 && $next['rollback'],'An error advances the queue to the next invoice.');
    foreach ([$first,$first+1] as $id) {
        $entry=array_replace($journal[$id],['state'=>'rolled_back','rollback_run'=>$batch['key']]);
        $upsert->execute(['rental_upd_closing',$month.':'.$id,Support::json($entry)]);
    }
    $next=Service::command(UpdClosing::NEXT,['month'=>$month,'batch'=>$batch['key'],'command_key'=>Support::uuid()]);
    $expect(!isset($next['next']) && !UpdClosing::batchRollbackSelection(UpdClosing::journal($db,$month))['items'],
        'The finished queue leaves sent documents and individual probes out of subsequent rollback.');
    $check=$db->prepare('SELECT amount,paid,status FROM invoices WHERE id=?');
    $check->execute([$first]);
    $expect($check->fetch()===['amount'=>'105.00','paid'=>'105.00','status'=>'active'],
        'Rollback reservation and queue transitions preserve the original invoice and its payment.');
} finally {
    $db->rollBack();
    putenv('APP_STAND');
    unlink($profile);
}
