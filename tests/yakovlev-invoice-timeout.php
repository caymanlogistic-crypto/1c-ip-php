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
$profile=['username'=>'local-test','password'=>'local-test'];
// Mirrors the invoice-only admission. No network request can leave this test.
$expense=new YakovlevSandbox($profile,'',0,production:true,closing:['invoice'=>$key]);
$demo=new YakovlevSandbox($profile,'',0);
$sale=new YakovlevSandbox($profile,'',0,production:true,closing:['sale'=>$saleKey]);

expectOnecTimeout('Expense invoice creation',90,fn()=>$expense->create('invoice',['Ref_Key'=>$key]));
expectOnecTimeout('Expense invoice posting',90,fn()=>$expense->setReferenceInvoicePosted($key,true));
expectOnecTimeout('Expense invoice unposting',90,fn()=>$expense->setReferenceInvoicePosted($key,false));
expectOnecTimeout('Expense invoice verification',90,fn()=>$expense->get('invoice',$key));
expectOnecTimeout('Expense invoice deletion',24,fn()=>$expense->delete('invoice',$key,'TEST'));
expectOnecTimeout('Demo invoice creation',24,fn()=>$demo->create('invoice',['Ref_Key'=>$key]));
expectOnecTimeout('Sale creation',24,fn()=>$sale->create('sale',['Ref_Key'=>$saleKey]));

echo "1C request timeouts OK\n";
