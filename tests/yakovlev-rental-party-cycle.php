<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{Support,YakovlevSandbox,YakovlevSandboxRun,YakovlevTestRun};

function verify(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$reference = ['rent'=>[]];
$run = YakovlevTestRun::start()+['reference'=>$reference];
$existingId = Support::uuid();
$run['records']['party'] = ['id'=>$existingId,'run'=>$run['id'],'status'=>'Найдена по ИНН и КПП','owned'=>false]+YakovlevTestRun::PARTY;
$withContract = $run+['contract'=>['id'=>Support::uuid(),'description'=>'Демонстрационная аренда','owned'=>true]];
verify(YakovlevSandboxRun::problem($withContract,'party',false)!==null,'No detach while a contract is linked');

$newCard = null;
$foreignSale = true;
$accesses = 0;
$deleted = [];
$client = new YakovlevSandbox([],Support::uuid(),1,Support::uuid(),
    static function(string $method,string $url,array $headers,?array $body) use (&$newCard,&$foreignSale,&$accesses,&$deleted,$existingId,$run): array {
        $accesses++;
        verify(str_starts_with($url,YakovlevSandbox::BASE),'Confine changes to demo OData');
        $path = rawurldecode(parse_url($url,PHP_URL_PATH));
        if ($method==='POST') {
            verify($newCard===null && $body['Ref_Key']!==$existingId,'A new UUID is allocated for this run');
            verify($body['ИНН']===YakovlevTestRun::PARTY['inn'] && $body['КПП']===YakovlevTestRun::PARTY['kpp']
                && str_contains($body['Description'],$run['id']),'Keep matching legal identifiers and mark the card');
            $newCard = $body+['DataVersion'=>'QQ==','DeletionMark'=>false];
            return [201,$newCard];
        }
        if ($method==='DELETE') {
            verify($newCard && str_contains($path,$newCard['Ref_Key']) && !str_contains($path,$existingId),
                'Only delete the card created by this run');
            verify(in_array('If-Match: QQ==',$headers,true),'Deletion checks the current provider version');
            $deleted[] = $newCard['Ref_Key'];
            $newCard = null;
            return [204,null];
        }
        if (str_contains($path,'Catalog_Контрагенты')) {
            verify(str_contains($path,'(guid') && !str_contains($path,$existingId),'Never search by INN or modify the earlier card');
            return $newCard && str_contains($path,$newCard['Ref_Key']) ? [200,$newCard] : [404,null];
        }
        if ($foreignSale && str_contains($path,'Document_РеализацияТоваровУслуг')) {
            return [200,['value'=>[['Ref_Key'=>Support::uuid()]]]];
        }
        return [200,['value'=>[]]];
    },reference:$reference);

$file = tempnam(sys_get_temp_dir(),'yakovlev-party-cycle-');
$service = new YakovlevSandboxRun($client,1);
(new ReflectionProperty($service,'file'))->setValue($service,$file);
try {
    file_put_contents($file,Support::json($run));
    $run = $service->apply('party',false,$run['id'],$run['revision']);
    verify($accesses===0 && !isset($run['records']['party']),'Old link is removed without a provider command');
    $run = $service->apply('party',true,$run['id'],$run['revision']);
    $ownId = $run['records']['party']['id'];
    verify($run['records']['party']['owned'] && $ownId!==$existingId,'Use the disposable card');
    verify(YakovlevSandboxRun::problem($run,'party',true)!==null,'No duplicate card on repeated create');

    $run = $service->apply('party',false,$run['id'],$run['revision']);
    verify(!$deleted && str_contains($run['results']['party']['status'],'ONEC_SANDBOX_FOREIGN_DEPENDENCY'),
        'Prevent removal when an unrelated realization references the card');
    $foreignSale = false;
    $run = $service->apply('party',false,$run['id'],$run['revision']);
    verify($deleted===[$ownId] && !$run['records'],'Remove the owned card and enable a fresh cycle');
} finally {
    unlink($file);
    unlink($file.'.lock');
}
echo "Yakovlev rental party cycle OK\n";
