<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Integrations\{Config,OnecMapping,Support,YakovlevImport};
use Modules\Rental\{Access,DocumentSchedulePage,InvoiceReport,Service,UpdAmountDecision,UpdCard,UpdClosing,UpdEvidence,UpdInvoiceDifference,UpdOnecCheck,UpdPaymentPurpose,UpdReconciliation,UpdRegister};

$db=DB::pdo();
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn()))
    throw new RuntimeException('An isolated test database is required.');
$profile=$db->query("SELECT u.id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role
    WHERE p.kind='accountant' AND u.active=1 ORDER BY u.id LIMIT 1")->fetch();
if (!$profile) throw new RuntimeException('Accountant test role is required.');
$admin=$db->query("SELECT id AS user_id,auth_version FROM users WHERE role='admin' AND active=1 ORDER BY id LIMIT 1")->fetch();
$manager=$db->query("SELECT u.id AS user_id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role
    WHERE p.kind='manager' AND u.active=1 ORDER BY u.id LIMIT 1")->fetch();
if (!$admin || !$manager) throw new RuntimeException('Administrator and manager test roles are required.');
$accountant=['user_id'=>$profile['id'],'auth_version'=>$profile['auth_version']];
$_SESSION=$accountant;
$expect=static function(bool $valid,string $reason): void {
    if (!$valid) throw new RuntimeException($reason);
};
$month='2026-11';
$fixtureBlobs=[];
$db->beginTransaction();
try {
    $suffix=bin2hex(random_bytes(4));
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $object=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM rental_objects')->fetchColumn();
    $contract=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $invoice=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM invoices')->fetchColumn();
    $payment=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM payments')->fetchColumn();
    $partyRef=Support::uuid();
    $contractRef=Support::uuid();
    $invoiceRef=Support::uuid();
    $bankRef=Support::uuid();
    $currency=Support::uuid();
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Локальная сверка УПД',?)")
        ->execute([$party,Support::json(['Ref_Key'=>$partyRef])]);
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

    $active=UpdRegister::invoices($db,$month);
    $expect(in_array($invoice,array_map('intval',array_column($active,'id')),true),
        'The accountant can see the issued invoice in the batch-readable register.');
    $setContractStatus=$db->prepare('UPDATE contracts SET status=? WHERE id=?');
    $setContractStatus->execute(['draft',$contract]);
    $expect(Access::readableContractIds([$contract])===[] && UpdRegister::invoices($db,$month,$invoice)===[],
        'Batch and individual reads both exclude a draft not visible to the accountant.');
    $setContractStatus->execute(['active',$contract]);

    $row=static fn(): array=>UpdRegister::row($db,UpdRegister::invoices($db,$month,$invoice)[0],$month);
    $initial=$row();
    $expect(isset($initial['token']) && $initial['date']==='2026-11-30',
        'Matching unpaid company invoice must be eligible. '.($initial['question'] ?? $initial['status']));
    $_GET=['month'=>$month,'flag'=>'figures'];
    $withoutArchive=UpdCard::page();
    $expect(str_contains($withoutArchive,'&amp;id='.$invoice.'&amp;flag=figures')
        && str_contains($withoutArchive,'Нет данных о счёте 1С'),
        'The common discrepancies filter also includes a row without data from 1C.');
    $expect(preg_match('~<div[^>]+\bdata-upd-prepare[^>]+\shidden>~',$withoutArchive)===1
        && !str_contains($withoutArchive,'data-upd-toolbar-with-draft'),
        'The discrepancies tab hides the top preparation control.');
    $_GET=['month'=>$month,'flag'=>'figures','id'=>$invoice,'view'=>'issue'];
    $missing=UpdCard::page();
    $expect(str_contains($missing,'В загруженных данных 1С связанного счёта нет')
        && str_contains($missing,'Проверьте счёт в 1С, контрагента, договор и месяц начислений')
        && !str_contains($missing,'Данные УПД') && !str_contains($missing,'Сверка сумм'),
        'The missing invoice explains which details to check.');
    $db->exec('SAVEPOINT upd_revoked');
    $revokedInvoice=$invoice+1;
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,paid,issued,due,status,vat,source_json)
        VALUES(?,'25',?,'Аренда',?,300000,0,'2026-11-20','2026-11-30','revoked',0,'{}')")
        ->execute([$revokedInvoice,$contract,$month]);
    $revokedRow=static function(string $flag) use ($month,$revokedInvoice): string {
        $_GET=['month'=>$month,'flag'=>$flag];
        $rows=array_filter(explode('</tr>',UpdCard::page()),static fn(string $html): bool=>
            str_contains($html,'/rental/invoice?id='.$revokedInvoice.'"'));
        return reset($rows) ?: '';
    };
    $expect(preg_match('/<tr data-upd-group="excluded"[^>]* hidden>/',$revokedRow('figures'))===1,
        'The revoked invoice is outside the visible discrepancies.');
    $excluded=$revokedRow('excluded');
    $expect(preg_match('/<tr data-upd-group="excluded"[^>]* hidden>/',$excluded)===0
        && str_contains($excluded,'Счёт отменён в ERP.') && str_contains($excluded,'ERP № 25')
        && !str_contains($excluded,'Разобрать'),'The revoked invoice and its record are still visible under Excluded.');
    $db->exec('ROLLBACK TO SAVEPOINT upd_revoked');
    $_GET=['month'=>$month,'flag'=>'figures','view'=>'prepare'];
    $blockedPreview=UpdCard::page();
    $expect(str_contains($blockedPreview,'В списке снова есть открытые расхождения.')
        && !str_contains($blockedPreview,'data-upd-draft-save'),'A direct preview URL also checks for open discrepancies.');
    $basisToken=static function() use ($db,$month,$row): ?string {
        $current=$row();
        $bill=$current['invoice'];
        $amounts=[];
        $charge=UpdReconciliation::amounts($db,$bill,$current,$month,$amounts)['charge'];
        return UpdAmountDecision::basisToken($bill,$current,UpdOnecCheck::compare($charge,null,null));
    };
    $resolveBasis=static fn(string $source,string $token,string $key): array=>Service::command(UpdAmountDecision::SAVE,[
        'month'=>$month,'id'=>$invoice,'context'=>'basis','source'=>$source,'token'=>$token,'command_key'=>$key,
    ]);
    $token=$basisToken();
    $_SESSION=$admin;
    $resolveBasis('skip',$token,bin2hex(random_bytes(16)));
    $expect(UpdAmountDecision::basisDecision($db,$row()['invoice'],$month,$token)['actor_role']==='admin',
        'An administrator can save a missing-basis decision under their own role.');
    $_SESSION=$accountant;
    $_GET=['month'=>$month];
    $expect(str_contains(UpdCard::page(),'Не выставлять УПД'),'The decision to skip a missing basis is visible in the main list.');
    $db->prepare('UPDATE invoices SET version=version+1 WHERE id=?')->execute([$invoice]);
    try {
        $resolveBasis('issue',$token,bin2hex(random_bytes(16)));
        throw new LogicException('The old basis form was accepted after the invoice changed.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'A stale basis decision must be rejected.');
    }
    $key=bin2hex(random_bytes(16));
    $resolveBasis('issue',$basisToken(),$key);
    $resolveBasis('issue',$basisToken(),$key);
    $expect(str_contains(UpdCard::page(),'Выставить УПД') && !UpdEvidence::fact($db,UpdRegister::DRAFT,$invoice.':'.$month),
        'The basis decision to issue resolves the issue without creating a draft.');
    $_GET=[];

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

    $db->exec('SAVEPOINT upd_terms_change');
    $lease=Access::contract($contract);
    $lease['servicing_document_id']=1;
    $lease['servicing_effective_date']='2026-11-17';
    $db->prepare("UPDATE contract_terms SET effective_date='2026-11-01',superseded_on='2026-11-16' WHERE contract_id=?")
        ->execute([$contract]);
    $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,effective_date,source_json)
        VALUES(?,?,'2026-11-01','2026-11-30',8000,'2026-11-17','{}')")->execute([$contract,$object]);
    $charge=static fn(array $lease)=>Modules\Rental\MonthlyRentReconciliation::contractAmount($db,$lease,$month);
    $expect($charge($lease)==='9066.67','The service month must include 16 days at the old price and 14 days at the new price.');
    $db->prepare("UPDATE contract_terms SET superseded_on='2026-11-15' WHERE contract_id=? AND superseded_on IS NOT NULL")
        ->execute([$contract]);
    $expect($charge($lease)==='3733.33','A break before the first confirmed servicing date cannot establish continuous rent.');
    $db->exec('ROLLBACK TO SAVEPOINT upd_terms_change');
    $db->prepare('UPDATE contract_terms SET amount=11000 WHERE contract_id=?')->execute([$contract]);
    $wrongAccrual=$row();
    $expect(!isset($wrongAccrual['token']) && str_contains($wrongAccrual['question'],'расходится'),'Contract discrepancy must block preparation.');
    $db->prepare('UPDATE contract_terms SET amount=10000 WHERE contract_id=?')->execute([$contract]);
    $db->prepare('UPDATE invoices SET paid=4500 WHERE id=?')->execute([$invoice]);
    $wrongPayment=$row();
    $expect(!isset($wrongPayment['token']) && isset($wrongPayment['payment_question']),'Allocation discrepancy must block preparation.');
    $db->prepare('UPDATE invoices SET paid=4000 WHERE id=?')->execute([$invoice]);

    try {
        $save($partial['token'],bin2hex(random_bytes(16)));
        throw new LogicException('A project without 1C evidence was accepted.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409 && str_contains($error->getMessage(),'в 1С'),'A missing 1C comparison must block the command.');
    }
    $binding=$db->prepare("INSERT INTO rental_source_bindings(namespace,collection,source_id,entity_type,entity_id,relation_kind,evidence_json,mapping_hash)
        VALUES('local-upd-test',?,?,?,?,?,'{}',?)");
    $mapping=hash('sha256',$suffix);
    $binding->execute(['Catalog_ДоговорыКонтрагентов',$contractRef,'contract',$contract,'rental_contract',$mapping]);
    $binding->execute(['Document_СчетНаОплатуПокупателю',$invoiceRef,'invoice',$invoice,'invoice_control',$mapping]);
    $archive=static function(string $kind,string $ref,string $date,array $record,string $amount='10000.00') use ($db,$suffix,&$fixtureBlobs): void {
        $raw=Support::json(['fields'=>['record'=>['Ref_Key'=>$ref]+$record]]);
        $path=Config::store()->put('records',$raw);
        $fixtureBlobs[]=$path;
        $db->prepare("INSERT INTO external_documents(id,provider,source_id,account_id,document_date,number,title,amount,status,raw_sha256,raw_path,batch_id)
            VALUES(?,?,?,?,?,?,?,?,'Проведён',?,?,?)")
            ->execute([Support::uuid(),YakovlevImport::PROVIDER,$kind.':'.$ref,$kind,$date,'LOCAL-UPD-'.$suffix,
                'Локальная сверка УПД',$amount,hash('sha256',$raw),$path,Support::uuid()]);
    };
    $archive('invoices',$invoiceRef,'2026-11-20',[
        'Number'=>'LOCAL-UPD-'.$suffix,'Date'=>'2026-11-20T00:00:00','Posted'=>true,'DeletionMark'=>false,
        'Организация_Key'=>OnecMapping::ORGANIZATION,'СуммаДокумента'=>'10000.00',
        'Контрагент_Key'=>$partyRef,'ДоговорКонтрагента_Key'=>$contractRef,'ВалютаДокумента_Key'=>$currency,
        'СуммаВключаетНДС'=>true,'Услуги'=>[['Содержание'=>'Аренда офиса за ноябрь 2026 г.','Сумма'=>'10000.00',
            'Количество'=>'1','Цена'=>'10000.00','СтавкаНДС'=>'НДС5','СуммаНДС'=>'476.19','Номенклатура'=>Support::uuid()]],
    ]);
    $compare=static fn(): array=>UpdOnecCheck::load($db,$month)[$invoice];
    $decide=static fn(string $source,string $token,string $commandKey): array=>Service::command(UpdAmountDecision::SAVE,[
        'month'=>$month,'id'=>$invoice,'source'=>$source,'token'=>$token,'command_key'=>$commandKey,
    ]);
    $invoiceRow=['contract_id'=>$contract];
    $paymentToken=UpdAmountDecision::paymentToken($compare());
    $expect($paymentToken!==null,'A linked invoice with confirmed zero bank receipts needs a decision.');
    $_GET=['month'=>$month,'flag'=>'figures','id'=>$invoice,'view'=>'amount'];
    $noPayment=UpdCard::page();
    $expect(str_contains($noPayment,'В 1С выставлено') && str_contains($noPayment,'Если оплата уже поступила')
        && str_contains($noPayment,'Для фактического выпуска понадобится подтверждённая оплата.')
        && !str_contains($noPayment,'Сверка сумм'),
        'The dialog explains zero payment and what the issue decision does.');
    $noIssueKey=bin2hex(random_bytes(16));
    $_SESSION=$admin;
    $decide('skip',$paymentToken,$noIssueKey);
    $decide('skip',$paymentToken,$noIssueKey);
    $paymentDecision=UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true);
    $expect($paymentDecision['source']==='skip' && $paymentDecision['actor_id']===(int)$admin['user_id']
        && $paymentDecision['actor_role']==='admin',
        'An administrator can close a no-payment issue, with the author recorded.');
    $_SESSION=$accountant;
    $_GET=['month'=>$month];
    $expect(str_contains(UpdCard::page(),'Не выставлять УПД'),'The decision to skip closes the question.');
    $_GET=[];
    $db->prepare('UPDATE contract_terms SET amount=10500 WHERE contract_id=?')->execute([$contract]);
    $_GET=['month'=>$month,'flag'=>'figures','id'=>$invoice,'view'=>'amount'];
    $expect(str_contains(UpdCard::page(),'ERP рассчитала 10 500,00 ₽, в 1С выставлено 10 000,00 ₽. 1С меньше на 500,00 ₽.'),
        'The discrepancy describes the actual calculated and billed amounts and their difference.');
    $decide('onec',UpdAmountDecision::token($compare()),bin2hex(random_bytes(16)));
    $decide('issue',UpdAmountDecision::paymentToken($compare()),bin2hex(random_bytes(16)));
    $expect(UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true)['source']==='issue'
        && !UpdEvidence::fact($db,UpdRegister::DRAFT,$invoice.':'.$month),
        'Decision to issue closes the question without creating or sending a UPD.');
    $db->prepare('UPDATE contract_terms SET amount=10000 WHERE contract_id=?')->execute([$contract]);
    $db->exec('SAVEPOINT upd_shortfall');
    $archive('parties',$partyRef,'1000-01-01',['ЮридическоеФизическоеЛицо'=>'ЮридическоеЛицо','DeletionMark'=>false]);
    $partialBank=Support::uuid();
    $archive('bank_in',$partialBank,'2026-11-21',[
        'Posted'=>true,'DeletionMark'=>false,'ВидОперации'=>'ОплатаПокупателя','Организация_Key'=>YakovlevImport::ORGANIZATION,
        'Контрагент_Key'=>$partyRef,'ВалютаДокумента_Key'=>$currency,
        'РасшифровкаПлатежа'=>[['LineNumber'=>1,'СчетНаОплату_Key'=>$invoiceRef,'СуммаПлатежа'=>'9999.97',
            'СуммаВозврата'=>'0.00','СуммаВзаиморасчетов'=>'9999.97']],
    ],'9999.97');
    $db->prepare('UPDATE payments SET source_json=?,amount=9999.97 WHERE id=?')->execute([Support::json(['bank_external_id'=>$partialBank]),$payment]);
    $db->prepare('UPDATE payment_allocations SET amount=9999.97 WHERE invoice_id=? AND payment_id=?')->execute([$invoice,$payment]);
    $db->prepare('UPDATE invoices SET paid=9999.97 WHERE id=?')->execute([$invoice]);
    $shortCheck=$compare();
    $shortToken=UpdAmountDecision::paymentToken($shortCheck);
    $expect($shortToken!==null && UpdAmountDecision::shortfall($shortCheck)==='0.03' && !$shortCheck['bank_confirmed'],
        'A linked receipt 3 kopecks short creates a separate payment decision, without full payment confirmation.');
    $_GET=['month'=>$month,'flag'=>'figures','id'=>$invoice,'view'=>'amount'];
    $shortForm=UpdCard::page();
    $expect(str_contains($shortForm,'form="upd-amount-decision" name="source" value="'.UpdAmountDecision::PAID_AMOUNT.'">Выпустить УПД на сумму оплаты')
        && str_contains($shortForm,'class="btn btn-danger" form="upd-amount-decision" name="source" value="'.UpdAmountDecision::BILLED_AMOUNT.'">Выпустить УПД на сумму счёта 1С')
        && str_contains($shortForm,'Не хватает 0,03') && str_contains($shortForm,'>Отмена</button>')
        && !str_contains($shortForm,'Согласовать расхождение') && !str_contains($shortForm,'name="explanation"'),
        'A partial payment presents two explicit amounts and cancellation without a comment.');
    $fullInput=['month'=>$month,'id'=>$invoice,'source'=>UpdAmountDecision::BILLED_AMOUNT,'token'=>$shortToken,
        'command_key'=>bin2hex(random_bytes(16))];
    foreach ([[$manager,$fullInput,403],[$accountant,array_replace($fullInput,['source'=>UpdAmountDecision::SHORTFALL]),422],
        [$accountant,array_replace($fullInput,['source'=>'issue']),422]] as [$session,$input,$code]) {
        $_SESSION=$session;
        try {
            Service::command(UpdAmountDecision::SAVE,$input);
            throw new LogicException('An invalid shortfall decision was accepted.');
        } catch (RuntimeException $error) {
            $expect($error->getCode()===$code,'Shortfall must respect permissions and the two explicit choices.');
        }
    }
    $_SESSION=$accountant;
    $eligible=static fn(): array=>UpdClosing::eligible($db,$row()['invoice'],$compare(),$month);
    $legacy=['token'=>$shortToken,'source'=>UpdAmountDecision::SHORTFALL,'shortfall'=>'0.03','explanation'=>'Историческое решение'];
    $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES('rental_upd_payment_decision',?,?,1)
        ON DUPLICATE KEY UPDATE fact_json=?,operative=1")
        ->execute([$contract.':'.$month,Support::json($legacy),Support::json($legacy)]);
    $expect(isset($eligible()['reason']),'A legacy review-only decision is not a release approval.');
    $_GET=['month'=>$month,'flag'=>'figures'];
    $expect(preg_match('~<tr data-upd-group="figures"[^>]*(?<! hidden)>(?:(?!</tr>).)*'.preg_quote('LOCAL-UPD-'.$suffix,'~').'~s',UpdCard::page())===1,
        'A legacy review-only decision returns to discrepancies until the amount is explicitly chosen.');
    Service::command(UpdAmountDecision::SAVE,$fullInput);
    Service::command(UpdAmountDecision::SAVE,$fullInput);
    $accepted=UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true);
    $fullBasis=$eligible();
    $expect($accepted['amount']==='10000.00' && $accepted['shortfall']==='0.03' && $fullBasis['amount']==='10000.00'
        && $fullBasis['received_amount']==='9999.97' && $fullBasis['lines'][0]['gross']==='10000.00' && $fullBasis['tax']==='476.19'
        && $accepted['actor_id']===(int)$accountant['user_id'] && $compare()===$shortCheck
        && $row()['invoice']['paid']==='9999.97','A full invoice choice preserves the actual payment and admits the original amounts.');
    $_GET=['month'=>$month,'flag'=>'review'];
    $expect(preg_match('~<tr data-upd-group="resolved"[^>]*(?<! hidden)>(?:(?!</tr>).)*Сумма счёта 1С принята для УПД~s',UpdCard::page())===1,
        'The full invoice choice is visible in the no-discrepancies tab.');
    $db->exec('SAVEPOINT upd_shortfall_accepted');
    $db->prepare('UPDATE payment_allocations SET amount=9999.98 WHERE invoice_id=? AND payment_id=?')->execute([$invoice,$payment]);
    $expect(UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true)===[] && isset($eligible()['reason']),
        'A change in the confirmed amount sends the shortfall back to review.');
    $db->exec('ROLLBACK TO SAVEPOINT upd_shortfall_accepted');
    Service::command(UpdAmountDecision::REOPEN,['month'=>$month,'id'=>$invoice,'context'=>'amount',
        'token'=>UpdAmountDecision::reopenToken([],$accepted),'command_key'=>bin2hex(random_bytes(16))]);
    $_GET=['month'=>$month,'flag'=>'figures'];
    $expect(UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true)===[]
        && str_contains(UpdCard::page(),'Оплата расходится'),'Reopening restores the actual discrepancy.');
    $paidInput=array_replace($fullInput,['source'=>UpdAmountDecision::PAID_AMOUNT,'command_key'=>bin2hex(random_bytes(16))]);
    $db->exec('SAVEPOINT paid_authority');
    $db->prepare("UPDATE external_documents SET amount=9999.98 WHERE provider=? AND source_id=?")
        ->execute([YakovlevImport::PROVIDER,'bank_in:'.$partialBank]);
    try {
        Service::command(UpdAmountDecision::SAVE,$paidInput);
        throw new LogicException('An unconfirmed payment was accepted.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'A conflicting bank receipt blocks the new choice.');
    }
    $db->exec('ROLLBACK TO SAVEPOINT paid_authority');
    Service::command(UpdAmountDecision::SAVE,$paidInput);
    Service::command(UpdAmountDecision::SAVE,$paidInput);
    $paidDecision=UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true);
    $basis=$eligible();
    $expect($paidDecision['amount']==='9999.97' && $paidDecision['shortfall']==='0.03'
        && $basis['amount']==='9999.97' && $basis['billed_amount']==='10000.00'
        && $basis['lines'][0]['gross']==='9999.97' && $basis['tax']==='476.19'
        && $row()['invoice']['amount']==='10000.00' && $row()['invoice']['paid']==='9999.97',
        'The explicit paid decision admits the exact journal amount and preserves the invoice debt.');
    $expect(isset(UpdClosing::eligible($db,$row()['invoice'],array_replace($compare(),['party_type'=>'person']),$month)['reason']),
        'Physical persons stay out of closing even after a payment decision.');
    $expect(isset(UpdClosing::eligible($db,array_replace($row()['invoice'],['payer_snapshot'=>'{"party_type":"person"}']),
        $compare(),$month)['reason']),'A conflicting personal payer snapshot also blocks closing.');
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,paid,issued,due,status,vat,source_json)
        VALUES(?,'OPEN-UPD-DIFFERENCE',?,'Аренда',?,3000,0,'2026-11-20','2026-11-30','active',0,'{}')")
        ->execute([$invoice+1,$contract,$month]);
    $schedule=static function(?string $cycle='2026-11',string $today='2026-12-24'): string {
        $previous=$_GET;
        try {
            $_GET=$cycle===null ? [] : ['month'=>$cycle];
            return DocumentSchedulePage::page(new DateTimeImmutable($today,new DateTimeZone('Europe/Moscow')));
        } finally { $_GET=$previous; }
    };
    $counts=UpdClosing::scheduleCounts($db,$month);
    $scheduleHtml=$schedule();
    $expect($counts['ready']>=1 && $counts['discrepancies']>=1
        && str_contains($scheduleHtml,'Готово к выпуску ещё <strong>'.$counts['ready'].'</strong>')
        && str_contains($scheduleHtml,'Счетов с расхождениями <strong>'.$counts['discrepancies'].'</strong>')
        && str_contains($scheduleHtml,'/rental/upd?month='.$month)
        && str_contains($scheduleHtml,'30.11.2026'),'The schedule shows the actual eligible accounts and open issues for its selected period.');
    $expect(substr_count($scheduleHtml,'>Сверить УПД</a>')===1 && !str_contains($scheduleHtml,'/rental/upd?month=2026-12'),
        'The early review is hidden on December 24.');
    $db->exec('SAVEPOINT advance_schedule');
    foreach (['office','parking'] as $index=>$category) {
        $id=$invoice+2+$index;
        $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,paid,issued,due,status,vat,source_json)
            VALUES(?,?,?,'Аренда','2027-01',3000,0,'2026-12-18','2026-12-25','active',0,'{}')")
            ->execute([$id,'ADVANCE-'.$category,$contract]);
        InvoiceReport::capture($db,$id,[['period'=>'2027-01','category'=>$category,'gross'=>'3000.00','tax'=>'0.00']]);
    }
    foreach (['2026-12-25','2026-12-27'] as $date) {
        $opening=$schedule(null,$date);
        $expect(substr_count($opening,'>Сверить УПД</a>')===2
            && str_contains($opening,'/rental/upd?month=2026-11')
            && str_contains($opening,'/rental/document-schedule?month=2026-12&amp;upd_status=1')
            && !str_contains($opening,'/rental/document-schedule?month=2027-01&amp;upd_status=1')
            && !str_contains($opening,'/rental/upd?month=2027-01')
            && preg_match('~Счета за аренду.*?За январь 2027.*?Выставление УПД за аренду.*?За декабрь 2026.*?25\.12\.2026.*?30\.12\.2026.*?/rental/upd\?month=2026-12&amp;schedule=2026-11~su',$opening)===1,
            'On '.$date.' the December close follows the January advances and uses the December registry, totals and workday.');
    }
    $expect(substr_count($schedule(null,'2026-12-30'),'/rental/upd?month=2026-12')===1
        && !str_contains($schedule(null,'2026-12-30'),'/rental/upd?month=2027-01'),
        'On release day December is the single regular row without an advance UPD for January.');
    $_GET=['month'=>'2026-12','schedule'=>'2026-11'];
    $decemberRegister=UpdCard::page();
    $expect(str_contains($decemberRegister,'Декабрь 2026')
        && !str_contains($decemberRegister,'ADVANCE-office') && !str_contains($decemberRegister,'ADVANCE-parking')
        && str_contains($decemberRegister,'href="/rental/document-schedule?month=2026-11"')
        && !UpdClosing::journal($db,'2026-12') && !UpdClosing::journal($db,'2027-01'),
        'Opening December excludes January rent invoices and starts no closing batch.');
    $db->exec('ROLLBACK TO SAVEPOINT advance_schedule');
    $_GET=['month'=>$month,'flag'=>'review'];
    $html=UpdCard::page();
    $expect(str_contains($html,'data-upd-toolbar-with-draft')
        && str_contains($html,'>Подготовить УПД по счетам без расхождений</a>'),
        'The no-discrepancies tab allows preparation while a separate invoice needs review.');
    $_GET['view']='prepare';
    $html=UpdCard::page();
    $expect(str_contains($html,'Сумма оплаты принята для УПД') && !str_contains($html,'В списке снова есть открытые расхождения.')
        && !str_contains($html,'OPEN-UPD-DIFFERENCE'),'Preparation uses the approved payment and leaves out the unresolved invoice.');
    $expect(str_contains($html,'нужно настроить выпуск в 1С и Диадоке')
        && preg_match('~<button[^>]+ disabled[^>]*>Массовый выпуск по счетам без расхождений</button>~',$html)===1
        && preg_match('~<button[^>]+ disabled[^>]*>Создать пробный УПД</button>~',$html)===1,
        'The forecast shows why the two visible release buttons are unavailable before configuration.');
    $profilePath=APP_ROOT.'/.local/onec-yakovlev-monthly-closing-'.$month.'.json';
    $profile=fopen($profilePath,'xb');
    if (!$profile) throw new RuntimeException('An unused local monthly closing profile is required.');
    try {
        fwrite($profile,Support::json(['scope'=>'yakovlev-monthly-rent-draft','month'=>$month,
            'samples'=>[Support::uuid()=>Support::uuid()]]));
        fclose($profile);
        putenv('APP_STAND=ui');
        $today=date('Y-m-d');
        $selectedDate=(new DateTimeImmutable('+3 days'))->format('Y-m-d');
        $expect(UpdClosing::date($month)===$today,'An approved monthly profile enables release dated today.');
        $livePreview=UpdCard::page();
        $expect(preg_match('~<button[^>]+>Создать пробный УПД</button>~',$livePreview,$trialButton)===1
            && !str_contains($trialButton[0],' disabled') && !str_contains($livePreview,'OPEN-UPD-DIFFERENCE')
            && str_contains($livePreview,'value="'.$today.'" data-upd-date-picker'),
            'The reviewed tab opens trial release with a date field defaulting to today.');
        $expect(preg_match('~<button[^>]+>Массовый выпуск по счетам без расхождений</button>~',$livePreview,$batchButton)===1
            && !str_contains($batchButton[0],' disabled'),'Mass release is available before a trial when the invoices are ready.');
        $request=['month'=>$month,'confirmed'=>'1','document_date'=>$selectedDate];
        $_SESSION=$manager;
        try {
            Service::command(UpdClosing::BATCH,$request+['command_key'=>Support::uuid()]);
            throw new LogicException('A manager could start mass release.');
        } catch (RuntimeException $error) {
            $expect($error->getCode()===403,'Only an accountant or administrator can start release.');
        } finally {
            $_SESSION=$accountant;
        }
        $db->exec('SAVEPOINT before_trial');
        $firstBatch=Service::command(UpdClosing::BATCH,$request+['command_key'=>Support::uuid()]);
        $firstEntry=UpdClosing::journal($db,$month)[$invoice];
        $expect(isset($firstBatch['batch']) && $firstEntry['date']===$selectedDate && $firstEntry['month']===$month,
            'Mass release works without a trial and keeps the selected date separate from the rental month.');
        $db->exec('ROLLBACK TO SAVEPOINT before_trial');
        $trialRequest=$request+['id'=>$invoice,'command_key'=>Support::uuid()];
        try {
            Service::command(UpdClosing::TRIAL,array_replace($trialRequest,['document_date'=>'2026-02-30']));
            throw new LogicException('An invalid release date was accepted.');
        } catch (RuntimeException $error) {
            $expect($error->getCode()===422,'An invalid release date is rejected before queueing.');
        }
        $trial=Service::command(UpdClosing::TRIAL,$trialRequest);
        $entry=UpdClosing::journal($db,$month)[$invoice];
        $expect($trial['next']===$invoice && $entry['basis']['amount']==='9999.97' && $entry['date']===$selectedDate
            && Service::command(UpdClosing::TRIAL,$trialRequest)==$trial,'Trial persists the chosen date and repeating it returns the same reservation.');
        $entry['state']='rolled_back';
        $entry['stage']='Пробный выпуск откачен';
        $entry['was_saved']=true;
        $saveTrial=$db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='rental_upd_closing' AND source_key=?");
        $saveTrial->execute([Support::json(array_replace($entry,['mode'=>'sample'])),$month.':'.$invoice]);
        $expect(!str_contains(UpdCard::page(),'Пробный выпуск откачен'),
            'A rolled-back five-company probe also restores the ordinary row status.');
        $saveTrial->execute([Support::json($entry),$month.':'.$invoice]);
        $livePreview=UpdCard::page();
        $expect(!str_contains($livePreview,'Пробный выпуск откачен') && str_contains($livePreview,'>Готов к выпуску</span>'),
            'A rolled-back trial restores readiness and does not claim that a shortfall now matches.');
        foreach (['Создать пробный УПД','Пробный выпуск на 5 компаний','Массовый выпуск по счетам без расхождений'] as $label) {
            $expect(preg_match('~<button class="btn btn-success-solid"[^>]*>'.preg_quote($label,'~').'</button>~',$livePreview)===1,
                'Each creation action uses the green button style.');
        }
        $expect(preg_match('~<button[^>]+>Массовый выпуск по счетам без расхождений</button>~',$livePreview,$batchButton)===1
            && !str_contains($batchButton[0],' disabled'),'Ready invoices remain available for release after rolling back a trial.');
        foreach (['all','figures'] as $filtered) {
            $_GET=['month'=>$month,'flag'=>$filtered];
            $toolbar=UpdCard::page();
            $expect(preg_match('~<div[^>]+\bdata-upd-prepare[^>]+\shidden>~',$toolbar)===1
                && !str_contains($toolbar,'data-upd-toolbar-with-draft'),
                'The top control stays hidden outside the reviewed tab after the scheduled date if there are issues.');
            $_GET=['month'=>$month,'view'=>'prepare','flag'=>$filtered];
            $expect(!str_contains(UpdCard::page(),'data-upd-closing-action="upd.closing-batch"'),
                'Mass release is hidden in All with unresolved issues and in Discrepancies.');
        }
        $batch=Service::command(UpdClosing::BATCH,$request+['command_key'=>Support::uuid()]);
        $journal=UpdClosing::journal($db,$month);
        $expect(isset($batch['batch']) && $journal[$invoice]['mode']==='batch' && $journal[$invoice]['date']===$selectedDate && !isset($journal[$invoice+1]),
            'Mass release reserves ready invoices while leaving unresolved ones out.');
        $queued=UpdClosing::scheduleCounts($db,$month);
        $expect($queued['pending']===$counts['pending']+1 && $queued['ready']===$counts['ready']-1,
            'A reserved invoice moves from ready to the queue in the schedule.');
        $queuedBatch=Modules\Rental\UpdClosingBatch::current($db,$month);
        $queuedBatch['created']=time()-60;
        $db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='rental_upd_closing_batch' AND source_key=?")
            ->execute([Support::json($queuedBatch),$month]);
        $resume=Service::command(UpdClosing::BATCH,array_replace($request,['document_date'=>$today,'command_key'=>Support::uuid()]));
        $expect(isset($resume['batch']) && UpdClosing::journal($db,$month)===$journal,
            'Continuing a paused batch preserves reserved dates and identifiers.');
        $finish=$db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='rental_upd_closing' AND source_key=?");
        $edoReason='В Диадоке нет действующего обмена с контрагентом по ИНН и КПП.';
        $finish->execute([Support::json(array_replace($journal[$invoice],['state'=>'onec_only','edo_reason'=>$edoReason])),$month.':'.$invoice]);
        $issued=UpdClosing::scheduleCounts($db,$month);
        $incompleteSchedule=$schedule();
        $expect($issued['issued']===$counts['issued']+1 && $issued['onec_only']===$counts['onec_only']+1
            && in_array('Локальная сверка УПД',$issued['no_exchange'],true) && $issued['discrepancies']===$counts['discrepancies']
            && str_contains($incompleteSchedule,'Примите решение по расхождениям и запустите массовый выпуск ещё раз.')
            && !str_contains($incompleteSchedule,'Выпуск УПД за месяц завершён'),
            'A completed 1C release counts as issued while the open discrepancy prevents the final message.');
        $_GET=['month'=>$month];
        $expect(str_contains(UpdCard::page(),'<span class="registry-ui-status registry-ui-error">В ЭДО не отправлено. '.$edoReason.'</span>'),
            'The register highlights the reason for issuing only in 1C in red.');
        $db->prepare("UPDATE invoices SET status='revoked' WHERE id=?")->execute([$invoice+1]);
        $remaining=UpdClosing::scheduleCounts($db,$month);
        $expect($remaining['discrepancies']===$issued['discrepancies']-1
            && str_contains($schedule(),'Выпуск УПД за месяц завершён')===($remaining['remaining']===0),
            'An excluded invoice does not hold up the final status.');
        $finish->execute([Support::json(array_replace($journal[$invoice],['state'=>'saved'])),$month.':'.$invoice]);
        $drafts=UpdClosing::scheduleCounts($db,$month);
        $expect($drafts['issued']===$remaining['issued'] && $drafts['drafts']===$remaining['drafts']+1
            && $drafts['onec_only']===$remaining['onec_only']-1 && str_contains($schedule(),'Сохранено в черновиках Диадока'),
            'A confirmed Diadoc draft is counted once in the release and remains identified as a draft.');
        $_GET=['month'=>$month,'view'=>'prepare'];
        $expect(str_contains(UpdCard::page(),'>Запустить массовый выпуск</button>'),
            'All shows the mass release control after the last discrepancy is resolved.');
        $_GET=['month'=>$month];
        $expect(str_contains(UpdCard::page(),'data-upd-toolbar-with-draft')
            && str_contains(UpdCard::page(),'>Подготовить УПД за месяц</a>'),
            'All shows the top preparation action once there are no discrepancies.');
        $decemberPath=APP_ROOT.'/.local/onec-yakovlev-monthly-closing-2026-12.json';
        $decemberProfile=fopen($decemberPath,'xb');
        if (!$decemberProfile) throw new RuntimeException('An unused December closing profile is required.');
        $fixtureCalendar=getenv('APP_RENTAL_WORKING_CALENDAR_FILE');
        try {
            fwrite($decemberProfile,Support::json(['scope'=>'yakovlev-monthly-rent-draft','month'=>'2026-12','date'=>'2026-12-29',
                'samples'=>[Support::uuid()=>Support::uuid()]]));
            fclose($decemberProfile);
            putenv('APP_RENTAL_WORKING_CALENDAR_FILE');
            $availability=UpdClosing::availability('2026-12');
            $expect($availability['planned']==='2026-12-30' && $availability['problem']===null
                && $availability['date']===$today && UpdClosing::date($month)===$today,
                'The calendar and legacy profile date do not restrict December release.');
        } finally {
            putenv($fixtureCalendar===false ? 'APP_RENTAL_WORKING_CALENDAR_FILE' : 'APP_RENTAL_WORKING_CALENDAR_FILE='.$fixtureCalendar);
            unlink($decemberPath);
        }
    } finally {
        putenv('APP_STAND');
        unlink($profilePath);
    }
    $db->exec('ROLLBACK TO SAVEPOINT upd_shortfall');
    $archive('bank_in',$bankRef,'2026-11-21',[
        'Posted'=>true,'DeletionMark'=>false,'ВидОперации'=>'ОплатаПокупателя','Организация_Key'=>YakovlevImport::ORGANIZATION,
        'Контрагент_Key'=>$partyRef,'ВалютаДокумента_Key'=>$currency,
        'РасшифровкаПлатежа'=>[['LineNumber'=>1,'СчетНаОплату_Key'=>$invoiceRef,'СуммаПлатежа'=>'10000.00',
            'СуммаВозврата'=>'0.00','СуммаВзаиморасчетов'=>'10000.00']],
    ]);
    $expect(UpdAmountDecision::paymentToken($compare())===null
        && !UpdAmountDecision::current($db,$invoiceRow,$month,$compare(),payment:true),
        'A new payment invalidates the no-payment decision.');
    $db->exec('SAVEPOINT upd_contract_settlement');
    $activeCheck=$compare();
    $expect(!empty($activeCheck['bank_confirmed']),'The control invoice is fully paid.');
    foreach (['reconciling','ended','closed'] as $status) {
        $setContractStatus->execute([$status,$contract]);
        $expect($compare()===$activeCheck,
            'An issued invoice keeps its 1C and bank evidence throughout settlement and closure.');
    }
    $setContractStatus->execute(['reconciling',$contract]);
    $monthly=(new Modules\Rental\MonthlyRentReconciliation($db,Config::store()))->capture([$month]);
    $expect(!isset(UpdOnecCheck::index($monthly['months'][$month])[$invoice]),
        'The UPD scope must not change the regular monthly rent report.');
    $db->prepare("UPDATE invoices SET status='revoked' WHERE id=?")->execute([$invoice]);
    $expect(!isset(UpdOnecCheck::load($db,$month)[$invoice]),'Settlement cannot restore a revoked invoice.');
    $db->exec('ROLLBACK TO SAVEPOINT upd_contract_settlement');
    $db->exec('SAVEPOINT upd_bank_purpose');
    $archive('parties',$partyRef,'1000-01-01',['ЮридическоеФизическоеЛицо'=>'ЮридическоеЛицо']);
    $db->prepare("UPDATE external_documents SET status='Заменён' WHERE provider=? AND source_id=?")
        ->execute([YakovlevImport::PROVIDER,'bank_in:'.$bankRef]);
    $conflictingBank=Support::uuid();
    $wrongInvoice=random_int(800000,899999);
    $numericInvoice='АЯИП-'.($wrongInvoice-1);
    $db->prepare('UPDATE invoices SET number=? WHERE id=?')->execute([$numericInvoice,$invoice]);
    $db->prepare('UPDATE external_documents SET number=? WHERE provider=? AND source_id=?')
        ->execute([$numericInvoice,YakovlevImport::PROVIDER,'invoices:'.$invoiceRef]);
    $archive('bank_in',$conflictingBank,'2026-11-21',[
        'Posted'=>true,'DeletionMark'=>false,'ВидОперации'=>'ОплатаПокупателя','Организация_Key'=>YakovlevImport::ORGANIZATION,
        'Контрагент_Key'=>$partyRef,'ВалютаДокумента_Key'=>$currency,'НазначениеПлатежа'=>'Оплата по счёту АЯИП-'.$wrongInvoice,
        'РасшифровкаПлатежа'=>[['LineNumber'=>1,'СчетНаОплату_Key'=>$invoiceRef,'СуммаПлатежа'=>'10000.00',
            'СуммаВозврата'=>'0.00','СуммаВзаиморасчетов'=>'10000.00']],
    ]);
    $paymentConflict=static fn(): array=>UpdPaymentPurpose::read($db,$row()['invoice'],$compare())[0] ?? [];
    $before=$paymentConflict();
    $expect(empty($compare()['bank_confirmed']) && $before['amount']==='10000.00' && $before['mentioned']===[$wrongInvoice],
        'The original payment and conflicting invoice appear in reconciliation before any decision.');
    $purposeRow=static function(string $flag) use($month,$numericInvoice): string {
        $_GET=['month'=>$month,'flag'=>$flag];
        preg_match_all('/<tr data-upd-group="[^"]+"[^>]*>.*?<\/tr>/s',UpdCard::page(),$matches);
        foreach ($matches[0] as $entry) if (str_contains($entry,$numericInvoice)) return $entry;
        return '';
    };
    $discrepancy=$purposeRow('figures');
    $expect(!empty($compare()['payment_purpose_issue'])
        && str_starts_with($discrepancy,'<tr data-upd-group="figures"')
        && str_contains($discrepancy,UpdPaymentPurpose::ISSUE)
        && str_contains($discrepancy,'flag=figures&amp;view=payment-purpose">Разобрать</a>')
        && str_contains($purposeRow('review'),' hidden>'),
        'An unresolved bank reference appears only in the discrepancies tab even when the totals match.');
    $_GET=['month'=>$month,'flag'=>'review','view'=>'prepare'];
    $expect(!str_contains(UpdCard::page(),$numericInvoice),
        'Preparation from the reviewed tab excludes the bank reference discrepancy.');
    $_GET=['month'=>$month,'flag'=>'figures','id'=>$invoice,'view'=>'payment-purpose'];
    $details=UpdCard::page();
    $expect(str_contains($details,'В назначении платежа на 10 000,00 ₽ указан счёт № '.$wrongInvoice)
        && str_contains($details,'В 1С деньги зачли на счёт № '.$numericInvoice)
        && str_contains($details,'Если деньги за счёт № '.$numericInvoice)
        && str_contains($details,'Если деньги за счёт № '.$wrongInvoice)
        && str_contains($details,'>Отмена</button>') && str_contains($details,'form="upd-confirm-purpose">Подтвердить привязку</button>')
        && !str_contains($details,'name="explanation"') && !str_contains($details,'Данные УПД')
        && !str_contains($details,'Платёж в 1С') && !str_contains($details,$before['number']),
        'The focused dialog shows the problem, concrete options and footer actions without a comment field.');
    $confirm=['month'=>$month,'id'=>$invoice,'token'=>$before['token'],'choice'=>'confirm',
        'command_key'=>bin2hex(random_bytes(16))];
    $_SESSION=$manager;
    try {
        Service::command(UpdPaymentPurpose::SAVE,$confirm);
        throw new LogicException('Manager confirmed a conflicting incoming payment.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===403,'Only the authorised finance role can confirm a payment.');
    }
    $_SESSION=$accountant;
    Service::command(UpdPaymentPurpose::SAVE,$confirm);
    Service::command(UpdPaymentPurpose::SAVE,$confirm);
    $confirmed=$paymentConflict();
    $expect(!empty($compare()['bank_confirmed']) && !empty($confirmed['confirmed']) && $confirmed['revision']===$confirm['command_key'],
        'Confirmation uses the existing bank evidence and replay cannot duplicate or change it.');
    $expect(empty($compare()['payment_purpose_issue'])
        && preg_match('/^<tr data-upd-group="(?:ready|review)"[^>]*>/', $purposeRow('review'))===1
        && str_contains($purposeRow('figures'),' hidden>'),
        'The confirmed invoice returns to the reviewed tab.');
    $undo=array_replace($confirm,['choice'=>'reopen','revision'=>$confirmed['revision'],'command_key'=>bin2hex(random_bytes(16))]);
    Service::command(UpdPaymentPurpose::SAVE,$undo);
    $expect(empty($compare()['bank_confirmed']) && empty($paymentConflict()['confirmed']),
        'Undo returns the linked payment to reconciliation without changing the archive.');
    $expect(str_contains($purposeRow('figures'),UpdPaymentPurpose::ISSUE)
        && str_contains($purposeRow('review'),' hidden>'),
        'Undo also returns the invoice to the discrepancies tab.');
    try {
        Service::command(UpdPaymentPurpose::SAVE,array_replace($confirm,['command_key'=>bin2hex(random_bytes(16))]));
        throw new LogicException('A stale confirmation form was accepted after reopening.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'A stale form cannot overwrite a newer decision.');
    }
    $db->exec('ROLLBACK TO SAVEPOINT upd_bank_purpose');
    $db->exec('SAVEPOINT upd_physical_person');
    $db->prepare("UPDATE invoices SET payer_snapshot='{}' WHERE id=?")->execute([$invoice]);
    $archive('parties',$partyRef,'1000-01-01',[
        'ЮридическоеФизическоеЛицо'=>'ФизическоеЛицо','ИндивидуальныйПредприниматель'=>false,
    ]);
    $check=$compare();
    $typed=UpdRegister::row($db,$row()['invoice'],$month,archivePartyType:$check['party_type']);
    $expect($check['party_type']==='person' && $check['matched'] && !empty($typed['person_no_upd']) && !isset($typed['token']),
        'A matched invoice for a verified physical person is excluded even without an ERP payer type.');
    $_GET=['month'=>$month,'flag'=>'review'];
    $page=UpdCard::page();
    $expect(str_contains($page,'Суммы совпали</span><div class="registry-ui-reason"><span class="registry-ui-status registry-ui-error">'.UpdRegister::PERSON_NOTICE),
        'The payer restriction follows the amount status on a separate line.');
    $_GET=[];
    try {
        $save($partial['token'],bin2hex(random_bytes(16)));
        throw new LogicException('An older preview prepared UPD for a physical person.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'Project saving must also reject excluded payers.');
    }
    $db->exec('ROLLBACK TO SAVEPOINT upd_physical_person');
    $db->exec('SAVEPOINT upd_entrepreneur');
    $archive('parties',$partyRef,'1000-01-01',[
        'ЮридическоеФизическоеЛицо'=>'ФизическоеЛицо','ИндивидуальныйПредприниматель'=>true,
    ]);
    $check=$compare();
    $typed=UpdRegister::row($db,$row()['invoice'],$month,archivePartyType:$check['party_type']);
    $expect($check['party_type']==='entrepreneur' && empty($typed['person_no_upd']), 'An entrepreneur is not an excluded physical person.');
    $db->exec('ROLLBACK TO SAVEPOINT upd_entrepreneur');
    $db->prepare('UPDATE contract_terms SET amount=11000 WHERE contract_id=?')->execute([$contract]);
    $comparison=$compare();
    $token=UpdAmountDecision::token($comparison);
    $expect($comparison['calculated']==='11000.00' && $comparison['billed']==='10000.00' && $token!==null,
        'Linked 1C invoice differs from the ERP charge.');
    $attribution=UpdInvoiceDifference::breakdown($db,$contract,$month,$comparison);
    $expect(($attribution[$invoice]['expected'] ?? null)==='11000.00'
        && ($attribution[$invoice]['periods'][0]['difference'] ?? null)==='1000.00',
        'The amount difference is attributed to the same period in the recorded invoice and the ERP calculation.');
    $supplement=$comparison['bills'][0];
    $supplement['invoice_id']=null;
    $supplement['number']='SUPPLEMENT-'.$suffix;
    $supplement['amount']='1500.00';
    $withSupplement=array_replace($comparison,['count'=>2,'all_linked'=>false,'billed'=>'11500.00',
        'received'=>'11500.00','bills'=>[...$comparison['bills'],$supplement]]);
    $expect(UpdAmountDecision::token($withSupplement)===null
        && UpdAmountDecision::paymentToken(array_replace($withSupplement,['received'=>'0.00']))===null
        && UpdAmountDecision::basisToken($row()['invoice'],$row(),array_replace($withSupplement,
            ['received'=>null,'matched'=>false,'mismatch'=>false]))===null
        && Modules\Rental\UpdReleaseBasis::comparison($withSupplement,[])!==null,
        'A paid but unlinked supplementary invoice must not be added to the main invoice by accepting a total.');
    $primary=['contract'=>'A','party_ref'=>'party','contract_ref'=>'contract','invoice_id'=>42,
        'number'=>'BASE','amount'=>'10000.00','paid_from_1c'=>'10000.00','bank_confirmed'=>true];
    $extra=array_replace($primary,['invoice_id'=>null,'number'=>'EXTRA','amount'=>'1500.00',
        'paid_from_1c'=>'1500.00','assigned_supplement'=>true]);
    $pair=static fn(array $second): array=>UpdOnecCheck::index([[
        'planned'=>['A'=>'10000.00'],'billed'=>[$primary,$second],
    ]])[42];
    $linked=$pair($extra);
    $expect($linked['supplement']==='1500.00' && $linked['billed']==='11500.00' && $linked['received']==='11500.00'
        && $linked['calculated']==='10000.00' && !$linked['all_linked']
        && Modules\Rental\UpdReleaseBasis::comparison($linked,[])!==null,
        'The verified contract supplement contributes to the paid total without authorizing a partial UPD.');
    foreach ([['assigned_supplement'=>false],['contract_ref'=>'other'],['party_ref'=>'other'],
        ['bank_confirmed'=>false],['paid_from_1c'=>'1499.99']] as $change) {
        $expect(!isset($pair(array_replace($extra,$change))['supplement']),
            'An unassigned, foreign or unpaid supplement must stay on review.');
    }
    $amendment=['invoice_id'=>42,'base_amount'=>'10000.00','base_ref'=>'main','base_hash'=>'h1',
        'reference'=>'extra','archive_hash'=>'h2','amount'=>'1500.00','month'=>$month];
    $mainBill=$primary+['reference'=>'main','archive_hash'=>'h1','approved_supplement'=>$amendment];
    $extraBill=$extra+['reference'=>'extra','archive_hash'=>'h2','approved_supplement'=>$amendment];
    $checkPair=static fn(array $bills): array=>UpdOnecCheck::index([[
        'planned'=>['A'=>Modules\Rental\RentSupplement::charge('10000.00',$amendment)],'billed'=>$bills,
    ]])[42];
    $joint=$checkPair([$extraBill,$mainBill]);
    $expect($joint['matched'] && $joint['all_linked'] && $joint['calculated']==='11500.00'
        && $joint['rent_supplement']===$amendment && UpdAmountDecision::unlinkedBills($joint)===[],
        'Confirmed charge, matched original and paid supplement produce one monthly amount in either order.');
    foreach ([[$mainBill],[$mainBill,$extraBill,$extraBill],[$mainBill,array_replace($extraBill,['archive_hash'=>'changed'])],
        [$mainBill,array_replace($extraBill,['bank_confirmed'=>false])],
        [$mainBill,array_replace($extraBill,['party_ref'=>'foreign'])]] as $altered) {
        $blocked=$checkPair($altered);
        $expect(!$blocked['all_linked'] && Modules\Rental\UpdReleaseBasis::comparison($blocked,[])!==null,
            'No fallback to the base invoice if either approved source or its bank evidence changes.');
    }
    $expect(Modules\Rental\RentSupplement::find([['contract_id'=>1,'rent_supplement'=>$amendment]],1,'2027-01')===null,
        'A one-month supplement is never carried into the next month.');
    $credit=['month'=>'2026-12','effective'=>'2026-12-17','agreement_date'=>'2026-12-17','rate_from'=>'2026-12-18',
        'original'=>'78590.00','monthly'=>'20000.00','remaining'=>'58590.00','credit'=>'9032.26','net'=>'8602.15',
        'vat'=>'430.11','object_id'=>7];
    $expect(Modules\Rental\RentReturnAdjustment::periods($credit)===[
        ['2026-12-01','2026-12-17','43097.74'],['2026-12-18','2026-12-31','26460.00']],
        'The agreement credits 14 days including VAT and preserves rent on the 17th.');
    $documentBasis=['amount'=>'78590.00','tax'=>'3742.38','includesTax'=>false,'lines'=>[
        ['description'=>'Аренда места 1.46','quantity'=>'1.00000000','price'=>'19800.00','net'=>'19800.00','tax'=>'990.00','gross'=>'20790.00'],
        ['description'=>'Аренда мест 3.85 и 3.86','quantity'=>'2.00000000','price'=>'18000.00','net'=>'36000.00','tax'=>'1800.00','gross'=>'37800.00'],
        ['description'=>'Арендная плата за парковочное место 2.2, за декабрь 2026 г.','quantity'=>'1.00000000',
            'price'=>'19047.62','net'=>'19047.62','tax'=>'952.38','gross'=>'20000.00'],
    ]];
    $preview=Modules\Rental\UpdDocumentPreview::reduceLine($documentBasis,$credit+['space'=>'2.2','number'=>'9']);
    $expect([$preview['amount'],$preview['tax'],$preview['lines'][2]['net'],$preview['lines'][2]['tax'],$preview['lines'][2]['gross']]
        ===['69557.74','3312.27','10445.47','522.27','10967.74']
        && array_slice($preview['lines'],0,2)===array_slice($documentBasis['lines'],0,2)
        && str_contains($preview['lines'][2]['description'],'17.12.2026'),
        'The preview deducts the exact net credit and VAT only from the returned place.');
    $unchanged=[['object_id'=>7,'amount'=>'20000.00','superseded_on'=>'2026-12-16','end_date'=>'2027-06-30'],
        ['object_id'=>8,'amount'=>'20000.00','superseded_on'=>'2026-12-16','end_date'=>'2027-06-30']];
    $billing=Modules\Rental\RentReturnAdjustment::forBilling($unchanged,$credit);
    $expect($billing[0]['superseded_on']==='2026-12-17' && $billing[1]===$unchanged[1]
        && $unchanged[0]['superseded_on']==='2026-12-16','Only the identified place changes for billing, preserving physical terms.');
    foreach ([['rate_from'=>'2026-12-17'],['rate_from'=>'2027-01-01'],['vat'=>'430.10']] as $changedCredit) {
        try {
            Modules\Rental\RentReturnAdjustment::periods(array_replace($credit,$changedCredit));
            throw new LogicException('Invalid credit was accepted.');
        } catch (RuntimeException $error) {
            $expect($error->getCode()===409,'Changed dates or VAT require another check.');
        }
    }
    $overlap=$comparison;
    $overlap['bills'][]=$comparison['bills'][0];
    $expect(UpdInvoiceDifference::breakdown($db,$contract,$month,$overlap)===[],
        'An overlapping invoice range cannot be presented as a verified attribution.');
    try {
        $_SESSION=$manager;
        $decide('onec',$token,bin2hex(random_bytes(16)));
        throw new LogicException('Manager saved a decision reserved for financial operators.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===403,'Managers must not choose an amount.');
    } finally {
        $_SESSION=$accountant;
    }
    $decisionKey=bin2hex(random_bytes(16));
    $_SESSION=$admin;
    $decide('onec',$token,$decisionKey);
    $decide('onec',$token,$decisionKey);
    $_SESSION=$accountant;
    $decide('onec',$token,bin2hex(random_bytes(16)));
    $audit=$db->prepare('SELECT COUNT(*) FROM audit_log WHERE action=? AND entity_type=\'contract\' AND entity_id=?');
    $audit->execute([UpdAmountDecision::SAVE,$contract]);
    $expect((int)$audit->fetchColumn()===6,'Repeated decisions must not duplicate the audit entry.');
    $current=static fn(array $check): array=>UpdAmountDecision::current($db,['contract_id'=>$contract],$month,$check);
    $amountDecision=$current($compare());
    $expect($amountDecision['amount']==='10000.00' && $amountDecision['actor_id']===(int)$admin['user_id']
        && $amountDecision['actor_role']==='admin' && $compare()===$comparison,
        'The administrator can choose the 1C amount without editing the ledger or receipts.');
    $_GET=['month'=>$month,'flag'=>'figures'];
    $listed=array_filter(explode('</tr>',UpdCard::page()),static fn(string $row): bool=>
        str_contains($row,'/rental/upd?month='.$month.'&amp;id='.$invoice.'&amp;flag=figures'));
    $expect(count($listed)===1 && preg_match('/<tr data-upd-group="resolved"[^>]* hidden>/',reset($listed))===1,
        'The closed amount discrepancy must leave the open discrepancies list.');
    $_GET=['month'=>$month];
    $resolved=UpdCard::page();
    $expect(str_contains($resolved,'Сумма принята')
        && str_contains($resolved,'&amp;id='.$invoice.'&amp;view=amount')
        && !str_contains($resolved,'name="flag" value="resolved"')
        && !str_contains($resolved,'name="flag" value="ready"')
        && !str_contains($resolved,'name="flag" value="prepared"'),
        'The main list keeps access to resolved decisions without the former tabs.');
    $_GET=['month'=>$month,'flag'=>'review'];
    $review=UpdCard::page();
    $reviewRows=array_filter(explode('</tr>',$review),static fn(string $html): bool=>
        str_contains($html,'&amp;id='.$invoice.'&amp;flag=review'));
    $expect(count($reviewRows)===1 && preg_match('/<tr data-upd-group="resolved"[^>]* hidden>/',reset($reviewRows))===0
        && str_contains($review,'data-upd-totals="review">'),'Resolved invoices and their totals are visible in the review tab.');
    $db->exec('SAVEPOINT upd_reopen');
    $reopen=static fn(string $key): array=>Service::command(UpdAmountDecision::REOPEN,[
        'month'=>$month,'id'=>$invoice,'context'=>'amount','token'=>UpdAmountDecision::reopenToken($amountDecision),
        'command_key'=>$key,
    ]);
    try {
        $_SESSION=$manager;
        $reopen(bin2hex(random_bytes(16)));
        throw new LogicException('Manager reopened a financial decision.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===403,'Managers cannot reopen financial decisions.');
    } finally {
        $_SESSION=$accountant;
    }
    $reopenKey=bin2hex(random_bytes(16));
    $postDecision=static function(string $flag,array $input) use ($month,$invoice): string {
        $server=$_SERVER;
        $post=$_POST;
        try {
            $_SERVER['REQUEST_METHOD']='POST';
            $_SERVER['HTTP_X_REQUESTED_WITH']='ERP-Fetch';
            $_SERVER['HTTP_X_RENTAL_COMPLETION_FRAGMENT']='1';
            $_POST=['month'=>$month,'id'=>$invoice]+$input+['flag'=>$flag,'_csrf'=>\App\Http::csrf()];
            return UpdCard::page();
        } finally {
            $_SERVER=$server;
            $_POST=$post;
        }
    };
    $fragment=$postDecision('review',['action'=>UpdAmountDecision::REOPEN,'context'=>'amount',
        'token'=>UpdAmountDecision::reopenToken($amountDecision),'command_key'=>$reopenKey]);
    $expect(str_starts_with($fragment,'<main id="workspace">') && str_contains($fragment,'data-upd-totals="review">')
        && str_contains($fragment,'&amp;id='.$invoice.'&amp;flag=review&amp;view=amount')
        && !str_contains($fragment,'Решение отменено. Строка возвращена в расхождения.'),
        'Reopen returns the refreshed current review tab in the same response.');
    $reopen($reopenKey);
    $expect($current($compare())===[] && $compare()===$comparison,'Reopening removes the decision from current reconciliation only.');
    $audit->execute([UpdAmountDecision::REOPEN,$contract]);
    $expect((int)$audit->fetchColumn()===1,'Reopening has one audit record after a retry.');
    $fragment=$postDecision('figures',['action'=>UpdAmountDecision::SAVE,'source'=>'onec',
        'token'=>$token,'command_key'=>bin2hex(random_bytes(16))]);
    $expect(str_starts_with($fragment,'<main id="workspace">') && str_contains($fragment,'data-upd-totals="figures">')
        && str_contains($fragment,'Сумма принята') && !str_contains($fragment,'Решение сохранено.'),
        'Accepting the amount updates the current discrepancies tab in the same response.');
    try {
        $reopen(bin2hex(random_bytes(16)));
        throw new LogicException('The previous form reopened a newly saved decision.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409 && $current($compare())!==[],'A stale reopen must preserve a newer decision.');
    }
    $failure=$postDecision('review',['action'=>UpdAmountDecision::REOPEN,'context'=>'amount',
        'token'=>UpdAmountDecision::reopenToken($amountDecision),'command_key'=>bin2hex(random_bytes(16))]);
    $expect(http_response_code()===409 && str_contains($failure,'alert-error')
        && str_contains($failure,'Решение изменилось. Откройте его заново.'),'A failed decision still explains why it did not complete.');
    http_response_code(200);
    $db->exec('ROLLBACK TO SAVEPOINT upd_reopen');
    $_GET=[];
    try {
        $decide('erp',$token,bin2hex(random_bytes(16)));
        throw new LogicException('The same snapshot was overwritten with a conflicting choice.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'A concurrent conflicting choice must be rejected.');
    }
    $db->prepare('UPDATE contract_terms SET amount=11500 WHERE contract_id=?')->execute([$contract]);
    $expect($current($compare())===[],'A changed charge reopens the reconciliation.');
    try {
        $decide('erp',$token,bin2hex(random_bytes(16)));
        throw new LogicException('The old decision form was accepted after the ERP charge changed.');
    } catch (RuntimeException $error) {
        $expect($error->getCode()===409,'A stale decision must be rejected.');
    }
    $decide('erp',UpdAmountDecision::token($compare()),bin2hex(random_bytes(16)));
    $expect($current($compare())['amount']==='11500.00' && $compare()['received']==='10000.00' && !isset($row()['token']),
        'An accepted ERP amount must not bypass receipt and document preparation rules.');
    $unpaid=UpdOnecCheck::compare('10000.00','10000.00','0.00');
    $expect(UpdAmountDecision::token($unpaid)===null && UpdAmountDecision::paymentIssue($unpaid)==='Нет оплаты',
        'A missing payment cannot be closed by choosing a charge amount.');
    $db->prepare('UPDATE contract_terms SET amount=10000 WHERE contract_id=?')->execute([$contract]);
    $key=bin2hex(random_bytes(16));
    $save($partial['token'],$key);
    $save($partial['token'],$key);
    $save($partial['token'],bin2hex(random_bytes(16)));
    $fact=UpdEvidence::fact($db,UpdRegister::DRAFT,$invoice.':'.$month);
    $expect($fact['amount']==='10000.00' && $fact['allocated_paid']==='4000.00'
        && $fact['onec_comparison']['received']==='10000.00'
        && (int)$fact['actor_id']===(int)Auth::user()['id'],'Saved project must retain both amounts exactly.');
    $expect($row()['status']==='Проект сохранён','Saved project must be visible without a second preparation option.');
    $_GET=['month'=>$month,'id'=>$invoice,'flag'=>'prepared'];
    $basis=UpdCard::page();
    $expect(str_contains($basis,'Строки УПД') && str_contains($basis,'Без НДС')
        && str_contains($basis,'<th class="registry-ui-number">Сумма</th>'),
        'The system basis dialog preserves the saved draft lines and their monetary columns.');
    $_GET=[];
    $db->prepare('UPDATE payments SET amount=5000,version=version+1 WHERE id=?')->execute([$payment]);
    $db->prepare('UPDATE payment_allocations SET amount=5000 WHERE payment_id=? AND invoice_id=?')->execute([$payment,$invoice]);
    $db->prepare('UPDATE invoices SET paid=5000,version=version+1 WHERE id=?')->execute([$invoice]);
    $expect($row()['allocated_paid']==='5000.00'
        && UpdEvidence::fact($db,UpdRegister::DRAFT,$invoice.':'.$month)['allocated_paid']==='4000.00',
        'Current allocation must remain visible beside the historical project snapshot.');
    $_GET=['month'=>$month];
    $issuedTotals=static function(): array {
        preg_match('~data-upd-totals="all">.*?Выставлено УПД <b>(\d+)</b>.*?Сумма УПД <b>([^<]+)</b>~s',UpdCard::page(),$values);
        $amount=preg_replace('/[^\d,.-]/u','',html_entity_decode($values[2],ENT_QUOTES,'UTF-8'));
        return [(int)$values[1],$amount==='' ? null : str_replace(',','.',$amount)];
    };
    [$issuedBefore,$sumBefore]=$issuedTotals();
    $db->prepare("UPDATE invoices SET source_json=JSON_SET(source_json,'$.Ref_Key',?) WHERE id=?")->execute([$invoiceRef,$invoice]);
    $sourceRow=$db->prepare('INSERT INTO aux_source_records(collection,source_key,kind,title,number,record_date,amount)
        VALUES(?,?,?,?,?,?,?)');
    $sourceRow->execute([\Modules\Integrations\OnecMapping::COLLECTIONS['customer_invoice'],$invoiceRef,'invoice',
        'Учебный счёт','LOCAL-UPD-'.$suffix,'2026-11-20','10000.00']);
    $sourceInvoice=(int)$db->lastInsertId();
    $sourceRow->execute(['Document_РеализацияТоваровУслуг',Support::uuid(),'realization',
        'Учебный УПД','LOCAL-ISSUED-'.$suffix,'2026-11-30','10000.00']);
    $sourceUpd=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO aux_import_batches(sha256,kind,filename,archive_path) VALUES(?,'fixture','fixture','fixture')")
        ->execute([hash('sha256','upd-total-batch:'.$suffix)]);
    $batch=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO aux_source_snapshots(batch_id,record_id,sha256,raw_evidence) VALUES(?,?,?,?)')
        ->execute([$batch,$sourceUpd,hash('sha256','upd-total:'.$suffix),Support::json(['documentKind'=>'upd'])]);
    $db->prepare("INSERT INTO aux_source_lines(record_id,section,position,description,amount,invoice_id,raw_evidence)
        VALUES(?,'Услуги',1,'Учебная аренда',10000,?,?)")->execute([$sourceUpd,$sourceInvoice,Support::json(['rentalPeriod'=>$month])]);
    [$issuedAfter,$sumAfter]=$issuedTotals();
    $expect($issuedAfter===$issuedBefore+1 && $sumAfter===($sumBefore===null ? null : bcadd($sumBefore,'10000',2)),
        'A linked 1C original counts once and increases the issued total, unlike the earlier local draft.');
    echo "PASS amount decisions, role, stale preview and repeat, 1C receipts and idempotent UPD project.\n";
} finally {
    $db->rollBack();
    foreach ($fixtureBlobs as $path) {
        if (preg_match('/^records\/[a-f0-9]{64}$/D',$path)) unlink(APP_ROOT.'/private/integrations/blobs/'.$path);
    }
}
