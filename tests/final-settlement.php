<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{Evidence, FinalReview, FinalSettlement, Importer, ReturnAct, Service, VariableExpenseScope, VariableExpenses};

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

    $targetParty=$party+1;
    $oldLease=$contract+1;
    $targetLease=$contract+2;
    $unrelatedLease=$contract+3;
    $offsetInvoice=$invoice+1;
    $room=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM rental_objects')->fetchColumn();
    $db->prepare("UPDATE parties SET inn='7701234567' WHERE id=?")->execute([$party]);
    $db->prepare("INSERT INTO parties(id,name,inn,source_json) VALUES(?,'Offset successor','7709876543','{}')")
        ->execute([$targetParty]);
    $db->prepare("INSERT INTO rental_objects(id,name,type,source_json) VALUES(?,'Test office','Офис','{}')")->execute([$room]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,status,version,start_date,finish_date,return_confirmed,source_json)
        VALUES(?,CONCAT('OFFSET-OLD-',? ),?,'reconciling',1,'2026-09-01','2026-10-30','2026-10-30','{}'),
              (?,CONCAT('OFFSET-NEW-',? ),?,'active',1,'2026-10-31',NULL,NULL,'{}'),
              (?,CONCAT('OFFSET-OTHER-',? ),?,'active',1,'2026-10-31',NULL,NULL,'{}')")
        ->execute([$oldLease,$oldLease,$party,$targetLease,$targetLease,$targetParty,$unrelatedLease,$unrelatedLease,$targetParty]);
    $db->prepare('INSERT INTO contract_objects(contract_id,object_id) VALUES(?,?),(?,?)')->execute([$oldLease,$room,$targetLease,$room]);
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,amount,paid,status,source_json)
        VALUES(?,'OFFSET-INVOICE',?,'Аренда',1000,400,'active','{}')")->execute([$offsetInvoice,$oldLease]);
    FinalSettlement::start($db,$oldLease,['closing_scope'=>'1']);
    $offsetBefore=FinalSettlement::read($db,$oldLease);
    $offset=['id'=>$oldLease,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),'confirmed'=>'1',
        'finance_method'=>FinalSettlement::OFFSET,'offset_target'=>$targetLease,'offset_amount'=>'238 333,34',
        'offset_reference'=>'Корректировка задолженности №7 от 30.10.2026','offset_remaining'=>'0'];
    rejectFinanceCommand(array_replace($offset,['offset_target'=>$unrelatedLease]),422,'Выберите новый договор');
    rejectFinanceCommand(array_replace($offset,['offset_reference'=>'']),422,'укажите документ о зачёте');
    rejectFinanceCommand(array_replace($offset,['offset_remaining'=>"1\u{202F}025.00"]),409,'осталась задолженность');
    foreach (['offset_amount'=>'amount','offset_remaining'=>'remaining'] as $field=>$savedField) {
        foreach (['238333.34','238 333,34',"238\u{00A0}333,34","238\u{202F}333,34"] as $formatted) {
            $parsed=FinalSettlement::recordedOffsetInput($db,$oldLease,array_replace($offset,[$field=>$formatted]));
            if ($parsed['offset'][$savedField]!=='238333.34') {
                throw new RuntimeException('Thousands separators must preserve exact kopecks.');
            }
        }
        foreach (['23 83 33,34','238  333,34','238 333,3 4','238 333,345','-238 333,34','238,333.34'] as $invalid) {
            rejectFinanceCommand(array_replace($offset,[$field=>$invalid]),0,'Укажите неотрицательную сумму');
        }
    }
    if ($offsetBefore!==FinalSettlement::read($db,$oldLease) || FinalReview::approvals($db,$oldLease)) {
        throw new RuntimeException('Invalid offset data must not be recorded as confirmation.');
    }

    $file=bin2hex(random_bytes(16));
    $filePaths[]=$filePath=APP_ROOT.'/.local/documents/'.$file.'.pdf';
    file_put_contents($filePath,'Test second signed return act '.$file);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime,baseline_hash)
        VALUES(?,'contract',?,1,?,'Test signed return act.pdf',?,?,'application/pdf',?)")
        ->execute([$file,$oldLease,ReturnAct::KIND,basename($filePath),hash_file('sha256',$filePath),Evidence::signature($db,$oldLease)]);
    $reviewResult=Service::command(FinalSettlement::APPROVE_FINANCE,$offset);
    $saved=FinalSettlement::read($db,$oldLease)['finance']['offset'];
    if (Service::get($db,'contracts',$oldLease)['status']!=='reconciling'
        || $saved['target_id']!==$targetLease || $saved['amount']!=='238333.34' || $saved['remaining']!=='0.00'
        || Service::get($db,'invoices',$offsetInvoice)['paid']!=='400.00'
        || Service::command(FinalSettlement::APPROVE_FINANCE,$offset)!==$reviewResult) {
        throw new RuntimeException('Verified offset must preserve payments, require legal review, and be repeatable.');
    }
    $file=bin2hex(random_bytes(16));
    $filePaths[]=$filePath=APP_ROOT.'/.local/documents/'.$file.'.pdf';
    file_put_contents($filePath,'Test signed settlement '.$file);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'contract',?,2,?,'Test signed settlement.pdf',?,?,'application/pdf')")
        ->execute([$file,$oldLease,FinalSettlement::AGREEMENT_FILE,basename($filePath),hash_file('sha256',$filePath)]);
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>$actor['auth_version']];
    Service::command(FinalSettlement::AGREEMENT,['id'=>$oldLease,'version'=>2,'command_key'=>bin2hex(random_bytes(16)),
        'agreement_state'=>'signed','file_id'=>$file,'signed_on'=>'2026-10-30','confirmed'=>'1']);
    Service::command('reconcile.legal',['id'=>$oldLease,'version'=>3,'command_key'=>bin2hex(random_bytes(16)),'confirmed'=>'1']);
    if (Service::get($db,'contracts',$oldLease)['status']!=='closed'
        || Service::get($db,'contracts',$targetLease)['status']!=='active'
        || Service::get($db,'invoices',$offsetInvoice)['paid']!=='400.00') {
        throw new RuntimeException('The old contract may close after legal review with the approved offset, without reallocating its payment.');
    }
    echo "PASS: documented offset only, distinct successor, exact balance, unchanged payment, and independent legal review.\n";

    $zeroId=(int)$db->query('SELECT MAX(id)+1 FROM contracts')->fetchColumn();
    $paidId=$zeroId+1;
    $invoiceId=(int)$db->query('SELECT MAX(id)+1 FROM invoices')->fetchColumn();
    $newClosing=$db->prepare("INSERT INTO contracts(id,number,party_id,status,version,source_json)
        VALUES(?,?,?,'ended',1,'{}')");
    foreach ([$zeroId,$paidId] as $closingId) {
        $newClosing->execute([$closingId,'TEST-NO-DEBT-'.$closingId,$party]);
    }
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,amount,paid,status,source_json)
        VALUES(?,'TEST-VARIABLE-FINAL',?,'Переменные расходы',1500,NULL,'active','{}')")->execute([$invoiceId,$paidId]);
    $noDebt=['id'=>$zeroId,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),
        'finance_method'=>FinalSettlement::NO_DEBT,'confirmed'=>'1'];
    rejectFinanceCommand($noDebt,403,'Недостаточно прав');
    $_SESSION=['user_id'=>$accountant['id'],'auth_version'=>$accountant['auth_version']];
    rejectFinanceCommand(array_replace($noDebt,['confirmed'=>'yes']),422,'Подтвердите нулевой остаток');

    $paidDebt=array_replace($noDebt,['id'=>$paidId,'command_key'=>bin2hex(random_bytes(16))]);
    rejectFinanceCommand($paidDebt,409,'Сверьте исходные суммы');
    $setPaid=$db->prepare('UPDATE invoices SET paid=? WHERE id=?');
    $setPaid->execute(['1000.00',$invoiceId]);
    rejectFinanceCommand($paidDebt,409,'Сверьте исходные суммы');
    $setPaid->execute(['1500.00',$invoiceId]);

    Service::command(FinalSettlement::FINANCE,['id'=>$paidId,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),'variable'=>'open']);
    $paidDebt['version']=2;
    rejectFinanceCommand($paidDebt,409,'Переменные расходы ещё открыты');
    Service::command(FinalSettlement::FINANCE,['id'=>$paidId,'version'=>2,'command_key'=>bin2hex(random_bytes(16)),
        'variable'=>'counted','variable_amount'=>'1500','variable_source'=>'Сохранившееся основание',
        'debt'=>'0','penalty'=>'0','finance_source'=>'Выписка','confirmed'=>'1']);
    $paidDebt['version']=3;
    $before=FinalSettlement::read($db,$paidId)['finance'];
    Service::command(FinalSettlement::APPROVE_FINANCE,$paidDebt);
    if (Importer::canonicalJson(FinalSettlement::read($db,$paidId)['finance'])!==Importer::canonicalJson($before+['no_debt'=>true])
        || Service::get($db,'invoices',$invoiceId)['paid']!=='1500.00') {
        throw new RuntimeException('The no-debt confirmation must preserve a paid expense and its previously recorded evidence.');
    }

    $scope=VariableExpenseScope::Second->namespace('rental_variable_expenses_part_one');
    $expenseKey=VariableExpenses::MONTH.':'.$zeroId;
    $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
        ->execute([$scope,$expenseKey,Importer::json(['amount'=>'12.50'])]);
    rejectFinanceCommand($noDebt,409,'По договору открыт расчёт переменных расходов');
    $db->prepare('UPDATE rental_facts SET fact_json=? WHERE namespace=? AND source_key=?')
        ->execute([Importer::json(['amount'=>'0.00']),$scope,$expenseKey]);
    $result=Service::command(FinalSettlement::APPROVE_FINANCE,$noDebt);
    $row=Service::get($db,'contracts',$zeroId);
    $approvals=FinalReview::approvals($db,$zeroId);
    $record=FinalSettlement::read($db,$zeroId)['finance'];
    if ($row['status']!=='ended' || !$approvals['finance'] || isset($approvals['legal'])
        || empty($record['no_debt']) || $record['debt']!=='0.00' || $record['penalty']!=='0.00'
        || isset($record['variable_source']) || Service::command(FinalSettlement::APPROVE_FINANCE,$noDebt)!==$result) {
        throw new RuntimeException('An audited zero-balance approval must keep the outstanding legal and return checks.');
    }
    rejectFinanceCommand(array_replace($noDebt,['version'=>2,'command_key'=>bin2hex(random_bytes(16))]),
        409,'Финансовая сверка уже подтверждена');
    echo "PASS: no expenses, paid expenses, open calculation, unknown and unpaid invoice, accountant only, no duplicate approval.\n";
} finally {
    $db->rollBack();
    foreach ($filePaths as $filePath) {
        if (is_file($filePath)) unlink($filePath);
    }
}
