<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Rental\{InvoiceReport,Service,UpdEvidence,UpdRegister};

$db=DB::pdo();
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn()))
    throw new RuntimeException('An isolated test database is required.');
$profile=$db->query("SELECT u.id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role
    WHERE p.kind='accountant' AND u.active=1 ORDER BY u.id LIMIT 1")->fetch();
if (!$profile) throw new RuntimeException('Accountant test role is required.');
$_SESSION=['user_id'=>$profile['id'],'auth_version'=>$profile['auth_version']];
$expect=static function(bool $valid,string $reason): void {
    if (!$valid) throw new RuntimeException($reason);
};
$month='2026-11';
$db->beginTransaction();
try {
    $suffix=bin2hex(random_bytes(4));
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $object=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM rental_objects')->fetchColumn();
    $contract=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $invoice=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM invoices')->fetchColumn();
    $payment=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM payments')->fetchColumn();
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Локальная сверка УПД','{}')")->execute([$party]);
    $db->prepare("INSERT INTO rental_objects(id,name,type,source_json) VALUES(?,'Локальный объект УПД','Офис','{}')")->execute([$object]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,template_type,source_json)
        VALUES(?,?,?,'2026-11-01','2026-11-01','2026-11-30',10000,'active',1,'office','{}')")
        ->execute([$contract,'LOCAL-UPD-'.$suffix,$party]);
    $db->prepare('INSERT INTO contract_objects(contract_id,object_id) VALUES(?,?)')->execute([$contract,$object]);
    $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json)
        VALUES(?,?,'2026-11-01','2026-11-30',10000,'{}')")->execute([$contract,$object]);
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,paid,issued,due,status,vat,source_json,payer_snapshot)
        VALUES(?,?,?,'Аренда',?,10000,0,'2026-11-20','2026-11-30','active',0,'{\"regular_invoice\":{}}','{\"party_type\":\"company\"}')")
        ->execute([$invoice,'LOCAL-UPD-'.$suffix,$contract,$month]);
    $db->prepare("INSERT INTO invoice_coverage(invoice_id,object_id,start_date,end_date)
        VALUES(?,?,'2026-11-01','2026-11-30')")->execute([$invoice,$object]);
    InvoiceReport::capture($db,$invoice,[['period'=>$month,'category'=>'office','gross'=>'10000.00','tax'=>'0.00']]);

    $row=static fn(): array=>UpdRegister::row($db,UpdRegister::invoices($db,$month,$invoice)[0],$month);
    $initial=$row();
    $expect(isset($initial['token']) && $initial['date']==='2026-11-30',
        'Matching unpaid company invoice must be eligible. '.($initial['question'] ?? $initial['status']));

    $db->prepare("INSERT INTO payments(id,party_id,amount,payment_date,source_json) VALUES(?,?,4000,'2026-11-21','{}')")
        ->execute([$payment,$party]);
    $db->prepare('INSERT INTO payment_allocations(payment_id,invoice_id,amount) VALUES(?,?,4000)')->execute([$payment,$invoice]);
    $db->prepare('UPDATE invoices SET paid=4000,version=version+1 WHERE id=?')->execute([$invoice]);
    $partial=$row();
    $expect(isset($partial['token']) && $partial['token']!==$initial['token']
        && $partial['allocated_paid']==='4000.00' && $partial['amount']==='10000.00',
        'A verified partial payment changes the preview identity, never the document amount.');
    $save=static fn(string $token,string $commandKey): array=>Service::command(UpdRegister::SAVE,[
        'month'=>$month,'choices'=>[$invoice=>$token],'confirmed'=>'1','command_key'=>$commandKey,
    ]);
    try {
        $save($initial['token'],bin2hex(random_bytes(16)));
        throw new LogicException('A stale token was accepted.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'Obsolete preview must be rejected.');
    }

    $db->prepare('UPDATE contract_terms SET amount=11000 WHERE contract_id=?')->execute([$contract]);
    $wrongAccrual=$row();
    $expect(!isset($wrongAccrual['token']) && str_contains($wrongAccrual['question'],'расходится'),'Contract discrepancy must block preparation.');
    $db->prepare('UPDATE contract_terms SET amount=10000 WHERE contract_id=?')->execute([$contract]);
    $db->prepare('UPDATE invoices SET paid=4500 WHERE id=?')->execute([$invoice]);
    $wrongPayment=$row();
    $expect(!isset($wrongPayment['token']) && isset($wrongPayment['payment_question']),'Allocation discrepancy must block preparation.');
    $db->prepare('UPDATE invoices SET paid=4000 WHERE id=?')->execute([$invoice]);

    $key=bin2hex(random_bytes(16));
    $save($partial['token'],$key);
    $save($partial['token'],$key);
    $save($partial['token'],bin2hex(random_bytes(16)));
    $fact=UpdEvidence::fact($db,UpdRegister::DRAFT,$invoice.':'.$month);
    $expect($fact['amount']==='10000.00' && $fact['allocated_paid']==='4000.00'
        && (int)$fact['actor_id']===(int)Auth::user()['id'],'Saved project must retain both amounts exactly.');
    $expect($row()['status']==='Проект сохранён','Saved project must be visible without a second preparation option.');
    $db->prepare('UPDATE payments SET amount=5000,version=version+1 WHERE id=?')->execute([$payment]);
    $db->prepare('UPDATE payment_allocations SET amount=5000 WHERE payment_id=? AND invoice_id=?')->execute([$payment,$invoice]);
    $db->prepare('UPDATE invoices SET paid=5000,version=version+1 WHERE id=?')->execute([$invoice]);
    $expect($row()['allocated_paid']==='5000.00'
        && UpdEvidence::fact($db,UpdRegister::DRAFT,$invoice.':'.$month)['allocated_paid']==='4000.00',
        'Current allocation must remain visible beside the historical project snapshot.');
    echo "PASS company UPD, partial payment, stale preview, two mismatch guards and idempotent project.\n";
} finally {
    $db->rollBack();
}
