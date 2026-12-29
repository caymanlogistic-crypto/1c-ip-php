<?php
declare(strict_types=1);

namespace Modules\Integrations;

require dirname(__DIR__).'/app/bootstrap.php';

final class CapturedOnecTimeout extends \RuntimeException
{
    public function __construct(public readonly int $connect, public readonly int $request)
    {
        parent::__construct('Captured cURL options before sending.');
    }
}

function curl_setopt_array(\CurlHandle $handle, array $options): never
{
    throw new CapturedOnecTimeout($options[CURLOPT_CONNECTTIMEOUT],$options[CURLOPT_TIMEOUT]);
}

function expectOnecTimeout(string $step, int $seconds, \Closure $operation): void
{
    try {
        $operation();
    } catch (CapturedOnecTimeout $options) {
        if ($options->connect===4 && $options->request===$seconds) return;
        throw new \RuntimeException($step.': got '.$options->connect.'/'.$options->request.' seconds, expected 4/'.$seconds);
    }
    throw new \RuntimeException($step.': cURL options were not captured.');
}

$key=Support::uuid();
$saleKey=Support::uuid();
$updKey=Support::uuid();
$profile=['username'=>'local-test','password'=>'local-test'];
// Each client uses its own admitted document keys. No network request can leave this test.
$expense=new YakovlevSandbox($profile,'',0,production:true,closing:['invoice'=>$key],variableExpense:true);
$expenseUpd=new YakovlevSandbox($profile,'',0,reference:[],production:true,
    closing:['sale'=>$saleKey,'upd'=>$updKey],variableExpense:true);
$demo=new YakovlevSandbox($profile,'',0);
$rentUpd=new YakovlevSandbox($profile,'',0,reference:[],production:true,
    closing:['sale'=>$saleKey,'upd'=>$updKey]);
$issuedBody=[
    'Ref_Key'=>$updKey,'ВидСчетаФактуры'=>'НаРеализацию','Организация_Key'=>OnecMapping::ORGANIZATION,
    'ДокументОснование'=>$saleKey,'ДокументОснование_Type'=>'StandardODATA.Document_РеализацияТоваровУслуг',
];

expectOnecTimeout('Expense invoice creation',120,fn()=>$expense->create('invoice',['Ref_Key'=>$key]));
expectOnecTimeout('Expense invoice posting',120,fn()=>$expense->setReferenceInvoicePosted($key,true));
expectOnecTimeout('Expense invoice unposting',120,fn()=>$expense->setReferenceInvoicePosted($key,false));
expectOnecTimeout('Expense invoice verification',90,fn()=>$expense->get('invoice',$key));
expectOnecTimeout('Expense invoice deletion',120,fn()=>$expense->delete('invoice',$key,'TEST'));
expectOnecTimeout('Expense sale creation',120,fn()=>$expenseUpd->create('sale',['Ref_Key'=>$saleKey]));
expectOnecTimeout('Expense sale posting',120,fn()=>$expenseUpd->setSalePosted($saleKey,true));
expectOnecTimeout('Expense sale flag',120,fn()=>$expenseUpd->setUniversal($saleKey,'TEST',true));
expectOnecTimeout('Expense sale flag removal',120,fn()=>$expenseUpd->setUniversal($saleKey,'TEST',false));
expectOnecTimeout('Expense sale deletion',120,fn()=>$expenseUpd->delete('sale',$saleKey,'TEST'));
expectOnecTimeout('Expense UPD creation',120,fn()=>$expenseUpd->create('upd',$issuedBody));
expectOnecTimeout('Expense UPD posting',120,fn()=>$expenseUpd->postReferenceIssued($updKey));
expectOnecTimeout('Expense UPD unposting',120,fn()=>$expenseUpd->unpostIssued($updKey));
expectOnecTimeout('Expense UPD deletion',120,fn()=>$expenseUpd->delete('upd',$updKey,'TEST'));
expectOnecTimeout('Demo invoice creation',24,fn()=>$demo->create('invoice',['Ref_Key'=>$key]));
expectOnecTimeout('Rent sale creation',60,fn()=>$rentUpd->create('sale',['Ref_Key'=>$saleKey]));
expectOnecTimeout('Rent sale posting',60,fn()=>$rentUpd->setSalePosted($saleKey,true));
expectOnecTimeout('Rent sale flag setup',60,fn()=>$rentUpd->setUniversal($saleKey,'TEST',true));
expectOnecTimeout('Rent sale flag removal',60,fn()=>$rentUpd->setUniversal($saleKey,'TEST',false));
expectOnecTimeout('Rent sale unposting',60,fn()=>$rentUpd->setSalePosted($saleKey,false));
expectOnecTimeout('Rent sale deletion',60,fn()=>$rentUpd->delete('sale',$saleKey,'TEST'));
expectOnecTimeout('Rent UPD creation',60,fn()=>$rentUpd->create('upd',$issuedBody));
expectOnecTimeout('Rent UPD posting',60,fn()=>$rentUpd->postReferenceIssued($updKey));
expectOnecTimeout('Rent UPD unposting',60,fn()=>$rentUpd->unpostIssued($updKey));
expectOnecTimeout('Rent UPD deletion',60,fn()=>$rentUpd->delete('upd',$updKey,'TEST'));
expectOnecTimeout('Rent sale verification',90,fn()=>$rentUpd->get('sale',$saleKey));
expectOnecTimeout('Rent UPD verification',90,fn()=>$rentUpd->get('upd',$updKey));

echo "1C request timeouts OK\n";
