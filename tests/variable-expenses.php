<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth, DB, PagePolicy};
use Modules\Integrations\{Config, OnecMapping, Support, YakovlevOnecHttpError, YakovlevSandbox};
use Modules\Rental\{Importer, MosvodokanalReceiptAmounts, PaymentDayCalendar, Service, SourceCalendar, VariableExpenseInvoice, VariableExpenseInvoiceLines, VariableExpenseIssue, VariableExpensePrint, VariableExpenseScope, VariableExpenses, VariableExpensesPage};

$db = DB::pdo();
if (PHP_SAPI!=='cli' || $db->query('SELECT DATABASE()')->fetchColumn()!=='ip_ya_php_scratch_variable_expenses_test'
    || getenv('APP_STAND') || getenv('IPPHP_ALLOW_EXTERNAL')) {
    throw new RuntimeException('Run on an isolated variable-expenses fixture database.');
}

function verify(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$invoiceId='00000000-0000-4000-8000-000000999991';
$postingCalls=0;
$postingClient=new YakovlevSandbox(['password'=>'fixture-password'],'',1,
    exchange:static function(string $method,string $url,array $headers,?array $body) use (&$postingCalls,$invoiceId): array {
        verify($method==='POST' && str_contains($url,"(guid'$invoiceId')/Post?")
            && str_contains($url,'PostingModeOperational=false') && $body===null,'Use 1C reference posting for this invoice only');
        return ++$postingCalls===1 ? [503,['odata.error'=>['message'=>'1С недоступна fixture-password']]] : [204,null];
    },closing:['invoice'=>$invoiceId]);
try {
    $postingClient->setReferenceInvoicePosted($invoiceId,true);
    throw new RuntimeException('Expected an HTTP error from posting');
} catch (YakovlevOnecHttpError $error) {
    verify($error->details['http']===503 && $error->details['messages']===['1С недоступна [скрыто]'],
        'The posting error retains the provider reason and hides the password');
}
$postingClient->setReferenceInvoicePosted($invoiceId,true);
$previewClient=new YakovlevSandbox([],'',1,exchange:static function(): never {
    throw new LogicException('A write from the preview reached the transport');
},closing:['invoice'=>$invoiceId],readOnly:true);
try {
    $previewClient->setReferenceInvoicePosted($invoiceId,true);
    throw new LogicException('The preview allowed a write');
} catch (RuntimeException $error) {
    verify($error->getMessage()==='ONEC_PREVIEW_READ_ONLY','The 1C preview rejects writes before the transport');
}

$waterLayout = "                                  начисл.   расчеты     Всего     в том числе\n"
    ."Итого                            328.30       %s     %s\n";
$noWaterAdjustment = MosvodokanalReceiptAmounts::fromLayout(
    sprintf($waterLayout,'     ','328.30')."Итого к оплате 0.00 руб.\n",'328.30'
);
$waterIncrease = MosvodokanalReceiptAmounts::fromLayout(sprintf($waterLayout,' 2.45','330.75'),'330.75');
$waterDecrease = MosvodokanalReceiptAmounts::fromLayout(sprintf($waterLayout,'-2.45','325.85'),'328.30');
verify($noWaterAdjustment===['amount'=>'328.30','adjustment'=>'0.00','payable'=>'0.00']
    && $waterIncrease===['amount'=>'328.30','adjustment'=>'2.45','payable'=>null]
    && $waterDecrease===['amount'=>'328.30','adjustment'=>'-2.45','payable'=>null]
    && MosvodokanalReceiptAmounts::fromLayout(sprintf($waterLayout,' 2.45','325.85'),'328.30')===null,
    'Read the water receipt adjustment separately, including a verified blank and an inconsistent total');
verify(MosvodokanalReceiptAmounts::fromLayout("Итого к оплате: 1 230,50 руб.\n",'328.30')===['payable'=>'1230.50']
    && MosvodokanalReceiptAmounts::fromLayout("Итого к оплате 0.00 руб.\nИтого к оплате 5.00 руб.\n",'328.30')===null,
    'Read the printed amount due independently of the charges and reject duplicate totals');

$ready=[];
foreach ([11,11,12,13,14,15,16,17,18,19] as $i=>$party) {
    $ready[$i+1]=['ready'=>true,'basis'=>'november','compensation_total'=>'100.00','contract'=>['party_id'=>$party],
        'saved'=>['basis'=>'november','amount'=>'100.00']];
}
$ready[8]['saved']['invoice_number']='Уже оформлен';
$ready[9]['ready']=false;
$ready[10]['saved']['amount']='0.00';
$jobs=[4=>['state'=>'complete'],5=>['state'=>'rolled_back']];
verify(array_keys(VariableExpenseIssue::selection($ready,$jobs,'one',11))===[1,2],'Single recipient includes each ready contract');
verify(array_keys(VariableExpenseIssue::selection($ready,$jobs,'five'))===[1,2,3,5,6,7],
    'Five eligible distinct recipients, excluding issued, unavailable and omitted results');
verify(VariableExpenseIssue::selection(array_slice($ready,0,4,true),[],'five')===[],
    'A five-recipient trial requires five distinct recipients');
verify(array_keys(VariableExpenseIssue::selection($ready,$jobs,'one',11,2))===[2]
    && VariableExpenseIssue::selection($ready,$jobs,'one',12,2)===[]
    && VariableExpenseIssue::selection($ready,$jobs,'mass',trialContract:2)===[]
    && VariableExpenseIssue::selection($ready,$jobs,'five',trialContract:2)===[],
    'A contract trial rejects other contracts even for the same buyer, and all group actions');
$repriced=$ready;
$repriced[2]['invoice_total']='101.05';
verify(!VariableExpenses::currentConfirmation($repriced[2])
    && VariableExpenses::confirmedAmount($repriced[2])==='101.05'
    && array_keys(VariableExpenseIssue::selection($repriced,$jobs,'one',11,2))===[2],
    'Release uses the current automatic amount when a previous manual approval differs');

function rejected(callable $run,int $code): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        if ($error->getCode()===$code) return;
        throw $error;
    }
    throw new RuntimeException('Expected refusal '.$code);
}

$month = VariableExpenses::MONTH;
$db->beginTransaction();
try {
    $actor = $db->prepare('INSERT INTO users(username,name,password_hash,role) VALUES(?,?,?,?)');
    $actor->execute(['variable-test-accountant','Бухгалтер для проверки','unused','accountant']);
    $accountant = (int)$db->lastInsertId();
    $actor->execute(['variable-test-manager','Менеджер для проверки','unused','manager']);
    $manager = (int)$db->lastInsertId();
    $db->exec("INSERT INTO parties(id,name,source_json) VALUES(999991,'Проверочный арендатор','{}')");
    $db->exec("INSERT INTO contracts(id,number,party_id,start_date,end_date,status,source_json)
        VALUES(999991,'TEST-VE',999991,'2026-11-16','2027-01-31','active','{}')");
    $itemA=Support::uuid();
    $itemB=Support::uuid();
    $item=static fn(string $id,string $name): array=>['Ref_Key'=>$id,'Description'=>$name,
        'DataVersion'=>'fixture','IsFolder'=>false,'DeletionMark'=>false,'Услуга'=>true];
    $items=[$itemA=>$item($itemA,'Холодное водоснабжение'),$itemB=>$item($itemB,'Отопление')];
    $entries=[
        ['room'=>'3Н/5','item'=>$itemA,'item_name'=>'Холодное водоснабжение','quantity'=>'2.5','tariff'=>'20.00','unit'=>'м³'],
        ['room'=>'3Н/5','item'=>$itemB,'item_name'=>'Отопление','quantity'=>'1','tariff'=>'100.00','unit'=>'Гкал'],
    ];
    $contractBasis=new ReflectionMethod(VariableExpenseInvoice::class,'contractBasis');
    $officeBasis=$contractBasis->invoke(null,'TEST-VE','2026-11-16','Договор аренды нежилых помещений №TEST-VE от 16.11.2026');
    $invoiceLines=new ReflectionMethod(VariableExpenseInvoice::class,'invoiceLines');
    [$lines,$units]=$invoiceLines->invoke(null,$entries,$items,['3Н/5'=>range(16,30)],$officeBasis);
    verify(str_contains($lines[0]['description'],'16.11.2026 по 30.11.2026') && $units===['м³','Гкал']
        && str_contains($lines[0]['description'],'договору аренды нежилых помещений № TEST-VE от 16.11.2026'),
        'Captures the full contract and real billable dates and keeps separate inventory items');
    $withNote=$entries;
    $withNote[0]['note']='Корректировка начисления';
    [$personLines]=$invoiceLines->invoke(null,$withNote,$items,['3Н/5'=>range(16,30)],$officeBasis,null,true);
    verify(array_unique(array_column($personLines,'description'))===['Возмещение расходов по жилищно-коммунальным и иным услугам за ноябрь 2026 г.'],
        'Individual invoice lines carry one short description for 1C and its downstream documents');
    [$organizationLines]=$invoiceLines->invoke(null,$withNote,$items,['3Н/5'=>range(16,30)],$officeBasis);
    verify($organizationLines===$lines,'Receipt corrections stay out of the invoice line description');
    $wrongItem=$entries;
    $wrongItem[0]['item_name']='Водоотведение';
    rejected(static fn()=>$invoiceLines->invoke(null,$wrongItem,$items,['3Н/5'=>range(16,30)],$officeBasis),409);
    $db->exec('UPDATE organization_bank_accounts SET is_primary=0 WHERE organization_id=1');
    $db->prepare("INSERT INTO organization_bank_accounts(id,organization_id,bank,account,bik,correspondent_account,is_primary,source_json)
        VALUES('ticket-bank-primary',1,'Банк для проверки',?,?,?,1,'{}')")
        ->execute([str_repeat('1',20),'044525593',str_repeat('2',20)]);
    $mainKey=Support::uuid();
    $previousKey=Support::uuid();
    $sellerProfiles=[
        'bank_account'=>$mainKey,'account_number'=>str_repeat('1',20),'bik'=>'044525593',
    ];
    $historicalBank=[
        'bank_account'=>$previousKey,'account_number'=>str_repeat('3',20),'bik'=>'044525225','payee_address'=>'Адрес',
    ];
    $bankAdapter=new VariableExpenseInvoice($db,['billing'=>[1=>$sellerProfiles,2=>$historicalBank]],0);
    $paymentProfile=new ReflectionMethod(VariableExpenseInvoice::class,'primaryPaymentProfile');
    $preparedBank=$paymentProfile->invoke($bankAdapter,$historicalBank);
    verify($preparedBank['bank_account']===$mainKey && $preparedBank['bik']==='044525593'
        && $preparedBank['payee_address']==='Адрес','New invoices use the verified primary bank while preserving the address');
    $wrongPrimary=new VariableExpenseInvoice($db,['billing'=>[1=>$historicalBank]],0);
    rejected(static fn()=>$paymentProfile->invoke($wrongPrimary,$historicalBank),409);
    $rentContract=Support::uuid();
    $rentBuyer=Support::uuid();
    $rentAccount=Support::uuid();
    $posted=['ДоговорКонтрагента_Key'=>$rentContract,'Организация_Key'=>OnecMapping::ORGANIZATION,
        'Posted'=>true,'DeletionMark'=>false,'СуммаДокумента'=>'157.50'];
    $sampleInvoice=$posted+['Number'=>'АЯИП-009876','Контрагент_Key'=>$rentBuyer,'СуммаВключаетНДС'=>false,'Товары'=>[
        ['LineNumber'=>'1','Номенклатура'=>$itemA,'СтавкаНДС'=>'НДС5',
            'Содержание'=>'Переменная часть арендной платы (содержание помещения) согласно Договора аренды за октябрь'],
        ['LineNumber'=>'2','Номенклатура'=>$itemA,'СтавкаНДС'=>'НДС5',
            'Содержание'=>'Переменная часть арендной платы (придомовая территория) согласно Договора аренды за октябрь'],
    ]];
    $samplePayment=$posted+['Контрагент'=>$rentBuyer,'СчетОрганизации_Key'=>$rentAccount,
        'НазначениеПлатежа'=>'Оплата по счёту № 9876 за переменную часть по договору №155'];
    $paidSample=new ReflectionMethod(VariableExpenseInvoice::class,'paidSample');
    $sampleRows=$paidSample->invoke(null,$sampleInvoice,$samplePayment,$rentContract,$rentBuyer,$rentAccount);
    rejected(static fn()=>$paidSample->invoke(null,$sampleInvoice,$samplePayment,$rentContract,$rentBuyer,Support::uuid()),409);
    $wrongPayment=array_replace($samplePayment,['НазначениеПлатежа'=>'Оплата по счёту № 9877 за переменную часть']);
    rejected(static fn()=>$paidSample->invoke(null,$sampleInvoice,$wrongPayment,$rentContract,$rentBuyer,$rentAccount),409);
    $pilotEntries=[
        ['room'=>'3Н/5','item'=>$itemA,'sample_line'=>1,'quantity'=>'2.5','tariff'=>'20.00','unit'=>'м²'],
        ['room'=>'3Н/5','item'=>$itemA,'sample_line'=>2,'quantity'=>'1','tariff'=>'100.00','unit'=>'м²'],
    ];
    [$pilotLines]=$invoiceLines->invoke(null,$pilotEntries,$items,['3Н/5'=>range(1,30)],$officeBasis,$sampleRows);
    verify(str_contains($pilotLines[0]['description'],'содержание помещения')
        && str_contains($pilotLines[1]['description'],'придомовая территория')
        && $pilotLines[0]['item']===$pilotLines[1]['item'],'Keep distinct service descriptions for a reused catalog item');
    $wrongPilot=$pilotEntries;
    $wrongPilot[0]['item']=$itemB;
    rejected(static fn()=>$invoiceLines->invoke(null,$wrongPilot,$items,['3Н/5'=>range(1,30)],$officeBasis,$sampleRows),409);
    $reference=static fn(string $kind,string $key): array=>['type'=>OnecMapping::REFS[$kind],'key'=>$key,'version'=>'fixture'];
    $org=$reference('organization',OnecMapping::ORGANIZATION);
    $buyer=$reference('counterparty',Support::uuid());
    $currency=$reference('currency',Support::uuid());
    $plan=[
        'key'=>Support::uuid(),'contract'=>999991,'amount'=>'157.50','header'=>Support::uuid(),'units'=>$units,
        'description'=>'Переменная часть арендной платы за ноябрь', 'payer'=>['name'=>'Покупатель'],'print_basis'=>$officeBasis,
        'payee'=>['name'=>'Поставщик','bankDetails'=>['account'=>str_repeat('1',20),'bank'=>'Банк',
            'bik'=>str_repeat('2',9),'correspondent_account'=>str_repeat('3',20)]],
        'data'=>['organization'=>$org,'counterparty'=>$buyer,'currency'=>$currency,
            'contract'=>$reference('contract',Support::uuid())+['organization_key'=>$org['key'],'counterparty_key'=>$buyer['key']],
            'date'=>'2026-12-06','prices_include_vat'=>false,'total'=>'157.50','lines'=>$lines],
    ];
    $transport=new VariableExpenseInvoice($db,[],0);
    $matchByInvoice=new ReflectionMethod(VariableExpenseInvoice::class,'buyerMatchesInvoice');
    $identityInvoice=['Posted'=>true,'DeletionMark'=>false,'Организация_Key'=>OnecMapping::ORGANIZATION,
        'Контрагент_Key'=>$buyer['key'],'ДоговорКонтрагента_Key'=>$plan['data']['contract']['key']];
    $match=static fn(array $document, string $name='Иванова Анна Петровна'): bool=>
        $matchByInvoice->invoke(null,$name,'ИВАНОВА  АННА ПЕТРОВНА',$buyer['key'],$plan['data']['contract']['key'],$document);
    verify($match($identityInvoice)
        && !$match($identityInvoice,'Иванова Алла Петровна')
        && !$match(['Posted'=>false]+$identityInvoice)
        && !$match(['DeletionMark'=>true]+$identityInvoice)
        && !$match(['Организация_Key'=>Support::uuid()]+$identityInvoice)
        && !$match(['Контрагент_Key'=>Support::uuid()]+$identityInvoice)
        && !$match(['ДоговорКонтрагента_Key'=>Support::uuid()]+$identityInvoice),
        'Buyer identity without an INN must be supported by a posted invoice for the exact buyer, seller and contract');
    $bodyMethod=new ReflectionMethod(VariableExpenseInvoice::class,'body');
    $body=$bodyMethod->invoke($transport,$plan);
    $readOnlyClient=new YakovlevSandbox([],$itemA,0,
        exchange:static fn()=>throw new RuntimeException('Unexpected transport request'),readOnly:true);
    try {
        $readOnlyClient->create('invoice',$body);
        throw new RuntimeException('A preview wrote to 1C');
    } catch (RuntimeException $error) {
        verify($error->getMessage()==='ONEC_PREVIEW_READ_ONLY','The preview client rejects writes before the transport');
    }
    verify($body['СуммаВключаетНДС']===false && $body['Товары'][0]['СуммаНДС']->decimal==='2.50'
        && $body['Товары'][1]['СуммаНДС']->decimal==='5.00' && $body['СуммаДокумента']->decimal==='157.50',
        'VAT is added to each service and matches the approved total');
    $receiptEntries=$entries;
    $receiptEntries[0]['quantity']='0.6776';
    $receiptEntries[0]['tariff']='976.49';
    $receiptEntries[1]['quantity']='0.5446';
    $receiptEntries[1]['tariff']='3374.46';
    [$roundedLines]=$invoiceLines->invoke(null,$receiptEntries,$items,['3Н/5'=>range(16,30)],$officeBasis);
    $roundingPlan=$plan;
    $roundingPlan['data']['lines']=$roundedLines;
    $roundingPlan['amount']=$roundingPlan['data']['total']=OnecMapping::expenseInvoiceTotal($receiptEntries);
    $roundedBody=$bodyMethod->invoke($transport,$roundingPlan);
    verify(OnecMapping::expenseQuantity('1.2345')==='1.235' && OnecMapping::expenseQuantity('1.23449999')==='1.234',
        'The fourth decimal rounds half up exactly once');
    verify($roundedBody['Товары'][0]['Количество']->decimal==='0.678'
        && $roundedBody['Товары'][0]['Сумма']->decimal==='662.06'
        && $roundedBody['Товары'][1]['Количество']->decimal==='0.545'
        && $roundedBody['Товары'][1]['Сумма']->decimal==='1839.08'
        && $roundedBody['СуммаДокумента']->decimal===$roundingPlan['amount'] && $roundingPlan['amount']==='2626.19',
        'Supplier precision is rounded before multiplying. The preview and native invoice use the same sum and per-line VAT');
    $readback=Importer::decodeExact(OnecMapping::json($body))+['Number'=>'ТЕСТ-ВЕ-2','DataVersion'=>'fixture','DeletionMark'=>false];
    $assertInvoice=new ReflectionMethod(VariableExpenseInvoice::class,'assertInvoice');
    $assertInvoice->invoke($transport,$readback,$body,$plan);
    verify(!array_key_exists('СтруктурнаяЕдиница_Key',$body),'An older prepared job keeps its original invoice payload');
    SourceCalendar::localTest()->recordReference($db);
    $due=PaymentDayCalendar::after('2026-12-08',5,'working');
    verify(($due['date'] ?? null)==='2026-12-15','Count five working days from the day after the invoice');
    verify(PaymentDayCalendar::after('2026-10-30',5,'working')['date']==='2026-11-09',
        'The due date skips public holidays as well as weekends');
    $paymentPlan=$plan+['payment_account'=>Support::uuid(),'payment_due_date'=>$due['date']];
    $paymentPlan['data']['date']='2026-12-08';
    $paymentBody=$bodyMethod->invoke($transport,$paymentPlan);
    verify($paymentBody['СтруктурнаяЕдиница_Key']===$paymentPlan['payment_account']
        && $paymentBody['ЗаголовокСчета_Key']===$plan['header'],'The bank account and print header are distinct references');
    verify(!array_key_exists('ОрганизацияПолучатель_Key',$paymentBody),'An existing plan keeps its original recipient payload');
    $paymentReadback=Importer::decodeExact(OnecMapping::json($paymentBody))
        +['Number'=>'ТЕСТ-ВЕ-2','DataVersion'=>'fixture','DeletionMark'=>false];
    $assertInvoice->invoke($transport,$paymentReadback,$paymentBody,$paymentPlan);
    $paymentReadback['СтруктурнаяЕдиница_Key']=Support::uuid();
    rejected(static fn()=>$assertInvoice->invoke($transport,$paymentReadback,$paymentBody,$paymentPlan),409);
    $recipientPlan=$paymentPlan+['payment_recipient'=>$plan['data']['organization']['key']];
    $recipientBody=$bodyMethod->invoke($transport,$recipientPlan);
    $recipientReadback=Importer::decodeExact(OnecMapping::json($recipientBody))
        +['Number'=>'ТЕСТ-ВЕ-2','DataVersion'=>'fixture','DeletionMark'=>false];
    verify($recipientReadback['ОрганизацияПолучатель_Key']===$recipientReadback['Организация_Key']
        && $recipientReadback['СтруктурнаяЕдиница_Key']===$paymentPlan['payment_account'],
        'The payment recipient in 1C is the organization that owns the verified bank account');
    $assertInvoice->invoke($transport,$recipientReadback,$recipientBody,$recipientPlan);
    unset($recipientReadback['ОрганизацияПолучатель_Key']);
    rejected(static fn()=>$assertInvoice->invoke($transport,$recipientReadback,$recipientBody,$recipientPlan),409);
    $recipientReadback['ОрганизацияПолучатель_Key']=Support::uuid();
    rejected(static fn()=>$assertInvoice->invoke($transport,$recipientReadback,$recipientBody,$recipientPlan),409);
    $readback['Товары'][0]['СуммаНДС']='2.51';
    rejected(static fn()=>$assertInvoice->invoke($transport,$readback,$body,$plan),409);
    $wrongTotal=$plan;
    $wrongTotal['data']['total']='157.51';
    try {
        $bodyMethod->invoke($transport,$wrongTotal);
        throw new RuntimeException('An inconsistent approved total was accepted');
    } catch (InvalidArgumentException $error) {
        verify($error->getMessage()==='ONEC_TOTAL_MISMATCH','Reject even a kopeck difference');
    }
    rejected(static fn()=>$transport->prepare($plan),409);
    $db->exec("UPDATE contracts SET document_date='2026-11-16' WHERE id=999991");
    $print=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$plan,$body,'ТЕСТ-ВЕ-2');
    $html=VariableExpensePrint::html($db,$print);
    verify(str_contains($html,'в течение пяти рабочих дней после даты счёта')
        && str_contains($html,'Холодное водоснабжение') && str_contains($html,'Отопление') && str_contains($html,'7,50'),
        'PDF uses the native lines, aggregate VAT and payment terms relative to the invoice date');
    $paymentPrint=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$paymentPlan,$paymentBody,'ТЕСТ-ВЕ-2');
    $paymentHtml=VariableExpensePrint::html($db,$paymentPrint);
    verify(str_contains($paymentHtml,'Оплатить до 15.12.2026.') && str_contains($paymentHtml,$plan['payee']['bankDetails']['account']),
        'PDF prints the approved due date and the verified payment account');
    $preview=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$plan,$body,'');
    $previewHtml=VariableExpensePrint::html($db,$preview);
    $finalPreviewBody=str_replace('Предварительно к оплате','Всего к оплате',substr($previewHtml,strpos($previewHtml,'<table class="parties">')));
    verify(str_contains($previewHtml,'№ ___ от 06 декабря 2026 г.') && str_contains($previewHtml,'Предварительная сумма.')
        && !str_contains($previewHtml,'ТЕСТ-ВЕ-2') && !str_contains($html,'Предварительная сумма.')
        && $finalPreviewBody===substr($html,strpos($html,'<table class="parties">')),
        'Preview and issued PDF use the same parties, service lines, totals and terms');
    foreach ([
        ['113','2025-06-18','Договор аренды апартаментов №113 от 18.06.2025','Договор аренды апартаментов № 113 от 18.06.2025'],
        ['154-Ф','2026-09-10','Договор аренды апартаментов №154-Ф от 10.09.2026','Договор аренды апартаментов № 154-Ф от 10.09.2026'],
        ['155','2026-09-28','Договор аренды нежилых помещений №155 от 28.09.2026','Договор аренды нежилых помещений № 155 от 28.09.2026'],
    ] as [$number,$date,$title,$expectedBasis]) {
        $basis=$contractBasis->invoke(null,$number,$date,$title);
        $individual=$number!=='155';
        [$serviceLines]=$invoiceLines->invoke(null,$entries,$items,['3Н/5'=>range(16,30)],$basis,null,$individual);
        $casePlan=$plan;
        $casePlan['print_basis']=$basis;
        $casePlan['data']['lines']=$serviceLines;
        $casePlan['data']['contract']['key']=Support::uuid();
        $caseBody=$bodyMethod->invoke($transport,$casePlan);
        $casePrint=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$casePlan,$caseBody,'');
        verify($basis===$expectedBasis && str_contains(VariableExpensePrint::html($db,$casePrint),$expectedBasis)
            && $caseBody['ДоговорКонтрагента_Key']===$casePlan['data']['contract']['key'],
            'Print the verified kind, number and date and keep the exact 1C contract reference for '.$number);
        verify($individual ? $caseBody['Товары'][0]['Содержание']===$personLines[0]['description']
            : str_contains($caseBody['Товары'][0]['Содержание'],'по договору аренды нежилых помещений № 155 от 28.09.2026'),
            'Retain the agreed 1C wording of service lines for '.$number);
    }
    $roundedPrint=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$roundingPlan,$roundedBody,'ТЕСТ-ВЕ-2');
    $roundingHtml=VariableExpensePrint::html($db,$roundedPrint);
    verify(str_contains($roundingHtml,'0,678') && str_contains($roundingHtml,'0,545')
        && str_contains($roundingHtml,'662,06') && str_contains($roundingHtml,'839,08'),
        'The PDF displays the same rounded quantities and charges sent to 1C');
    $offices = [
        ['3Н/5','77:07:0013001:4645','100505600033','90271853','320abec3-0c04-489a-b780-8162e4cba93a'],
        ['15Н/5','77:07:0013001:4657','100505600155','90271866','de8bb5b1-010b-4ee2-bdaf-ddd840a0382b'],
        ['06Н/6','77:07:0013001:4619','100505600164','90271990','128f0a9b-ccde-4cab-a7b8-d33e4dfcea0f'],
    ];
    $cadastre = $db->prepare("INSERT INTO cadastre(id,number,area,source_json) VALUES(?,?,100,'{}')");
    $object = $db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES(?,?,'Офис',100,?,'{}')");
    $relation = $db->prepare('INSERT INTO contract_objects(contract_id,object_id) VALUES(999991,?)');
    $document = $db->prepare('INSERT INTO external_documents(id,provider,source_id,document_date,title,amount,raw_sha256,raw_path,batch_id)
        VALUES(?,?,?,?,?,?,?,?,?)');
    $details = $db->prepare("INSERT INTO external_document_details(document_id,account_display,search_text) VALUES(?,?,'')");
    $attachment = $db->prepare("INSERT INTO external_files(id,document_id,source_id,filename,mime,sha256,byte_size,private_path,provenance)
        VALUES(?,?,?,'receipt.pdf','application/pdf',?,5,?,'native')");
    $receipt = ['period'=>$month.'-01','charge'=>'1000.20','charge_correct'=>'-10.00','total'=>'900.00'];
    $positive = array_replace($receipt,['charge_correct'=>'25.00','total'=>'1025.20']);
    $archiveShapes = [['fields'=>['record'=>$receipt]],['fields'=>['record'=>['value'=>$positive]]],$receipt];
    $pdf = "%PDF-";
    $pdfPath = Config::store()->put('native',$pdf);
    foreach ($offices as $index=>[$name,$number,$pik,$water,$waterId]) {
        $raw = Importer::json($archiveShapes[$index]);
        $blob = Config::store()->put('raw',$raw);
        $id = 999991+$index;
        $cadastre->execute([$id,$number]);
        $object->execute([$id,$name,$id]);
        if ($index<2) $relation->execute([$id]);
        foreach ([
            ['pik',$pik,'2026-11-01',sprintf('00000000-0000-0000-1000-%012d',$id),'900.00'],
            ['mosvodokanal',$water,'2026-12-03',$waterId,'23.45'],
        ] as [$provider,$account,$date,$uid,$amount]) {
            $document->execute([$uid,$provider,$uid,$date,'Проверочная квитанция',$amount,hash('sha256',$raw),$blob,$uid]);
            $details->execute([$uid,$account]);
            $attachment->execute([$uid,$uid,$uid,hash('sha256',$pdf),$pdfPath]);
        }
    }
    $cadastre->execute([999995,'77:07:0013001:99999']);
    $db->exec("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json)
        VALUES(999995,'М1.99','Машиноместо',14,999995,'{}')");
    $relation->execute([999995]);

    $registry = VariableExpenses::registry($db,$month);
    verify($registry['summary']['expected']===46 && $registry['summary']['received']===6,'Receipt coverage');
    foreach (['3Н/5'=>'-10.00','15Н/5'=>'25.00','06Н/6'=>'-10.00'] as $office=>$adjustment) {
        $pik = $registry['rooms'][$office]['sources']['pik'];
        verify($pik['amount']==='1000.20' && $pik['adjustment']===$adjustment,'Separate PIK current charges and corrections for '.$office);
    }
    verify(!isset($registry['rooms']['М1.99']),'Parking is excluded even when it is on the same contract');
    verify($registry['summary']['noncompensated_total']==='2059.79',
        'Uncompensated costs include vacant days of both partially occupied offices');
    verify($registry['rooms']['3Н/5']['days']===range(16,30),'Chargeable dates by month');
    $group = $registry['groups'][999991];
    verify(count($group['rooms'])===2 && $group['ready'],'One invoice group for both premises on the same contract');
    verify($group['supplier_total']==='2047.30' && $registry['summary']['approved_total']==='1036.16'
        && $registry['summary']['needs_sources']===0,'A complete set of sources provides the prorated invoice amount');
    verify($group['compensation_total']==='1036.16' && $group['saved']===[]
        && VariableExpenses::confirmedAmount($group)==='1036.16'
        && array_keys(VariableExpenseIssue::selection($registry['groups'],[],'mass'))===[999991],
        'Prorate the positive correction and make the partial-month invoice eligible without manual approval');
    $accountShares = $registry['accountShares'][999991];
    verify($accountShares['3Н/5']['pik']===['account'=>'100505600033','amount'=>'500.10']
        && $accountShares['3Н/5']['mosvodokanal']===['account'=>'90271853','amount'=>'11.73']
        && $accountShares['15Н/5']['pik']===['account'=>'100505600155','amount'=>'512.60']
        && !isset($accountShares['06Н/6']),'Account shares retain both sources but omit the vacant office');
    $receiptHtml = new ReflectionMethod(VariableExpensesPage::class,'receipt');
    $supplier = $receiptHtml->invoke(null,$group['rooms']['3Н/5']['sources']['pik'],true);
    verify(str_contains($supplier,'К оплате 900,00') && str_contains($supplier,'Корректировка -10,00')
        && str_contains($supplier,'preview=1'),'Supplier column uses the receipt payable, with the signed correction and original preview');
    $water = $group['rooms']['3Н/5']['sources']['mosvodokanal'];
    foreach ([null,'0.00'] as $adjustment) {
        $water['adjustment'] = $adjustment;
        $supplier = $receiptHtml->invoke(null,$water,true);
        verify(!str_contains($supplier,'Корректировка') && str_contains($supplier,'preview=1'),
            'An absent or zero correction adds no receipt note');
    }
    $water['adjustment'] = '2.45';
    verify(str_contains($receiptHtml->invoke(null,$water,true),'Корректировка +2,45'),'A positive correction remains visible');
    $customerCharges = new ReflectionMethod(VariableExpensesPage::class,'customerCharges');
    $room = $group['rooms']['3Н/5'];
    $unknown = $customerCharges->invoke(null,$accountShares['3Н/5'],$group,[],$room);
    $room['sources']['mosvodokanal']['payable'] = '0.00';
    $partial = $customerCharges->invoke(null,$accountShares['3Н/5'],$group,[],$room);
    $other = $group['rooms']['15Н/5'];
    $other['days'] = range(1,30);
    $full = $customerCharges->invoke(null,$accountShares['15Н/5'],$group,[],$other);
    verify(str_contains($unknown,'см. квитанции') && str_contains($partial,'ЛС 100505600033')
        && str_contains($partial,'К оплате нами за весь месяц · <span class="nowrap">900,00 ₽</span>')
        && str_contains($partial,'<strong class="nowrap">500,10 ₽</strong>')
        && !str_contains($partial,'Корректировка') && !str_contains($partial,'К выставлению по квитанциям')
        && str_contains($full,'512,60') && !str_contains($full,'Корректировка') && !str_contains($full,'К оплате нами за весь месяц'),
        'The customer breakdown has no correction notes and shows the full supplier payable only for a partial month');
    $priorBasis = static function(array $group,bool $prorated=false)use($month): string {
        $rooms = $group['rooms'];
        foreach ($rooms as &$room) {
            $room['sources']['mosvodokanal']['adjustment'] = null;
            unset($room['sources']['pik']['payable'],$room['sources']['mosvodokanal']['payable']);
        }
        unset($room);
        $basis = [$month,$rooms,$group['conflicts']];
        if ($prorated) $basis[] = 'calendar-day-proration';
        return hash('sha256',Importer::canonicalJson($basis));
    };
    verify($group['basis']!==$priorBasis($group),'The current invoice basis records calendar-day proration');
    verify($group['basis']!==$priorBasis($group,true),'A newly billable correction invalidates approval for the old amount');

    $db->exec("UPDATE contracts SET start_date='2026-11-01',return_confirmed='2026-11-15' WHERE id=999991");
    $movedOut = VariableExpenses::registry($db,$month);
    verify($movedOut['rooms']['3Н/5']['days']===range(1,15) && $movedOut['groups'][999991]['compensation_total']==='1036.16',
        'Charge through the confirmed return date when the tenant moves out mid-month');
    $db->exec("UPDATE contracts SET return_confirmed=NULL WHERE id=999991");
    $fullMonth = VariableExpenses::registry($db,$month);
    $fullGroup = $fullMonth['groups'][999991];
    verify($fullGroup['compensation_total']==='2072.30' && $fullMonth['summary']['noncompensated_total']==='1023.65'
        && $fullGroup['saved']===[] && $fullMonth['summary']['approved_total']==='2072.30'
        && VariableExpenses::confirmedAmount($fullGroup)==='2072.30'
        && array_keys(VariableExpenseIssue::selection($fullMonth['groups'],[],'mass'))===[999991],
        'Full-month amounts include the positive correction and enter the ready list without a saved approval');
    $pdfLines="Виды услуг\nОтопление\n  0,5446 Гкал 3374,46 1837,65 0,00 0,00 290,22\nВсего к оплате за Услуги";
    $calculator=new VariableExpenseInvoiceLines($db);
    $layout=VariableExpenseInvoiceLines::fromLayout('pik',$pdfLines,'1837.65','290.22');
    rejected(static fn()=>VariableExpenseInvoiceLines::fromLayout('pik',$pdfLines,'1840.65','290.22'),409);
    $parsed=new ReflectionProperty($calculator,'parsed');
    $parsed->setValue($calculator,['current-receipt'=>$layout]);
    $room=$fullGroup['rooms']['3Н/5'];
    $room['sources']['pik']=['provider'=>'pik','pdf'=>'current-receipt','amount'=>'1837.65'];
    $room['sources']['mosvodokanal']['amount']='0.00';
    $liveGroup=array_replace($fullGroup,['rooms'=>['3Н/5'=>$room],'basis'=>'current lease calculation']);
    $setup=['basis'=>'previous lease calculation','lines'=>[['item'=>$itemB,'item_name'=>'Отопление','unit'=>'Гкал',
        'print_label'=>'Переменная часть арендной платы (отопление)','quantity'=>'1.000','tariff'=>'1.00']]];
    $liveShares=['3Н/5'=>['pik'=>['amount'=>'2127.87'],'mosvodokanal'=>['amount'=>'0.00']]];
    $liveAdjustments=['3Н/5'=>['pik'=>'290.22']];
    $profile=new ReflectionMethod(VariableExpenses::class,'invoiceProfile');
    foreach (['preview','invoice'] as $kind) {
        $profile->invokeArgs(null,[&$liveGroup,$setup,[],$calculator,$liveShares,$liveAdjustments,$kind]);
        verify($liveGroup[$kind.'_lines'][0]['tariff']==='3374.46' && $liveGroup[$kind.'_lines'][0]['quantity']==='0.631'
            && $liveGroup[$kind.'_rounding']['allowed'] && $liveGroup[$kind.'_rounding']['difference']==='1.48'
            && $liveGroup[$kind.'_total']===OnecMapping::expenseInvoiceTotal($liveGroup[$kind.'_lines']),
            'The same mathematical rounding at fixed supplier tariff is available to preview and issue');
    }
    $strictRoom='112Н/12';
    $strict=array_replace($liveGroup,['contract'=>['id'=>1048,'number'=>'154-Ф','party_id'=>1030],
        'rooms'=>[$strictRoom=>['name'=>$strictRoom]+$room]]);
    $strictShares=[$strictRoom=>$liveShares['3Н/5']];
    $strictAdjustments=[$strictRoom=>$liveAdjustments['3Н/5']];
    $profile->invokeArgs(null,[&$strict,$setup,[],$calculator,$strictShares,$strictAdjustments,'invoice']);
    verify(!$strict['invoice_rounding']['allowed'] && $strict['invoice_rounding']['limit']==='0.00'
        && isset($strict['invoice_lines']) && VariableExpenseIssue::selection([1048=>$strict],[],'mass')===[],
        'Exact-document contract remains on review and keeps calculable invoice lines for the PDF');
    foreach ([
        [1045,'144',1028,[],'24383.59','24380.61'],
        [1046,'157',1011,[],'34315.97','34318.48'],
        [1049,'140',1031,['166Н/16'=>[]],'2398.32','2397.14'],
        [970436,'162',1010,['166Н/16'=>[]],'15589.07','15590.31'],
    ] as [$id,$number,$party,$rooms,$expected,$total]) {
        $limit=VariableExpenseInvoiceLines::roundingLimit(['id'=>$id,'number'=>$number,'party_id'=>$party],$rooms);
        verify($limit==='4.00' && VariableExpenseInvoiceLines::assessRounding($expected,$total,$limit)['allowed']
            && !VariableExpenseInvoiceLines::assessRounding('100.00','104.01',$limit)['allowed'],
            'The selected November contract accepts the allotted difference and rejects amounts above the limit');
    }
    verify(VariableExpenseInvoiceLines::roundingLimit(['id'=>999991,'number'=>'157','party_id'=>1011],[])==='2.00',
        'Other contracts keep the base limit');
    rejected(static fn()=>VariableExpenseInvoiceLines::roundingLimit(['id'=>1049,'number'=>'140','party_id'=>1010],
        ['166Н/16'=>[]]),409);
    foreach ([[1033,'125',1004,'409'],[1053,'158',1004,'409'],[1040,'141',1027,'406'],[1032,'142',1025,'414']] as [$id,$number,$party,$office]) {
        $contract=['id'=>$id,'number'=>$number,'party_id'=>$party];
        verify(VariableExpenseInvoiceLines::roundingLimit($contract,[$office=>[]],VariableExpenseScope::Second)==='5.00',
            'The documented office contracts use the approved November part-two tolerance');
        rejected(static fn()=>VariableExpenseInvoiceLines::roundingLimit($contract,[],VariableExpenseScope::Second),409);
    }
    verify(VariableExpenseInvoiceLines::assessRounding('100.00','102.00','2.00')['allowed']
        && !VariableExpenseInvoiceLines::assessRounding('100.00','102.01','2.00')['allowed']
        && !VariableExpenseInvoiceLines::assessRounding('100.00','97.99','2.00')['allowed'],
        'The limit is inclusive and applies to the absolute difference of the whole invoice');
    $twoRooms=array_replace($liveGroup,['rooms'=>['3Н/5'=>$room,'15Н/5'=>['name'=>'15Н/5']+$room]]);
    $twoShares=$liveShares+['15Н/5'=>$liveShares['3Н/5']];
    $twoAdjustments=$liveAdjustments+['15Н/5'=>$liveAdjustments['3Н/5']];
    $profile->invokeArgs(null,[&$twoRooms,$setup,[],$calculator,$twoShares,$twoAdjustments,'invoice']);
    verify($twoRooms['invoice_rounding']['difference']==='2.96' && !$twoRooms['invoice_rounding']['allowed']
        && VariableExpenseIssue::selection([999991=>$twoRooms],[],'mass')===[],
        'Two individually admissible rounded lines cannot enter the issue queue when their combined difference exceeds the limit');
    $parsed->setValue($calculator,['current-receipt'=>[[
        'service'=>'heating','rate'=>'100.00','quantity'=>'1.500','correction'=>'25.00','amount'=>'150.00',
    ]]]);
    $fixed=$calculator->calculate($liveGroup,$liveShares,['3Н/5'=>['pik'=>'25.00']],$setup,[]);
    verify($fixed['lines'][0]['quantity']==='1.750' && $fixed['lines'][0]['tariff']==='100.00' && $fixed['rounding']['allowed'],
        'A representable correction goes into billable quantity without changing the tariff');
    $staleProfile = [999991=>['invoice_profile_stale'=>true]+$fullGroup];
    verify(VariableExpenseIssue::selection($staleProfile,[],'mass')===[],
        'An automatic amount cannot launch a job with the old 1C lines');
    $db->exec("INSERT INTO contract_terms(contract_id,object_id,start_date,effective_date,source_json)
        VALUES(999991,999991,'2026-11-16','2026-11-16','{}')");
    $mixed = VariableExpenses::registry($db,$month)['groups'][999991];
    verify(count($mixed['rooms']['15Н/5']['days'])===30 && count($mixed['rooms']['3Н/5']['days'])===15
        && VariableExpenses::confirmedAmount($mixed)===$mixed['compensation_total']
        && array_keys(VariableExpenseIssue::selection([999991=>$mixed],[],'mass'))===[999991],
        'A contract with one partial office also uses the automatic amount');
    $db->exec('DELETE FROM contract_terms WHERE contract_id=999991');
    $writeFact = $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative)
        VALUES('rental_variable_expenses_part_one',?,?,1)");
    $writeFact->execute([$month.':999991',Importer::json(['basis'=>$priorBasis($fullGroup),'amount'=>'0.00'])]);
    $excluded = VariableExpenses::registry($db,$month);
    verify(VariableExpenses::confirmedAmount($excluded['groups'][999991])==='0.00'
        && VariableExpenseIssue::selection($excluded['groups'],[],'mass')===[],
        'An explicit full-month exclusion with the same evidence survives the pricing change');
    $db->exec("DELETE FROM rental_facts WHERE namespace='rental_variable_expenses_part_one' AND source_key='2026-11:999991'");
    $db->exec("UPDATE contracts SET start_date='2026-11-16' WHERE id=999991");
    $pdfMime = $db->prepare('UPDATE external_files SET mime=? WHERE id=?');
    $pdfMime->execute(['application/octet-stream',$offices[0][4]]);
    $missing = VariableExpenses::registry($db,$month);
    verify($missing['groups'][999991]['supplier_total']===null && $missing['groups'][999991]['compensation_total']===null
        && $missing['summary']['needs_sources']===1
        && VariableExpenses::confirmedAmount($missing['groups'][999991])===null,
        'Incomplete sources are kept out of the calculated amount');
    $pdfMime->execute(['application/pdf',$offices[0][4]]);
    $input = ['id'=>999991,'month'=>$month,'version'=>0,'basis'=>$group['basis'],'amount'=>'1036,16',
        'command_key'=>bin2hex(random_bytes(16))];
    $_SESSION=['user_id'=>$manager,'auth_version'=>1];
    verify(Auth::landing()==='/rental/objects','Existing landing for a manager with objects access');
    rejected(static fn()=>Service::command(VariableExpenses::REVIEW,$input),403);
    $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
    $db->exec("UPDATE roles SET grants_configured=1 WHERE id='accountant'");
    $db->exec("INSERT INTO role_page_grants(role_id,page_key,level) VALUES('accountant','rental.invoice-list',2)
        ON DUPLICATE KEY UPDATE level=VALUES(level)");
    rejected(static fn()=>PagePolicy::guard('/rental/objects','GET'),403);
    verify(Auth::landing()==='/rental/document-schedule','Restricted accountant lands on the document schedule');
    PagePolicy::guard(Auth::landing(),'GET');
    $pageClass = new ReflectionClass(VariableExpensesPage::class);
    $expensePage = $pageClass->newInstanceWithoutConstructor();
    $pageClass->getConstructor()->invoke($expensePage,VariableExpenseScope::First);
    $renderContract = new ReflectionMethod(VariableExpensesPage::class,'contract');
    $previewGroup = ['invoice_total'=>$fullGroup['compensation_total']]+$fullGroup;
    $newInvoice = $renderContract->invoke($expensePage,$month,'all',$previewGroup,[],true);
    verify(!str_contains($newInvoice,VariableExpenseIssue::START)
        && !str_contains($newInvoice,'name="invoice_number"') && !str_contains($newInvoice,'name="invoice_date"')
        && !str_contains($newInvoice,'name="edo"'),'The calculation shows preview and leaves issuance to the common dialog');
    verify(str_contains($newInvoice,'Предпросмотр счёта') && str_contains($newInvoice,'invoice_preview=1')
        && !str_contains($renderContract->invoke($expensePage,$month,'all',$fullGroup,[],false),'invoice_preview=1')
        && !str_contains($renderContract->invoke($expensePage,$month,'all',$previewGroup,[],false),'invoice_preview=1'),
        'A preview link requires current line pricing and access to the configured contract');
    $previewOnly = $renderContract->invoke($expensePage,$month,'all',['preview_total'=>'2175.92']+$fullGroup,[],true);
    verify(str_contains($previewOnly,'invoice_preview=1') && str_contains($previewOnly,'2 175,92')
        && !str_contains($previewOnly,VariableExpenseIssue::START),'A preview-only profile shows its amount without enabling issuance');
    $issueQueue = new ReflectionMethod(VariableExpensesPage::class,'issueQueue');
    $issuable = [];
    foreach (range(1,5) as $id) {
        $issuable[$id] = $previewGroup;
        $issuable[$id]['contract']['party_id']=$id;
    }
    $open = $issueQueue->invoke($expensePage,$month,'all',$issuable,[],[],$issuable,true,false,null);
    verify(substr_count($open['body'],'form="expense-issue-one"')===5 && !str_contains($open['actions'],' disabled'),
        'The common dialog offers the existing single, five-party and all-ready modes');
    $manualGroups = $issuable;
    $manualGroups[1]['manual_pdf']=true;
    $manualQueue = $issueQueue->invoke($expensePage,$month,'all',$manualGroups,[],[],$manualGroups,true,false,null);
    $manualMessage='PDF счёта из 1С передать вручную.';
    verify(substr_count($manualQueue['body'],$manualMessage)===1,'Only the manual delivery contract has a handoff note');
    $manualTransport=new class($db,[],0) extends VariableExpenseInvoice {
        public array $steps=[];
        protected function step(string $label,callable $work): mixed
        {
            $this->steps[]=$label;
            return null;
        }
    };
    $manualJob=$manualTransport->draft(['manual_pdf'=>true,'state'=>'complete',
        'invoice'=>['number'=>'TEST-MANUAL','date'=>'2026-12-09']],static function(): void {
        throw new RuntimeException('Manual delivery unexpectedly tried to save a Diadoc draft');
    });
    verify($manualTransport->steps===['Проверка проведённого счёта в 1С']
        && $manualJob['edo']==='manual_pdf' && !isset($manualJob['draft'])
        && str_contains((new ReflectionMethod(VariableExpensesPage::class,'issueStatus'))->invoke(null,$manualJob),$manualMessage),
        'A completed 1C invoice stays available for manual PDF delivery without touching Diadoc');
    $single = $issueQueue->invoke($expensePage,$month,'all',$issuable,[],[],[1=>$issuable[1]],true,false,1);
    verify(substr_count($single['actions'],' disabled')===2 && str_contains($single['body'],'value="1" required checked'),
        'A configured one-contract trial does not enable five or all');
    $queueJobs=[
        1=>['state'=>'running','amount'=>'100.00','number'=>'155','invoice'=>['number'=>'TEST-1','date'=>'2026-12-06'],
            'progress'=>['batch'=>'test-run','events'=>[]]],
        2=>['state'=>'queued','amount'=>'100.00'],
    ];
    $queueBatch=['key'=>'test-run','targets'=>[1,2],'jobs'=>$queueJobs,'rollback'=>false];
    $running = $issueQueue->invoke($expensePage,$month,'all',$issuable,$queueBatch,$queueJobs,
        array_slice($issuable,2,null,true),true,true,null);
    verify(substr_count($running['actions'],' disabled')===3 && str_contains($running['body'],'registry-ui-info">В очереди')
        && str_contains($running['body'],'registry-ui-info">Выполняется · сохранение PDF в Диадоке')
        && str_contains($running['body'],'TEST-1') && $open['version']!==$running['version']
        && str_contains($running['footer'],'обработано 0 из 2 · в очереди 1 · в работе договор № 155')
        && str_contains($running['footer'],'Окно и страницу можно закрыть.'),
        'The live dialog distinguishes queued, working and already-created invoices while blocking another start');
    $rowAction = new ReflectionMethod(VariableExpensesPage::class,'rowAction');
    $previewReady = ['preview_total'=>'2175.92']+$fullGroup;
    $link = $rowAction->invoke($expensePage,$month,'rented',$previewReady,[],[],true,false);
    verify(str_contains($link,'Предпросмотр счёта') && str_contains($link,'flag=rented')
        && str_contains($link,'invoice_preview=1') && str_contains($link,'target="_blank"')
        && !str_contains($link,'data-rental-open'),'The ready row opens the PDF directly and keeps the selected filter');
    verify(str_contains($rowAction->invoke($expensePage,$month,'all',$previewReady,[],[],true,true),'invoice_preview=1'),
        'The row still opens a preview when issuance is available from the separate dialog');
    verify(str_contains($rowAction->invoke($expensePage,$month,'all',$fullGroup,[],[],true,false),'Подробнее')
        && str_contains($rowAction->invoke($expensePage,$month,'all',$previewReady,[],['trial_contract'=>999992],true,false),'Подробнее'),
        'Unavailable preview opens the calculation and its reason even for an automatic amount');
    $partialPreview=['preview_total'=>'1036.16']+$group;
    verify(str_contains($rowAction->invoke($expensePage,$month,'all',$partialPreview,[],[],true,false),'invoice_preview=1')
        && !str_contains($renderContract->invoke($expensePage,$month,'all',$partialPreview,[],true),'Подтвердить сумму'),
        'The partial-month row opens the PDF directly and its detail view has no approval form');
    $blockedPartial=['preview_rounding'=>['allowed'=>false,'difference'=>'1.24','limit'=>'0.00'],
        'preview_calculation_failed'=>true]+$partialPreview;
    verify(str_contains($rowAction->invoke($expensePage,$month,'all',$blockedPartial,[],[],true,false),'invoice_preview=1')
        && VariableExpenseIssue::selection([999991=>$blockedPartial],[],'mass')===[],
        'Keep a partial-month PDF available while the exact amount check prevents issuance');
    foreach ([
        [$previewReady,['state'=>'complete'],[],true,false],
        [$previewReady,[],[],false,false],
    ] as $arguments) {
        $link = $rowAction->invoke($expensePage,$month,'all',...$arguments);
        verify(str_contains($link,'Подробнее') && !str_contains($link,'invoice_preview=1'),
            'Keep detail access for prior releases and roles with read access');
    }
    $db->exec("UPDATE contracts SET start_date='2026-11-01' WHERE id=999991");
    rejected(static fn()=>Service::command(VariableExpenses::REVIEW,['basis'=>$fullGroup['basis'],'amount'=>'2072,30',
        'command_key'=>bin2hex(random_bytes(16))]+$input),409);
    $db->exec("UPDATE contracts SET start_date='2026-11-16' WHERE id=999991");
    rejected(static fn()=>Service::command(VariableExpenses::REVIEW,$input),409);
    $writeFact->execute([$month.':999991',Importer::json(['basis'=>$priorBasis($group,true),'amount'=>'0.00'])]);
    $excludedPartial=VariableExpenses::registry($db,$month)['groups'][999991];
    verify(VariableExpenses::confirmedAmount($excludedPartial)==='0.00'
        && VariableExpenseIssue::selection([999991=>$excludedPartial],[],'mass')===[],
        'Preserve an explicit exclusion for a partial-month contract');
    $withdrawButton=$rowAction->invoke($expensePage,$month,'rented',$excludedPartial,[],[],true,false);
    verify(str_contains($withdrawButton,'btn-danger') && str_contains($withdrawButton,VariableExpenses::WITHDRAW)
        && str_contains($withdrawButton,'Снять исключение'),'An existing exclusion can be withdrawn from its row');
    $withdraw=['command_key'=>bin2hex(random_bytes(16))]+$input;
    $_SESSION=['user_id'=>$manager,'auth_version'=>1];
    rejected(static fn()=>Service::command(VariableExpenses::WITHDRAW,$withdraw),403);
    $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
    $withdrawResult=Service::command(VariableExpenses::WITHDRAW,$withdraw);
    verify(Service::command(VariableExpenses::WITHDRAW,$withdraw)==$withdrawResult,'Withdrawal is idempotent');
    $withdrawn=VariableExpenses::registry($db,$month);
    $withdrawnGroup=$withdrawn['groups'][999991];
    verify(VariableExpenses::confirmedAmount($withdrawnGroup)==='1036.16' && $withdrawnGroup['saved']['version']===1
        && !$withdrawn['summary']['not_billed']
        && array_keys(VariableExpenseIssue::selection([999991=>$withdrawnGroup],[],'mass'))===[999991],
        'Withdrawal restores the automatic amount and eligibility for the whole contract');
    $fakeTransport=new class extends VariableExpenseInvoice {
        public array $calls=[];
        public bool $failDraft=true;
        public function __construct() {}
        public function prepare(array $job): array
        {
            verify($job['room_days']===['3Н/5'=>range(16,30),'15Н/5'=>range(16,30)],
                'Both charged offices reach the invoice preparation with the correct days');
            $this->calls[]='prepare';
            return $job+['data'=>['verified'=>true]];
        }
        public function issue(array $job): array { $this->calls[]='issue'; return ['number'=>'ТЕСТ-ВЕ-2','date'=>'2026-12-04']; }
        public function draft(array $job,callable $save): array
        {
            return $this->step('Сохранение PDF счёта в черновиках',function() use ($job,$save): array {
                $this->calls[]='draft';
                $job['exchange']=['buyer'=>'fixture'];
                $save($job);
                if ($this->failDraft) throw new RuntimeException('Диадок не ответил.',409);
                return $job+['edo'=>'draft','draft'=>'fixture-draft'];
            });
        }
        public function rollback(array $job): void
        {
            verify(isset($job['invoice'],$job['draft']),'Rollback receives references to both allocated documents');
            $this->calls[]='rollback';
        }
    };
    $approved=VariableExpenses::registry($db,$month)['groups'][999991];
    $batch=['key'=>'test-start','requested'=>time(),'targets'=>[999991],'rollback'=>false,'jobs'=>[999991=>['key'=>bin2hex(random_bytes(16)),'state'=>'queued',
        'contract'=>999991,'number'=>'TEST-VE','party'=>999991,'basis'=>$approved['basis'],'amount'=>'1036.16']]];
    $process=new ReflectionMethod(VariableExpenseIssue::class,'process');
    $run=static function()use($process,$db,&$batch,$fakeTransport): void {
        $process->invokeArgs(null,[$db,&$batch,999991,$fakeTransport]);
    };
    $run();
    verify($batch['jobs'][999991]['state']==='failed' && isset($batch['jobs'][999991]['invoice']),
        'Failed Diadoc confirmation retains 1C receipt');
    $snapshot=new ReflectionMethod(VariableExpensesPage::class,'singleProgress');
    $failedProgress=$snapshot->invoke(null,$batch,false);
    verify($failedProgress['failed'] && $failedProgress['message']==='Диадок не ответил.'
        && array_column($failedProgress['events'],'type')===['step','step-end','step','step-end']
        && $failedProgress['events'][1]['failed']===false && $failedProgress['events'][3]['failed']===true,
        'Single-invoice progress retains successful preparation and the actual failed step');
    $batch['key']='test-resume';
    verify($snapshot->invoke(null,$batch,true)['events']===[], 'A retry never shows progress from the previous attempt');
    $issueError=new ReflectionMethod(VariableExpenseIssue::class,'error');
    verify(str_contains($issueError->invoke(null,new RuntimeException('DIADOC_LOCAL_NETWORK')),'тот же черновик')
        && str_contains($issueError->invoke(null,new RuntimeException('DIADOC_LOCAL_ROUTE')),'не смог подключиться'),
        'Show whether the provider is unreachable or the same draft needs confirmation');
    $fakeTransport->failDraft=false;
    $run();
    $run();
    verify($fakeTransport->calls===['prepare','issue','draft','draft'],'Retry and replay do not create a second invoice');
    $summary=VariableExpenses::registry($db,$month)['summary'];
    verify($summary['onec']===1 && $summary['drafts']===1 && $summary['sent']===0,'A draft counts as an invoice and draft only');
    rejected(static fn()=>Service::command(VariableExpenses::WITHDRAW,['version'=>1,'command_key'=>bin2hex(random_bytes(16))]+$input),409);
    $batch['rollback']=true;
    $run();
    $run();
    verify($batch['jobs'][999991]['state']==='rolled_back' && count($fakeTransport->calls)===5,
        'Rollback is recorded once and does not change the approved amount');
    $record = ['version'=>1,'command_key'=>bin2hex(random_bytes(16)),'invoice_number'=>'ТЕСТ-ВЕ-1',
        'invoice_date'=>$month.'-30','edo'=>'sent']+$input;
    rejected(static fn()=>Service::command(VariableExpenses::RECORD,$record),422);
    $record['edo'] = 'no_exchange';
    Service::command(VariableExpenses::RECORD,$record);
    rejected(static fn()=>Service::command(VariableExpenses::WITHDRAW,['version'=>2,'command_key'=>bin2hex(random_bytes(16))]+$input),409);
    $afterRecord = VariableExpenses::registry($db,$month);
    $oldInvoice = $renderContract->invoke($expensePage,$month,'all',$afterRecord['groups'][999991],[],false);
    verify(str_contains($oldInvoice,'ТЕСТ-ВЕ-1') && str_contains($oldInvoice,'Сохранить отметку об ЭДО')
        && !str_contains($oldInvoice,'Выпустить для контрагента'),'An existing manual invoice can still receive an EDO status');
    $summary = $afterRecord['summary'];
    verify($summary['approved_total']==='1036.16' && $summary['onec']===1 && $summary['sent']===0
        && $summary['without_edo']===1,'The invoice amount and separate EDO state are preserved');
    rejected(static fn()=>Service::command(VariableExpenses::RECORD,['command_key'=>bin2hex(random_bytes(16))]+$record),409);
    Service::command(VariableExpenses::RECORD,['version'=>2,'command_key'=>bin2hex(random_bytes(16)),
        'edo'=>'sent','edo_reference'=>'проверка-отправки-1']+$record);
    verify(VariableExpenses::registry($db,$month)['summary']['sent']===1,'EDO submission needs an explicit record');
    $db->exec("DELETE FROM contract_objects WHERE contract_id=999991");
    $updated = VariableExpenses::registry($db,$month);
    verify($updated['summary']['approved']===0 && $updated['summary']['sent']===1,'A refresh preserves prior external records');
    verify(!$updated['groups'][999991]['ready'],'Changed occupancy cannot be reissued from the old basis');

    $db->exec("INSERT INTO parties(id,name,inn,source_json) VALUES
        (999996,'ТТК, первый контрагент','9725050020','{}'),(999997,'ТТК, второй контрагент','9728162187','{}')");
    $db->exec("INSERT INTO contracts(id,number,party_id,start_date,end_date,status,source_json) VALUES
        (999996,'140',999996,'2026-02-09','2026-11-30','active','{}'),
        (999997,'162',999997,'2026-12-01',NULL,'active','{}')");
    $cadastre->execute([999996,'77:07:0013001:4808']);
    $object->execute([999996,'166Н/16',999996]);
    $db->exec('INSERT INTO contract_objects(contract_id,object_id) VALUES(999996,999996),(999997,999996)');
    foreach ([
        ['pik','140505601665','2026-11-01','00000000-0000-0000-1000-000000999996','900.00'],
        ['mosvodokanal','90272057','2026-12-03','d64fce07-3e7d-4c56-9aff-63f7c58208d6','23.45'],
    ] as [$provider,$account,$date,$uid,$amount]) {
        $document->execute([$uid,$provider,$uid,$date,'Проверочная квитанция',$amount,hash('sha256',$raw),$blob,$uid]);
        $details->execute([$uid,$account]);
        $attachment->execute([$uid,$uid,$uid,hash('sha256',$pdf),$pdfPath]);
    }

    $split = VariableExpenses::registry($db,$month);
    verify($split['summary']['rented']===1 && $split['summary']['received']===8,'Count a split office and each receipt only once');
    verify($split['groups'][999996]['rooms']['166Н/16']['days']===range(1,4)
        && $split['groups'][999997]['rooms']['166Н/16']['days']===range(5,30),
        'Use the confirmed November allocation, including both boundary dates');
    verify($split['groups'][999996]['compensation_total']==='136.49' && $split['groups'][999997]['compensation_total']==='887.16',
        'The two allocations sum to the original charge without an extra kopeck');
    $firstShare = $split['accountShares'][999996]['166Н/16'];
    $secondShare = $split['accountShares'][999997]['166Н/16'];
    verify(bcadd($firstShare['pik']['amount'],$firstShare['mosvodokanal']['amount'],2)==='136.49'
        && bcadd($secondShare['pik']['amount'],$secondShare['mosvodokanal']['amount'],2)==='887.16'
        && bcadd($firstShare['pik']['amount'],$secondShare['pik']['amount'],2)==='1000.20'
        && bcadd($firstShare['mosvodokanal']['amount'],$secondShare['mosvodokanal']['amount'],2)==='23.45',
        'Each contract and each account reconcile to the original charge across adjacent periods');
    $positiveRaw = Importer::json(['period'=>'2026-11-01','charge'=>'1000.20','charge_correct'=>'83.59','total'=>'1083.79']);
    $db->prepare('UPDATE external_documents SET raw_sha256=?,raw_path=? WHERE id=?')
        ->execute([hash('sha256',$positiveRaw),Config::store()->put('raw',$positiveRaw),'00000000-0000-0000-1000-000000999996']);
    $positiveSplit = VariableExpenses::registry($db,$month);
    verify($positiveSplit['groups'][999996]['compensation_total']==='147.64'
        && $positiveSplit['groups'][999997]['compensation_total']==='959.60'
        && bcadd($positiveSplit['accountShares'][999996]['166Н/16']['pik']['amount'],
            $positiveSplit['accountShares'][999997]['166Н/16']['pik']['amount'],2)==='1083.79',
        'Both contracts together receive exactly the current charge and the upward correction for the account');
    verify($db->query('SELECT start_date FROM contracts WHERE id=999997')->fetchColumn()==='2026-12-01',
        'The November calculation does not change the stored contract dates');

    $relation->execute([999996]);
    $overlap = VariableExpenses::registry($db,$month);
    verify($overlap['rooms']['166Н/16']['occupancy']==='check' && !isset($overlap['groups'][999996]) && !isset($overlap['groups'][999997]),
        'An additional overlapping contract prevents an allocation');
    $db->exec("UPDATE parties SET inn='9999999999' WHERE id=999997");
    $unverified = VariableExpenses::registry($db,$month);
    verify($unverified['rooms']['166Н/16']['occupancy']==='check' && !isset($unverified['groups'][999996]),
        'An unverified replacement counterparty prevents an allocation');
    echo "Receipt coverage, split occupancy, monetary basis, permissions and command replay OK\n";
} catch (Throwable $failure) {
    fwrite(STDERR,$failure->getMessage().PHP_EOL);
    $failed = true;
} finally {
    $db->rollBack();
}
if (!empty($failed)) exit(1);
