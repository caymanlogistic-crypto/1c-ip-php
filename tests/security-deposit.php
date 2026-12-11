<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{FinalSettlement, Importer, SecurityDeposit, SecurityDepositCard, SecurityDepositEvidence, Service};

function check(bool $result,string $message): void {
    if (!$result) throw new RuntimeException($message);
}

check(SecurityDepositEvidence::refundPurpose('Возврат обеспечительного платежа по договору № D20-56 от 10.10.2026','D20-56'),
    'Recognize an explicit refund of deposit for the exact contract.');
check(!SecurityDepositEvidence::refundPurpose('Возврат обеспечительного платежа по договору № D20-560','D20-56'),
    'A similar contract number is not evidence.');
check(!SecurityDepositEvidence::refundPurpose('Оплата клининга по договору № D20-56','D20-56'),
    'An unrelated transfer to the same counterparty is not a refund.');
check(!SecurityDepositEvidence::refundPurpose('Возврат обеспечительного платежа по договору № D20-56 и договору № D20-62','D20-56'),
    'A payment for several contracts requires reconciliation.');

$act=['act_id'=>'old-act','act_sha256'=>hash('sha256','old act'),'act_signed_on'=>'2026-11-02'];
$agreement=hash('sha256','signed agreement');
$deadline=['date'=>'2026-11-23','source'=>'Confirmed test calendar','revision'=>hash('sha256','calendar')];
$plan=['evidence'=>$act+['agreement_id'=>'saved closing attachment','agreement_sha256'=>$agreement],'deadline'=>$deadline];
check(SecurityDepositEvidence::returnDeadline($act,$agreement,$plan)===['deadline'=>$deadline,'saved'=>true],
    'Reuse the saved deadline for the same signature and signed original.');
check(!SecurityDepositEvidence::returnDeadline($act,hash('sha256','other agreement'),$plan)['saved'],
    'A different agreement must not inherit the saved deadline.');
check(!SecurityDepositEvidence::returnDeadline(array_replace($act,['act_id'=>'new-act']),$agreement,$plan)['saved'],
    'A different act must not inherit the saved deadline.');

$db=DB::pdo();
$connection=$db->query('SELECT DATABASE() db, CURRENT_USER() account')->fetch();
$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$connection['db'])
    || $connection['account']!==$connection['db'].'@127.0.0.1'
    || $receipt['database']!==$connection['db'] || empty($receipt['isolated_test_data'])
    || str_replace('\\','/',$receipt['app_root'])!==str_replace('\\','/',APP_ROOT)
    || getenv('IPPHP_ALLOW_EXTERNAL')) throw new RuntimeException('Verified isolated task DB required.');

$paths=[];
$db->beginTransaction();
try {
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $source=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $target=$source+1;
    $invoice=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM invoices')->fetchColumn();
    $payment=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM payments')->fetchColumn();
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Deposit test','{}')")->execute([$party]);
    $add=$db->prepare("INSERT INTO contracts(id,number,party_id,start_date,end_date,status,signed,source_json)
        VALUES(?,?,?,?,?,?,1,'{}')");
    $add->execute([$source,'D20-FROM-'.$source,$party,'2020-01-01','2020-01-30','reconciling']);
    $add->execute([$target,'D20-TO-'.$target,$party,'2020-02-04','2020-12-31','active']);
    $old=['id'=>$source,'number'=>'D20-FROM-'.$source,'party_id'=>$party,'start_date'=>'2020-01-01','signed'=>1];
    $new=['id'=>$target,'number'=>'D20-TO-'.$target,'party_id'=>$party,'start_date'=>'2020-02-04','signed'=>1,'status'=>'active'];
    $makeFile=static function(string $entity,int $id,string $kind) use($db,&$paths): array {
        $file=bin2hex(random_bytes(16));
        $name=$file.'.pdf';
        $path=APP_ROOT.'/.local/documents/'.$name;
        file_put_contents($path,'Test evidence '.$file);
        $paths[]=$path;
        $sha=hash_file('sha256',$path);
        $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime,upload_order)
            VALUES(?,?,?,1,?,'Evidence.pdf',?,?,'application/pdf',
                (SELECT COALESCE(MAX(f.upload_order),0)+1 FROM (SELECT upload_order FROM rental_files) f))")
            ->execute([$file,$entity,$id,$kind,$name,$sha]);
        return ['id'=>$file,'sha256'=>$sha];
    };
    $signedTarget=$makeFile('contract',$target,'signed-contract');
    SecurityDepositEvidence::successor($db,$old,$new,['source_number'=>$old['number'],'target_number'=>$new['number']]);
    try {
        SecurityDepositEvidence::successor($db,$old,$new,['source_number'=>$old['number'],'target_number'=>'unrelated']);
        throw new LogicException('Wrong signed contract reference was accepted.');
    } catch (RuntimeException $e) {
        check($e->getCode()===409,'Unconfirmed signed D20 reference must stop the transfer.');
    }
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,paid,status,source_json)
        VALUES(?,'DEPOSIT-TEST',?,?,'Обеспечение',100000,100000,'active','{}')")->execute([$invoice,$source,SecurityDeposit::KIND]);
    $db->prepare("INSERT INTO payments(id,party_id,amount,payment_date,source_json) VALUES(?,?,100000,'2020-01-02',?)")
        ->execute([$payment,$party,Importer::json(['bank_source'=>'test','bank_external_id'=>'draft'])]);
    $db->prepare('INSERT INTO payment_allocations(payment_id,invoice_id,amount) VALUES(?,?,100000)')->execute([$payment,$invoice]);
    $makeFile('payment',$payment,'payment-order');
    $proof=SecurityDeposit::read($db,$old);
    check($proof['received']==='0.00' && $proof['unverified'] && $proof['due']===null && $proof['rows'][0]['order'],
        'Uploaded payment order and declared paid amount do not prove incoming funds.');
    $key=hash('sha256',"test\0draft");
    $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES('rental_bank_payment_identity',?,?,1)")
        ->execute([$key,Importer::json(['payment_id'=>$payment,'sha256'=>hash('sha256','test bank receipt')])]);
    $proof=SecurityDeposit::read($db,$old);
    check($proof['received']==='100000.00' && !$proof['unverified'] && $proof['free']==='100000.00',
        'An identified, allocated bank receipt is real coverage.');

    $agreement=$makeFile('contract',$source,FinalSettlement::AGREEMENT_FILE)+[
        'state'=>'signed','signed_on'=>'2020-01-31'];
    $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative)
        VALUES('rental_closing_basis',?,?,1)")
        ->execute([(string)$source,Importer::json(compact('agreement'))]);
    $signIn=static function(string $role) use($db): void {
        $db->prepare("INSERT INTO users(name,username,role,password_hash,active)
            VALUES('D20 test',?,?,?,1)")->execute([bin2hex(random_bytes(6)).'@test.invalid',$role,'unused']);
        $_SESSION=['user_id'=>(int)$db->lastInsertId(),'auth_version'=>1];
    };
    $signIn('lawyer');
    $input=['id'=>$source,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),'mode'=>'transfer',
        'amount'=>'100000.00','target'=>$target.':'.$signedTarget['id'].':'.$signedTarget['sha256'],
        'source_number'=>$old['number'],'target_number'=>'D20-LEGAL-'.(string)$target,
        'target_signed_number'=>'D20-LEGAL-'.(string)$target,'target_verified'=>'1',
        'rent_amount'=>'9523,81','rent_period'=>'2020-03','confirmed'=>'1','reason'=>'Пункт 3 подписанного D20'];
    $reject=static function(string $action,array $fields,int $status) use($input): void {
        try {
            Service::command($action,array_replace($input,['command_key'=>bin2hex(random_bytes(16))],$fields));
        } catch (RuntimeException $error) {
            check($error->getCode()===$status,'Unexpected rejection: '.$error->getMessage());
            return;
        }
        throw new LogicException('Invalid D20 command succeeded.');
    };
    $reject(SecurityDeposit::BASIS,['target_verified'=>''],422);
    $reject(SecurityDeposit::BASIS,['target_signed_number'=>'another legal number'],422);
    $reject(SecurityDeposit::BASIS,['rent_period'=>'2021-01'],422);
    $reject(SecurityDeposit::BASIS,['rent_amount'=>'100000.00'],422);
    $reject(SecurityDeposit::BASIS,['amount'=>'100000.01'],409);
    $reject(SecurityDeposit::BASIS,['target'=>$target.':'.$agreement['id'].':'.$agreement['sha256']],409);
    $result=Service::command(SecurityDeposit::BASIS,$input);
    check($result['message']==='Расчёт раздельного зачёта сохранён.','The receipt must acknowledge the calculation only.');
    check(Service::command(SecurityDeposit::BASIS,$input)===$result,'Retry must return the same command receipt.');

    $basis=SecurityDeposit::basis($db,$source);
    $signed=$basis['reference']['signed_target'];
    check($basis['target']===$target && $signed['id']===$signedTarget['id'] && $signed['sha256']===$signedTarget['sha256']
        && $signed['number']===$input['target_number'] && $basis['rent']['amount']==='9523.81' && $basis['rent']['period']==='2020-03',
        'The legal number and calculation must be bound to the exact signed successor file.');
    $reject(SecurityDeposit::BASIS,['version'=>2,'rent_amount'=>'','rent_period'=>'','target_number'=>$new['number']],409);
    $makeFile('contract',$target,'signed-contract');
    $reject(SecurityDeposit::BASIS,['version'=>2,'reason'=>'Повтор после замены подписанного файла'],409);
    $signIn('accountant');
    $reject(SecurityDeposit::BASIS,['version'=>2],403);
    $reject(SecurityDeposit::TRANSFER,['version'=>2,'target'=>$target],409);
    $before=SecurityDeposit::read($db,$old);
    check($before['free']==='100000.00' && !$before['moves'] && !SecurityDeposit::movements($db,$target),
        'Preparing a split cannot move or reuse any money.');
    $preview=SecurityDepositCard::action($source,SecurityDeposit::TRANSFER);
    check(str_contains($preview,'Зачёт пока не проведён.') && !str_contains($preview,'action="/rental/action"'),
        'The old transfer dialog must show the split without submitting a transfer.');

    echo "PASS deposit evidence, legacy D20, split preparation, permissions and no transfer.\n";
} finally {
    $db->rollBack();
    foreach ($paths as $path) if (is_file($path)) unlink($path);
}
