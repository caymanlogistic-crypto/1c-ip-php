<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{Evidence, FinalReview, FinalSettlement, Importer, ReturnAct, Service};

$db=DB::pdo();
$connection=$db->query('SELECT DATABASE() db, CURRENT_USER() account')->fetch();
$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$connection['db'])
    || $connection['account']!==$connection['db'].'@127.0.0.1'
    || $receipt['database']!==$connection['db'] || empty($receipt['isolated_test_data'])
    || str_replace('\\','/',$receipt['app_root'])!==str_replace('\\','/',APP_ROOT)
    || getenv('IPPHP_ALLOW_EXTERNAL')) throw new RuntimeException('Verified isolated task DB required.');

function rejectReview(PDO $db,array $contract,string $kind,string $question): void {
    try {
        FinalSettlement::assertReview($db,$contract,$kind);
    } catch (RuntimeException $e) {
        if ($e->getCode()===409 && str_contains($e->getMessage(),$question)) return;
        throw $e;
    }
    throw new RuntimeException('Expected refusal: '.$question);
}

function rejectFinanceCommand(array $input,int $status,string $message): void {
    try {
        Service::command(FinalSettlement::APPROVE_FINANCE,$input);
    } catch (RuntimeException $error) {
        if ($error->getCode()===$status && str_contains($error->getMessage(),$message)) return;
        throw $error;
    }
    throw new RuntimeException('Expected refusal: '.$message);
}

$filePaths=[];
$db->beginTransaction();
try {
    $actor=$db->query("SELECT id,auth_version FROM users WHERE role='lawyer' AND active=1 LIMIT 1")->fetch();
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>$actor['auth_version']];
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $contract=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $invoice=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM invoices')->fetchColumn();
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Final review test','{}')")->execute([$party]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,status,version,source_json) VALUES(?,?,?,'reconciling',1,'{}')")
        ->execute([$contract,'TEST-'.bin2hex(random_bytes(5)),$party]);
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,amount,paid,status,source_json)
        VALUES(?,'TEST-OPEN',?,'Аренда',1000,500,'active',?)")
        ->execute([$invoice,$contract,Importer::json(['regular_invoice'=>['period'=>'2026-10']])]);
    $row=Service::get($db,'contracts',$contract);
    FinalSettlement::assertReview($db,$row,'finance');
    FinalSettlement::start($db,$contract,['closing_scope'=>'1']);
    $model=FinalSettlement::read($db,$contract);
    $model['finance']=['debt'=>'0.00','penalty'=>'0.00','variable'=>'exempt','invoice_ids'=>[]];
    $db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='rental_closing_basis' AND source_key=?")
        ->execute([Importer::json($model),(string)$contract]);
    rejectReview($db,$row,'finance','По действующему счёту № TEST-OPEN');

    $db->prepare("UPDATE invoices SET source_json='{}' WHERE id=?")->execute([$invoice]);
    rejectReview($db,$row,'finance','Сверьте исходные суммы и применимость счёта № TEST-OPEN');
    rejectReview($db,$row,'legal','Уточните, требуется ли отдельное итоговое соглашение');
    $file=bin2hex(random_bytes(16));
    $filePaths[]=$filePath=APP_ROOT.'/.local/documents/'.$file.'.pdf';
    file_put_contents($filePath,'Test signed lease '.$file);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'contract',?,1,'signed-contract','Test signed lease.pdf',?,?,'application/pdf')")
        ->execute([$file,$contract,basename($filePath),hash_file('sha256',$filePath)]);
    Service::command(FinalSettlement::AGREEMENT,['id'=>$contract,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),
        'agreement_state'=>'not_required','basis_file_id'=>$file,'legal_basis'=>'Обычное истечение срока по договору','confirmed'=>'1']);
    FinalSettlement::assertReview($db,$row,'legal');
    echo "PASS: omitted unpaid invoice, historical uncertainty, legacy route, and signed lease without a separate agreement.\n";

    $db->prepare("UPDATE contracts SET finish_date='2026-10-30',return_confirmed='2026-10-30' WHERE id=?")->execute([$contract]);
    $before=FinalSettlement::read($db,$contract);
    $input=['id'=>$contract,'version'=>2,'command_key'=>bin2hex(random_bytes(16)),'confirmed'=>'1',
        'with_financial_basis'=>'1','debt'=>'0','penalty'=>'0','finance_source'=>'Учебная сверка по выписке',
        'variable'=>'counted','variable_amount'=>'1250.45','variable_source'=>'Учебная квитанция поставщика'];
    rejectFinanceCommand($input,403,'Недостаточно прав');

    $accountant=$db->query("SELECT id,auth_version FROM users WHERE role='accountant' AND active=1 LIMIT 1")->fetch();
    $_SESSION=['user_id'=>$accountant['id'],'auth_version'=>$accountant['auth_version']];
    rejectFinanceCommand(array_replace($input,['variable'=>'open']),409,'Переменные расходы остаются открытыми');
    rejectFinanceCommand(array_replace($input,['variable_source'=>'']),422,'Укажите сведения от поставщика');
    rejectFinanceCommand($input,409,'Сверьте исходные суммы');
    if ($before!==FinalSettlement::read($db,$contract) || FinalReview::approvals($db,$contract)) {
        throw new RuntimeException('A refused command must not record new financial figures or approvals.');
    }

    $db->prepare('UPDATE invoices SET paid=amount WHERE id=?')->execute([$invoice]);
    $file=bin2hex(random_bytes(16));
    $filePaths[]=$filePath=APP_ROOT.'/.local/documents/'.$file.'.pdf';
    file_put_contents($filePath,'Test signed return act '.$file);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime,baseline_hash)
        VALUES(?,'contract',?,2,?,'Test signed return act.pdf',?,?,'application/pdf',?)")
        ->execute([$file,$contract,ReturnAct::KIND,basename($filePath),hash_file('sha256',$filePath),Evidence::signature($db,$contract)]);
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>$actor['auth_version']];
    Service::command('reconcile.legal',['id'=>$contract,'version'=>2,'command_key'=>bin2hex(random_bytes(16)),'confirmed'=>'1']);
    $legal=FinalReview::approvals($db,$contract)['legal'];

    $_SESSION=['user_id'=>$accountant['id'],'auth_version'=>$accountant['auth_version']];
    $input['version']=3;
    $result=Service::command(FinalSettlement::APPROVE_FINANCE,$input);
    $observed=Service::get($db,'contracts',$contract);
    $reviews=FinalReview::approvals($db,$contract);
    $recorded=FinalSettlement::read($db,$contract)['finance'];
    if ($observed['status']!=='closed' || empty($reviews['finance']) || $reviews['legal']!==$legal
        || $recorded['variable_amount']!=='1250.45' || $recorded['variable_source']!==$input['variable_source']) {
        throw new RuntimeException('One approval must preserve prior evidence, record amounts, and close the ready contract.');
    }
    if (Service::command(FinalSettlement::APPROVE_FINANCE,$input)!==$result || Service::get($db,'contracts',$contract)!==$observed) {
        throw new RuntimeException('Repeating the same command must not change the result or version.');
    }
    $audit=$db->prepare("SELECT action,COUNT(*) FROM audit_log WHERE entity_type='contract' AND entity_id=?
        AND action IN ('closing.financial-basis','contract.completed') GROUP BY action");
    $audit->execute([(string)$contract]);
    $records=$audit->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($records['closing.financial-basis'] ?? 0)!==1 || ($records['contract.completed'] ?? 0)!==1) {
        throw new RuntimeException('The financial basis and closure must each enter the audit once.');
    }
    echo "PASS: one confirmation, unchanged legal review, exact amounts, unpaid/role guards, and idempotent closure.\n";
} finally {
    $db->rollBack();
    foreach ($filePaths as $filePath) {
        if (is_file($filePath)) unlink($filePath);
    }
}
