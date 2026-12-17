<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{Details,MesClient,Registry,Support};
use Modules\Rental\{VariableExpenseInvoiceLines,VariableExpensePartTwo,VariableExpensePrimary,VariableExpenseScope};

function expectMesNovember(bool $ok,string $message):void
{
    if (!$ok) throw new RuntimeException($message);
}

$account='2000208242';
$register='77660001012436';
$mock=static function(string $method,string $path) use($account,$register):array {
    if ($method!=='GET') throw new RuntimeException('Unexpected provider request');
    $reply=match($path) {
        '/api/v8/accounts'=>[['id'=>$account,'tenancy'=>['register'=>$register]]],
        '/api/v7/accounts/'.$account.'/documents'=>[['canDownload'=>true,'value'=>[
            'documentId'=>'fixture-invoice','reportId'=>'INVOICE_2','documentType'=>'Счет-фактура',
            'documentDate'=>'30.11.2026','documentNum'=>'61821126370669','amount'=>'22525.60',
        ]]],
    };
    return ['status'=>200,'raw'=>Support::json($reply)];
};
$documents=(new MesClient(['auth'=>'fixture'],$mock))->documents($account,'2026-11-01','2026-11-30');
$normalized=Registry::normalize('mosenergo',$documents[0]);
expectMesNovember($normalized['account_id']===$account && Details::fields($documents[0])['account_display']===$register,
    'Archive keeps the transport ID and displays the actual billing account.');
expectMesNovember($normalized['source_id']===Support::json([$account,'fixture-invoice','INVOICE_2']),
    'The archive identity is independent from the display register.');

$rows=new ReflectionMethod(VariableExpensePrimary::class,'rows');
$withSupplierVat=new ReflectionMethod(VariableExpensePartTwo::class,'mesWithSupplierVat');
foreach (['2295,621'=>['18463,61','22525.60'],'7173,36'=>['57695,12','70388.05'],
    '6108,938'=>['49134,01','59943.49']] as $quantity=>[$amount,$gross]) {
    $result=$rows->invoke(null,"$quantity 8,04297 $amount 0",6)[0];
    expectMesNovember($result['rate']==='8.042970' && $result['amount']===str_replace(',','.',$amount),
        'November tariff and supplier amount retain their source precision.');
    expectMesNovember($withSupplierVat->invoke(null,$result['amount'])===$gross,
        'The source charge including supplier VAT matches each confirmed November document.');
}
try {
    $rows->invoke(null,'6108,938 8,04297 49134,00 0',6);
    throw new RuntimeException('An incorrect source amount was accepted.');
} catch (RuntimeException $error) {
    expectMesNovember($error->getCode()===422,'The original total still needs to match to kopecks.');
}

$templates=['electricity'=>['item'=>'fixture']];
$rule=['provider'=>'mosenergo','key'=>'77660001012119','kind'=>'electricity','numerator'=>'62.9','denominator'=>'1311'];
$sourceId=VariableExpensePartTwo::sourceId($rule);
$sourceRow=['service'=>'electricity','quantity'=>'6108.938','rate'=>'8.042970',
    'amount_without_supplier_vat'=>'49134.01','amount'=>'59943.49','correction'=>'0.00'];
$allocate=static fn(array $rule,array $row,int $before=0,int $days=30): array=>array_values(
    VariableExpensePartTwo::allocate([$rule],[$sourceId=>['rows'=>[$row],'pdf'=>null,'account'=>$rule['key']]],$before,$days,30)['lines']);
[$electricity]=$allocate($rule,$sourceRow);
$november=['414'=>[$electricity]];
$invoice=VariableExpensePartTwo::pricing($november,$templates,[],'0.00','2026-11');
expectMesNovember($electricity['quantity']==='6108.938' && $electricity['allocated_quantity']==='293.099'
    && $electricity['amount']==='2875.30' && $electricity['vat']==='143.77'
    && $invoice['lines'][0]['tariff']==='9.81' && $invoice['lines'][0]['quantity']==='293.099'
    && $invoice['total']==='3019.07' && $invoice['rounding']['allowed']
    && VariableExpensePartTwo::invoiceTariffProblem($november,'2026-11')===null,
    'The November contract uses the physical volume times its area share and calculates separate 5% VAT.');
$alternate=['414'=>$allocate($rule,array_replace($sourceRow,['amount'=>'61089.38']))];
expectMesNovember(VariableExpensePartTwo::pricing($alternate,$templates,[],'0.00','2026-11')['lines'][0]['tariff']==='10.00',
    'The source amount and volume determine the invoice rate without a fixed override.');
$splitRule=array_replace($rule,['numerator'=>'73.7']);
[$firstTen]=$allocate($splitRule,$sourceRow,0,10);
[$lastTwenty]=$allocate($splitRule,$sourceRow,10,20);
[$fullMonth]=$allocate($splitRule,$sourceRow);
expectMesNovember($firstTen['allocated_quantity']==='114.475' && $lastTwenty['allocated_quantity']==='228.949'
    && bcadd($firstTen['allocated_quantity'],$lastTwenty['allocated_quantity'],3)===$fullMonth['allocated_quantity'],
    'Successive contracts split the physical volume by days without losing a rounding remainder.');
$excluded=array_replace($rule,['mode'=>'excluded']);
expectMesNovember($allocate($excluded,$sourceRow)===[],'An excluded office still has no MES volume.');
[$corrected]=$allocate($rule,array_replace($sourceRow,['correction'=>'10.22']));
$correctedQuote=VariableExpensePartTwo::pricing(['414'=>[$corrected]],$templates,[],'0.00','2026-11');
expectMesNovember($corrected['allocated_quantity']==='293.099' && $corrected['correction']==='0.49'
    && $correctedQuote['lines'][0]['quantity']==='293.149' && $correctedQuote['total']==='3019.58',
    'A positive source adjustment retains its existing billing treatment in addition to the measured volume.');
$withDifference=['414'=>[array_replace($electricity,['gross'=>'3019.08'])]];
expectMesNovember(!VariableExpensePartTwo::pricing($withDifference,$templates,[],'0.00','2026-11')['rounding']['allowed']
    && VariableExpensePartTwo::pricing($withDifference,$templates,[],'2.00','2026-11')['rounding']['allowed'],
    'The same difference keeps the exact-match contract blocked and passes the general tolerance.');
foreach (['2026-12'=>$electricity,'2026-11'=>array_diff_key($electricity,['source_amount_without_supplier_vat'=>true])] as $month=>$row) {
    $unsupported=['206'=>[$row]];
    expectMesNovember(VariableExpensePartTwo::invoiceTariffProblem($unsupported,$month)!==null,
        'The precision guard still applies without confirmed supplier VAT or outside the approved month.');
    try {
        VariableExpensePartTwo::pricing($unsupported,$templates,[],'2.00',$month);
        throw new RuntimeException('An unapproved tariff was allowed.');
    } catch (RuntimeException $error) {
        expectMesNovember($error->getCode()===409,'Invoice preparation keeps the precision guard.');
    }
}
$pik=['provider'=>'pik','amount'=>'100.00','correction'=>'0.00','rate'=>'10.00','gross'=>'105.00','service'=>'maintenance'];
$mes=['provider'=>'mosenergo','amount'=>'5.00','rate'=>'8.042970','gross'=>'0.00','service'=>'electricity'];
foreach (['-5.00','-6.00'] as $correction) {
    $rows=['206'=>[$pik,$mes+['correction'=>$correction]]];
    expectMesNovember(VariableExpensePartTwo::invoiceTariffProblem($rows,'2026-11')===null,
        'Zero and negative electricity charges do not block other invoice lines.');
    $invoice=VariableExpensePartTwo::pricing($rows,['maintenance'=>['item'=>'fixture']],[],'2.00','2026-11');
    expectMesNovember(count($invoice['lines'])===1 && $invoice['total']==='105.00',
        'Invoice pricing retains the other supplier line without a nonpositive MES charge.');
}
$partTwoLimit=VariableExpenseInvoiceLines::roundingLimit(['number'=>'120'],[],VariableExpenseScope::Second);
expectMesNovember($partTwoLimit==='5.00' && VariableExpenseInvoiceLines::roundingLimit([],[],VariableExpenseScope::First)==='2.00',
    'Only the November part-two default allows a five-ruble difference.');
foreach (['95.00'=>true,'105.00'=>true,'94.99'=>false,'105.01'=>false] as $total=>$allowed) {
    expectMesNovember(VariableExpenseInvoiceLines::assessRounding('100.00',$total,$partTwoLimit)['allowed']===$allowed,
        'The part-two bound is inclusive for either sign.');
}
foreach ([1033=>['125',1004,'409','6745.60','6745.53'],1053=>['158',1004,'409','13491.23','13491.08'],
    1040=>['141',1027,'406','24372.72','24373.72'],1032=>['142',1025,'414','16431.36','16432.78']]
    as $id=>[$number,$party,$office,$expected,$total]) {
    $contract=['id'=>$id,'number'=>$number,'party_id'=>$party];
    $limit=VariableExpenseInvoiceLines::roundingLimit($contract,[$office=>[]],VariableExpenseScope::Second);
    expectMesNovember($limit==='5.00' && VariableExpenseInvoiceLines::assessRounding($expected,$total,$limit)['allowed']
        && !VariableExpenseInvoiceLines::assessRounding('100.00','105.01',$limit)['allowed']
        && VariableExpenseInvoiceLines::roundingLimit($contract,[$office=>[]],VariableExpenseScope::First)==='2.00',
        'Each of the four approved contracts passes its November part-two difference without changing part one.');
}
echo "PASS November MES archive identity, invoice tariff and rounding limits\n";
