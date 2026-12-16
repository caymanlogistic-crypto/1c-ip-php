<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{Details,MesClient,Registry,Support};
use Modules\Rental\{VariableExpensePartTwo,VariableExpensePrimary};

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

try {
    VariableExpensePartTwo::pricing(['206'=>[['provider'=>'mosenergo','amount'=>'381.01','correction'=>'0.00',
        'rate'=>'8.042970','gross'=>'400.06','service'=>'electricity']]],[],[],'2.00');
    throw new RuntimeException('A price incompatible with the current 1C format was allowed.');
} catch (RuntimeException $error) {
    expectMesNovember($error->getCode()===409 && str_contains($error->getMessage(),'8,04297'),
        'Invoice preparation explains the price precision while preserving the original source.');
}
$pik=['provider'=>'pik','amount'=>'100.00','correction'=>'0.00','rate'=>'10.00','gross'=>'105.00','service'=>'maintenance'];
$mes=['provider'=>'mosenergo','amount'=>'5.00','rate'=>'8.042970','gross'=>'0.00','service'=>'electricity'];
foreach (['-5.00','-6.00'] as $correction) {
    $rows=['206'=>[$pik,$mes+['correction'=>$correction]]];
    expectMesNovember(VariableExpensePartTwo::invoiceTariffProblem($rows)===null,
        'Zero and negative electricity charges do not block other invoice lines.');
    $invoice=VariableExpensePartTwo::pricing($rows,['maintenance'=>['item'=>'fixture']],[],'2.00');
    expectMesNovember(count($invoice['lines'])===1 && $invoice['total']==='105.00',
        'Invoice pricing retains the other supplier line without a nonpositive MES charge.');
}
echo "PASS November MES archive identity and five-place source tariff\n";
