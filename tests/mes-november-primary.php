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
foreach (['2295,621'=>'18463,61','7173,36'=>'57695,12','6108,938'=>'49134,01'] as $quantity=>$amount) {
    $result=$rows->invoke(null,"$quantity 8,04297 $amount 0",6)[0];
    expectMesNovember($result['rate']==='8.042970' && $result['amount']===str_replace(',','.',$amount),
        'November tariff and supplier amount retain their source precision.');
}
try {
    $rows->invoke(null,'6108,938 8,04297 49134,00 0',6);
    throw new RuntimeException('An incorrect source amount was accepted.');
} catch (RuntimeException $error) {
    expectMesNovember($error->getCode()===422,'The original total still needs to match to kopecks.');
}

$templates=['electricity'=>['item'=>'fixture']];
$electricity=['provider'=>'mosenergo','amount'=>'381.01','correction'=>'0.00','quantity'=>'47.372',
    'rate'=>'8.042970','gross'=>'400.06','service'=>'electricity'];
$november=['206'=>[$electricity]];
$invoice=VariableExpensePartTwo::pricing($november,$templates,[],'0.00','2026-11');
expectMesNovember($invoice['lines'][0]['tariff']==='8.05' && $invoice['lines'][0]['quantity']==='47.330'
    && $invoice['total']==='400.06' && $invoice['rounding']['allowed']
    && VariableExpensePartTwo::invoiceTariffProblem($november,'2026-11')===null,
    'The approved invoice price uses allocated net and leaves the supplier tariff and physical quantity intact.');
$withDifference=['206'=>[array_replace($electricity,['gross'=>'400.07'])]];
expectMesNovember(!VariableExpensePartTwo::pricing($withDifference,$templates,[],'0.00','2026-11')['rounding']['allowed']
    && VariableExpensePartTwo::pricing($withDifference,$templates,[],'2.00','2026-11')['rounding']['allowed'],
    'The same difference keeps the exact-match contract blocked and passes the general tolerance.');
foreach (['2026-12'=>$electricity,'2026-11'=>array_replace($electricity,['rate'=>'8.042960'])] as $month=>$row) {
    $unsupported=['206'=>[$row]];
    expectMesNovember(VariableExpensePartTwo::invoiceTariffProblem($unsupported,$month)!==null,
        'The precision guard still applies outside the approved source tariff and month.');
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
