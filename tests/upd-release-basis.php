<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping, Support};
use Modules\Rental\{MonthlyBankEvidence, UpdReleaseBasis};

function releaseExpect(mixed $actual, mixed $expected, string $case): void
{
    if ($actual !== $expected) throw new RuntimeException($case);
    echo "PASS $case\n";
}

function releaseReject(callable $inspect, string $case): void
{
    try {
        $inspect();
    } catch (DomainException) {
        echo "PASS $case\n";
        return;
    }
    throw new RuntimeException($case);
}

$ref = 'aaaaaaaa-1111-2222-3333-aaaaaaaaaaaa';
$party = 'bbbbbbbb-1111-2222-3333-bbbbbbbbbbbb';
$contract = 'cccccccc-1111-2222-3333-cccccccccccc';
$item = 'dddddddd-1111-2222-3333-dddddddddddd';
$month = '2026-11';
$invoice = ['id'=>12, 'number'=>'TEST-12', 'issued'=>'2026-10-15', 'amount'=>'315.00'];
$bill = ['invoice_id'=>12, 'reference'=>$ref, 'amount'=>'105.00'];
$november = ['Номенклатура'=>$item, 'Содержание'=>'Аренда офиса №20 за ноябрь 2026 г.', 'Количество'=>1,
    'Цена'=>100, 'Сумма'=>100, 'СтавкаНДС'=>'НДС5', 'СуммаНДС'=>5];
$december = array_replace($november, ['Содержание'=>'Аренда офиса №20 за декабрь 2026 г.', 'Цена'=>200,
    'Сумма'=>200, 'СуммаНДС'=>10]);
$record = ['Ref_Key'=>$ref, 'Организация_Key'=>OnecMapping::ORGANIZATION, 'Контрагент_Key'=>$party,
    'ДоговорКонтрагента_Key'=>$contract, 'Posted'=>true, 'DeletionMark'=>false, 'Number'=>$invoice['number'],
    'Date'=>$invoice['issued'].'T10:00:00', 'СуммаДокумента'=>315, 'СуммаВключаетНДС'=>false, 'Товары'=>[$november,$december]];
$read = static fn(array $row, array $matched): array => UpdReleaseBasis::fromInvoice($row, $ref, $invoice, $matched, $month);
$result = $read($record, $bill);
releaseExpect([$result['amount'],$result['tax'],count($result['lines'])], ['105.00','5.00',1], 'only the selected month is closed');
releaseExpect($result['lines'][0]['description'], $november['Содержание'], 'exact document line text');
$extraRef='eeeeeeee-1111-2222-3333-eeeeeeeeeeee';
$extraLine=array_replace($november,['Содержание'=>'Аренда офиса №20 (доплата по ДС№1 от 02.11.26) за период с 03 по 30 ноября 2026г.',
    'Цена'=>20,'Сумма'=>20,'СуммаНДС'=>1]);
$recordExtra=array_replace($record,['Ref_Key'=>$extraRef,'Number'=>'TEST-EXTRA','Date'=>'2026-11-02T10:00:00',
    'СуммаДокумента'=>21,'Товары'=>[$extraLine]]);
$extraBasis=UpdReleaseBasis::fromInvoice($recordExtra,$extraRef,
    ['id'=>null,'number'=>'TEST-EXTRA','issued'=>'2026-11-02','amount'=>'21.00'],
    ['reference'=>$extraRef,'invoice_id'=>null,'amount'=>'21.00'],$month);
$proof=$result;
$proof['rent_supplement']=['base_amount'=>'105.00','reference'=>$extraRef,'number'=>'TEST-EXTRA','issued'=>'2026-11-02',
    'amount'=>'21.00','agreement'=>'ДС№1 от 02.11.26'];
$proof['amount']='126.00';
$proof['tax']='6.00';
$proof['lines'][]=$extraBasis['lines'][0]+['invoice_ref'=>$extraRef];
UpdReleaseBasis::assertInvoiceUnchanged($record,$proof,$invoice,$month,$recordExtra);
foreach ([null,$record,array_replace($recordExtra,['ДоговорКонтрагента_Key'=>$party]),
    array_replace($recordExtra,['СуммаДокумента'=>22]),array_replace($recordExtra,['Posted'=>false])] as $invalidExtra) {
    try {
        UpdReleaseBasis::assertInvoiceUnchanged($record,$proof,$invoice,$month,$invalidExtra);
        throw new LogicException('An invalid or missing supplementary source was accepted.');
    } catch (DomainException|RuntimeException $error) {
        releaseExpect($error->getMessage()!=='',true,'Both originals are rechecked before closing.');
    }
}

$included = array_replace($record, ['СуммаВключаетНДС'=>true, 'Товары'=>[
    array_replace($november, ['Цена'=>105, 'Сумма'=>105]), array_replace($december, ['Цена'=>210, 'Сумма'=>210]),
]]);
$row = $read($included, $bill)['lines'][0];
releaseExpect([$row['net'],$row['tax'],$row['gross']], ['100.00','5.00','105.00'], 'VAT already included in the invoice total');
$paidBasis=UpdReleaseBasis::onPayment($read($included,$bill),'104.97');
releaseExpect([$paidBasis['billed_amount'],$paidBasis['amount'],$paidBasis['lines'][0]['price'],$paidBasis['tax']],
    ['105.00','104.97','104.97000000','5.00'],'paid amount preserves the source and recomputes the VAT-inclusive price');
UpdReleaseBasis::assertInvoiceUnchanged($included,$paidBasis,$invoice,$month);
UpdReleaseBasis::assertInvoiceUnchanged($included,$read($included,$bill)+['received_amount'=>'104.97'],$invoice,$month);
echo "PASS fresh 1C invoice validation supports both shortfall choices.\n";
try {
    $changed=$included;
    $changed['Товары'][0]['Содержание']='Аренда офиса №21 за ноябрь 2026 г.';
    UpdReleaseBasis::assertInvoiceUnchanged($changed,$read($included,$bill)+['received_amount'=>'104.97'],$invoice,$month);
    throw new LogicException('A changed invoice was accepted.');
} catch (RuntimeException $error) {
    releaseExpect($error->getCode(),409,'the full amount choice still detects changed original invoice lines');
}
$several=$result;
$several['amount']='210.00';
$several['lines'][]=$several['lines'][0];
$distributed=UpdReleaseBasis::onPayment($several,'209.97');
releaseExpect([array_column($distributed['lines'],'gross'),$distributed['amount']], [['104.99','104.98'],'209.97'],
    'proportional lines sum to the exact paid amount after cent rounding');
releaseReject(fn()=>UpdReleaseBasis::onPayment($result,'105.01'),'paid amount cannot exceed the billed amount');
$decimalLine = Support::decode('{"Сумма":100.03,"СуммаНДС":5.00}');
releaseExpect($decimalLine, ['Сумма'=>'100.03','СуммаНДС'=>'5.00'], 'source decimals keep exact precision');
releaseReject(fn()=> $read(array_replace($record, ['Posted'=>false]), $bill), 'unposted originals are rejected');
releaseReject(fn()=> $read($record, array_replace($bill, ['amount'=>'315.00'])), 'invoice total cannot replace the monthly amount');
releaseReject(fn()=> $read($record, array_replace($bill, ['invoice_id'=>13])), 'a different ERP invoice cannot reuse this basis');

$check = ['matched'=>false, 'all_linked'=>true, 'bank_confirmed'=>true, 'bills'=>[$bill],
    'calculated'=>'106.00', 'billed'=>'105.00', 'received'=>'105.00'];
$decision = ['source'=>'onec','amount'=>'105.00'];
releaseExpect(UpdReleaseBasis::comparison($check, $decision), null, 'accepted 1C amount with verified payment');
releaseExpect(UpdReleaseBasis::comparison($check, ['source'=>'erp','amount'=>'106.00']) !== null, true, 'a different approved amount needs evidence');
releaseExpect(UpdReleaseBasis::comparison(array_replace($check, ['bank_confirmed'=>false]), $decision) !== null, true,
    'accepted amount cannot override missing bank evidence');

$bankPayment = new ReflectionMethod(MonthlyBankEvidence::class, 'payment');
$originals = [$ref=>['number'=>'АЯИП-000012','party_ref'=>$party,'currency_ref'=>'RUB','status'=>'Проведён']];
$incoming = ['party'=>$party, 'currency'=>'RUB', 'mentioned'=>[13], 'lines'=>[
    ['СчетНаОплату_Key'=>$ref,'LineNumber'=>'1','СуммаПлатежа'=>'25.20','СуммаВозврата'=>'0','СуммаВзаиморасчетов'=>'25.20'],
]];
$conflict = [];
$paid = $bankPayment->invokeArgs(null, ['25.20',$incoming,$originals,&$conflict]);
releaseExpect($paid, [], 'a linked payment with conflicting purpose stays unconfirmed');
releaseExpect($conflict, ['links'=>[$ref=>'25.20'],'mentioned'=>[13]], 'the journal can show the actual conflicting payment and invoice');
$incoming['mentioned'] = [12];
$conflict = [];
$paid = $bankPayment->invokeArgs(null, ['25.20',$incoming,$originals,&$conflict]);
releaseExpect([$paid,$conflict], [[$ref=>'25.20'],[]], 'after correcting the purpose the same payment confirms without an override');
