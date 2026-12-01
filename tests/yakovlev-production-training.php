<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevDiadocApi,YakovlevRentalExample,
    YakovlevSandbox as Client,YakovlevSandboxRun as Run,YakovlevTestRun};

function need(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejected(callable $operation,string $reason): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        need($error->getMessage()===$reason,'Unexpected refusal: '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected '.$reason);
}

$bank=['name'=>'Тестовый банк','bik'=>'123456789','account'=>str_repeat('1',20),'correspondent'=>str_repeat('2',20)];
$reference=['contract_number'=>'Т-405-WEB-01','contract_date'=>'2026-10-01','rent'=>[
    'office'=>'405','period'=>'2026-10-01','gross'=>'500000.00','item_code'=>'00-00000060',
    'seller'=>['inn'=>'390613939405','phone'=>'+7 000 000-00-01','okpo'=>'1234567890','bank'=>$bank],
    'buyer'=>YakovlevTestRun::PARTY+['edo'=>YakovlevDiadocApi::BUYER_EDO,'bank'=>$bank],
]];
$settings=['scope'=>'yakovlev-production-planex-training','base'=>Client::PRODUCTION_BASE,'profile'=>'fixture','actor'=>12];
$read=['scope'=>'yakovlev-get-only','profile'=>'fixture','organization'=>OnecMapping::ORGANIZATION];
need(Client::assertProductionCase($settings,$read,$reference)==='fixture','Keep existing deployments working without an override');
$settings['training_profile']='fixture-planex-training';
need(Client::assertProductionCase($settings,$read,$reference)==='fixture-planex-training','Use the dedicated profile for the guarded training run');
need(Client::assertProductionCase($settings+['accountant_actor'=>13],$read,$reference)==='fixture-planex-training',
    'Allow a separate designated accountant on the same production profile');
foreach ([null,0,12,'13'] as $value) {
    rejected(fn()=>Client::assertProductionCase($settings+['accountant_actor'=>$value],$read,$reference),
        'ONEC_YAKOVLEV_PRODUCTION_CONFIG');
}
$accountant=['id'=>'13','role'=>'accountant'];
$productionAccountant=new Client([],Support::uuid(),12,production:true,trainingAccountant:13);
$demoAccountant=new Client([],Support::uuid(),12,trainingAccountant:13);
need($productionAccountant->isTrainingAccountant($accountant),'Allow the named accountant to use the production run');
need(!$demoAccountant->isTrainingAccountant($accountant),'Do not grant write access to the demo base');
need(!$productionAccountant->isTrainingAccountant(['id'=>14,'role'=>'accountant']),'Other accountants remain read-only');
need(!$productionAccountant->isTrainingAccountant(['id'=>13,'role'=>'manager']),'Require the accountant role');
need(!$productionAccountant->isTrainingAccountant(null),'Require a signed-in user');
foreach (['base'=>Client::BASE,'actor'=>0,'profile'=>'alien','training_profile'=>'../other'] as $key=>$value) {
    rejected(fn()=>Client::assertProductionCase(array_replace($settings,[$key=>$value]),$read,$reference),'ONEC_YAKOVLEV_PRODUCTION_CONFIG');
}
foreach ([null,'',12] as $value) {
    rejected(fn()=>Client::assertProductionCase(array_replace($settings,['training_profile'=>$value]),$read,$reference),
        'ONEC_YAKOVLEV_PRODUCTION_CONFIG');
}
$foreign=$reference;
$foreign['rent']['buyer']['inn']='1234567890';
rejected(fn()=>Client::assertProductionCase($settings,$read,$foreign),'ONEC_YAKOVLEV_PRODUCTION_CONFIG');

$run=YakovlevTestRun::start()+['reference'=>$reference];
$file=tempnam(sys_get_temp_dir(),'yakovlev-production-planex-');
$item=Support::uuid();
$foreignId=Support::uuid();
$exists=true;
$writes=0;
$client=new Client([], $item,12,Support::uuid(),
    static function(string $method,string $url,array $headers,?array $body) use (&$exists,&$writes,$foreignId,$item): array {
        need(str_starts_with($url,Client::PRODUCTION_BASE),'Use only the fixed production endpoint');
        if ($method==='POST') {
            $writes++;
            need($body['ИНН']===YakovlevTestRun::PARTY['inn'] && $body['Ref_Key']!==$foreignId
                && str_contains($body['Description'],'тест ERP'),'Create only the marked Planex card');
            return [201,$body];
        }
        need($method==='GET','No other operation during preflight');
        if (str_contains(rawurldecode($url),'Catalog_Номенклатура')) {
            need(str_contains($url,$item),'Use the verified production service GUID');
            return [200,['Ref_Key'=>$item,'Code'=>'00-00000060','Услуга'=>true,'IsFolder'=>false,'DeletionMark'=>false,'DataVersion'=>'QQ==']];
        }
        if (!str_contains($url,'(guid')) return [200,['value'=>$exists?[['Ref_Key'=>$foreignId]]:[]]];
        return [404,null];
    },reference:$reference,production:true);
$service=new Run($client,12);
$property=new ReflectionProperty($service,'file');
need(str_contains($property->getValue($service),'-production-planex.json'),'Keep production state isolated');
$property->setValue($service,$file);
try {
    file_put_contents($file,Support::json($run));
    $blocked=$service->apply('party',true,$run['id'],$run['revision']);
    need($writes===0 && str_contains($blocked['results']['party']['status'],'ONEC_YAKOVLEV_PRODUCTION_PARTY_EXISTS'),
        'Do not duplicate an existing production INN');
    $reference['lines']=[['code'=>'00-00000060','quantity'=>'1','price'=>'476190.48','description'=>'Аренда {договор}']];
    need(YakovlevRentalExample::invoiceRows($client,$reference)[0]['item']['key']===$item,'Resolve the verified fixed service');
    $constructor = new ReflectionClass(YakovlevDiadocApi::class);
    $api=$constructor->newInstanceWithoutConstructor();
    $constructor->getProperty('draftOnly')->setValue($api,true);
    foreach (['invite','revoke','status'] as $action) {
        rejected(fn()=>$api->apply($action),'Для боевого учебного прогона доступны только действия с черновиком.');
    }
} finally {
    unlink($file);
    unlink($file.'.lock');
}
echo "Yakovlev production training guards OK\n";
