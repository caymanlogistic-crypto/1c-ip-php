<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevSandbox,YakovlevSandboxRun,YakovlevTestRun};

function verify(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$state = YakovlevTestRun::start();
$ids = array_combine(['party','contract','invoice','sale','upd'],array_map(static fn()=>Support::uuid(),range(1,5)));
$item = Support::uuid();
$org = OnecMapping::ORGANIZATION;
$tag = 'Тест ERP '.$state['id'];
$prefix = ['Организация_Key'=>$org,'Контрагент_Key'=>$ids['party'],'ДоговорКонтрагента_Key'=>$ids['contract']];
$amounts = ['СуммаДокумента'=>1488.40,'СуммаНДСДокумента'=>268.40];
$base = ['DataVersion'=>'QQ==','DeletionMark'=>false,'Date'=>'2026-11-29T00:00:00'];
$rows = [
    'party'=>['Ref_Key'=>$ids['party'],'Description'=>'ПЛАНЭКС (тест ERP)']+$base,
    'contract'=>['Ref_Key'=>$ids['contract'],'Owner_Key'=>$ids['party'],'Description'=>$tag]+$base,
    'invoice'=>['Ref_Key'=>$ids['invoice'],'Number'=>'TEST-INVOICE','Posted'=>false,'Комментарий'=>$tag]+$prefix+$base,
    'sale'=>['Ref_Key'=>$ids['sale'],'Number'=>'TEST-SALE','Posted'=>true,'Комментарий'=>$tag,'ВидОперации'=>'Услуги',
        'ЭтоУниверсальныйДокумент'=>false,'СчетНаОплатуПокупателю_Key'=>$ids['invoice'],
        'Услуги'=>[['Номенклатура_Key'=>$item,'СтавкаНДС'=>'НДС22','Сумма'=>1488.4,'СуммаНДС'=>268.4]]]+$prefix+$base+$amounts,
];
foreach (['party','invoice','sale'] as $slot) {
    $state['records'][$slot] = ['id'=>$ids[$slot],'run'=>$state['id'],'owned'=>true,'date'=>'2026-11-29']+YakovlevTestRun::TOTALS;
}
$state['records']['party']['name_check'] = $rows['party']['Description'];
$state['records']['invoice']['number'] = $rows['invoice']['Number'];
$state['records']['sale']['number'] = $rows['sale']['Number'];
$state['records']['sale']['posted'] = true;
$state['contract'] = ['id'=>$ids['contract'],'description'=>$tag];
$collections = ['Catalog_Контрагенты'=>'party','Catalog_ДоговорыКонтрагентов'=>'contract',
    'Document_СчетНаОплатуПокупателю'=>'invoice','Document_РеализацияТоваровУслуг'=>'sale',
    'Document_СчетФактураВыданный'=>'upd','Document_СчетФактураВыданный_ДокументыОснования'=>'upd_basis'];
$writes = [];
$failSaleRead = true;
$loseSaleDeleteReceipt = true;
$staleDeletedSale = null;
$deletedSaleReads = 0;
$unpostReads = 0;
$foreign = true;
$api = new YakovlevSandbox([], $item, PHP_INT_MAX, Support::uuid(),
    static function(string $method,string $url,array $headers,?array $body)use(&$rows,&$writes,&$loseSaleDeleteReceipt,&$foreign,&$failSaleRead,
        &$staleDeletedSale,&$deletedSaleReads,&$unpostReads,
        $collections,$ids,$base,$prefix,$amounts):array {
        verify(str_starts_with($url,YakovlevSandbox::BASE),'The transport is pinned to the demo publication');
        $rest = rawurldecode(substr(explode('?',$url,2)[0],strlen(YakovlevSandbox::BASE)));
        verify((bool)preg_match("~^([^(/]+)(?:\(guid'([a-f0-9-]+)'\))?(?:/(Post|Unpost))?$~u",$rest,$parts),'Expected provider URL');
        $kind = $collections[$parts[1]];
        $id = $parts[2]??'';
        $verb = $parts[3]??'';
        if ($method==='GET') {
            if ($kind==='sale' && $id===$ids['sale'] && $failSaleRead) {
                $failSaleRead = false;
                throw new RuntimeException(YakovlevSandbox::NETWORK_TIMEOUT);
            }
            if ($kind==='sale' && $id===$ids['sale'] && $unpostReads>0) {
                $unpostReads--;
                return [200,array_replace($rows['sale'],['Posted'=>true])];
            }
            if ($kind==='sale' && $id===$ids['sale'] && $deletedSaleReads>0) {
                $deletedSaleReads--;
                return [200,$staleDeletedSale];
            }
            if ($id!=='') return (($rows[$kind]['Ref_Key']??null)===$id)?[200,$rows[$kind]]:[404,null];
            $values = match ($kind) {
                'upd','upd_basis' => isset($rows['upd'])?[['Ref_Key'=>$rows['upd']['Ref_Key']]]:[],
                'sale' => isset($rows['sale'])?[['Ref_Key'=>$rows['sale']['Ref_Key']]]:[],
                'contract' => isset($rows['contract'])?[['Ref_Key'=>$rows['contract']['Ref_Key']]]:[],
                'invoice' => $foreign?[['Ref_Key'=>Support::uuid()]]:(isset($rows['invoice'])?[['Ref_Key'=>$rows['invoice']['Ref_Key']]]:[]),
                default => [],
            };
            return [200,['value'=>$values]];
        }

        verify(($rows[$kind]['Ref_Key']??null)===$id,'Writes target an exact current record');
        $writes[] = $method.':'.$kind.($verb!==''?':'.$verb:'');
        if ($method==='PATCH') {
            verify(in_array('If-Match: QQ==',$headers,true) && array_keys($body)===['ЭтоУниверсальныйДокумент'],'Version-fenced flag change');
            $rows['sale'] = array_replace($rows['sale'],$body);
        } elseif ($method==='POST') {
            $rows[$kind]['Posted'] = $verb==='Post';
            if ($kind==='sale' && $verb==='Unpost') {
                $unpostReads = 2;
                throw new RuntimeException(YakovlevSandbox::NETWORK_TIMEOUT);
            }
            if ($verb==='Post' && $kind==='sale' && $rows['sale']['ЭтоУниверсальныйДокумент']) {
                $rows['upd'] = ['Ref_Key'=>$ids['upd'],'Number'=>'TEST-UPD','Posted'=>true,'ВидСчетаФактуры'=>'НаРеализацию',
                    'ДокументОснование'=>$ids['sale'],'ДокументОснование_Type'=>'StandardODATA.Document_РеализацияТоваровУслуг']
                    +$prefix+$base+$amounts;
            }
        } elseif ($method==='DELETE') {
            verify(in_array('If-Match: QQ==',$headers,true) && empty($rows[$kind]['Posted']),'Only unposted records can be deleted');
            $removed = $rows[$kind];
            unset($rows[$kind]);
            if ($kind==='sale' && $loseSaleDeleteReceipt) {
                $loseSaleDeleteReceipt = false;
                $staleDeletedSale = $removed;
                $deletedSaleReads = 2;
                throw new RuntimeException(YakovlevSandbox::NETWORK_TIMEOUT);
            }
        }
        return [204,null];
    }
);
$actor = random_int(100000000,900000000);
$file = APP_ROOT.'/private/integrations/yakovlev-sandbox-'.$actor.'.json';
$directory = dirname($file);
$createdDirectory = !is_dir($directory);
if ($createdDirectory) verify(mkdir($directory,0700),'Create test directory');
verify(!file_exists($file) && !file_exists($file.'.lock'),'Use an independent run file');
$service = new YakovlevSandboxRun($api,$actor);
try {
    file_put_contents($file,Support::json($state));
    $notice = $service->clean($state['id'],$state['revision']);
    $state = $service->read();
    verify(!$writes && !isset($state['pending']) && $rows['sale']['Posted'],'Timed-out read stops before any mutation');
    verify(str_contains($notice,YakovlevSandbox::TIMEOUT_MESSAGE)
        && $state['results']['sale']['number']==='TEST-SALE','Timeout explains the failure and keeps the affected document number');
    $state = $service->apply('upd',true,$state['id'],$state['revision']);
    verify(($state['records']['upd']['number']??null)==='TEST-UPD','Native issued invoice is checked before success '.Support::json([$state['results']['upd']??null,$writes]));
    $service->clean($state['id'],$state['revision']);
    $state = $service->read();
    verify($state['pending']['kind']==='sale' && $state['pending']['operation']==='delete'
        && $state['results']['sale']['status']===YakovlevSandboxRun::UNCONFIRMED,'An unconfirmed DELETE holds the remainder');
    verify($writes===['PATCH:sale','POST:sale:Post','PATCH:sale','POST:upd:Unpost','DELETE:upd','POST:sale:Unpost','DELETE:sale'],
        'The delayed unpost is confirmed automatically before deletion, without replaying it');

    $service->reconcile($state['id'],$state['revision']);
    $state = $service->read();
    verify(!isset($state['records']['sale']) && !isset($state['pending']),'Exact-ID read reconciles deletion without replay');
    $service->clean($state['id'],$state['revision']);
    $state = $service->read();
    verify(!isset($rows['invoice']) && isset($rows['contract'],$rows['party']),'An external contract dependency stops deletion');
    $foreign = false;
    $service->clean($state['id'],$state['revision']);
    $final = $service->read();
    verify(!$rows && !$final['records'] && $final['id']!==$state['id'],'Verified cleanup enables a new run');
    verify(array_slice($writes,-3)===['DELETE:invoice','DELETE:contract','DELETE:party'],'No replay and party comes last');
    $reused = ['records'=>['party'=>['owned'=>false]]];
    verify(YakovlevSandboxRun::cleanupOrder($reused)===[],'Never delete a reused counterparty');
    echo "Sandbox native UPD and cleanup commands OK\n";
} finally {
    foreach ([$file,$file.'.tmp',$file.'.lock'] as $path) if (is_file($path)) unlink($path);
    if ($createdDirectory) rmdir($directory);
}
