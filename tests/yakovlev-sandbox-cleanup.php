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
$partyFixture = ['Ref_Key'=>$ids['party'],'Description'=>'ПЛАНЭКС (тест ERP)',
    'ИНН'=>YakovlevTestRun::PARTY['inn'],'КПП'=>YakovlevTestRun::PARTY['kpp']]+$base;
$references = [
    'currency'=>['Ref_Key'=>Support::uuid()]+$base,
    'organization'=>['Ref_Key'=>$org,'ИНН'=>'390613939405']+$base,
    'item'=>['Ref_Key'=>$item,'Услуга'=>true]+$base,
];
$rows = [
    'party'=>$partyFixture,
    'contract'=>['Ref_Key'=>$ids['contract'],'Owner_Key'=>$ids['party'],'Организация_Key'=>$org,'Description'=>$tag]+$base,
    'invoice'=>['Ref_Key'=>$ids['invoice'],'Number'=>'TEST-INVOICE','Posted'=>false,'Комментарий'=>$tag]+$prefix+$base,
    'sale'=>['Ref_Key'=>$ids['sale'],'Number'=>'TEST-SALE','Posted'=>true,'Комментарий'=>$tag,'ВидОперации'=>'Услуги',
        'ЭтоУниверсальныйДокумент'=>false,'СчетНаОплатуПокупателю_Key'=>$ids['invoice'],
        'Услуги'=>[['Номенклатура_Key'=>$item,'СтавкаНДС'=>'НДС22','Сумма'=>1488.4,'СуммаНДС'=>268.4]]]+$prefix+$base+$amounts,
];
foreach (['party','invoice','sale'] as $slot) {
    $state['records'][$slot] = ['id'=>$ids[$slot],'run'=>$state['id'],'owned'=>true,'date'=>'2026-11-29']+YakovlevTestRun::TOTALS;
}
$state['records']['party']['name_check'] = $rows['party']['Description'];
$state['records']['party'] += YakovlevTestRun::PARTY;
$state['records']['invoice']['number'] = $rows['invoice']['Number'];
$state['records']['sale']['number'] = $rows['sale']['Number'];
$state['records']['sale']['posted'] = true;
$state['contract'] = ['id'=>$ids['contract'],'description'=>$tag];
$collections = ['Catalog_Контрагенты'=>'party','Catalog_ДоговорыКонтрагентов'=>'contract',
    'Catalog_Валюты'=>'currency','Catalog_Организации'=>'organization','Catalog_Номенклатура'=>'item',
    'Document_СчетНаОплатуПокупателю'=>'invoice','Document_РеализацияТоваровУслуг'=>'sale',
    'Document_СчетФактураВыданный'=>'upd','Document_СчетФактураВыданный_ДокументыОснования'=>'upd_basis'];
$initialRows = $rows;
$initialRun = $state;
$writes = [];
$rejectSaleDelete = false;
$failSaleRead = true;
$loseSaleDeleteReceipt = true;
$loseUpdUnpostReceipt = false;
$loseUpdDeleteReceipt = false;
$staleDeletedSale = null;
$deletedSaleReads = 0;
$unpostReads = 0;
$foreign = true;
$api = new YakovlevSandbox([], $item, PHP_INT_MAX, Support::uuid(),
    static function(string $method,string $url,array $headers,?array $body)use(&$rows,&$writes,&$loseSaleDeleteReceipt,&$foreign,&$failSaleRead,
        &$staleDeletedSale,&$deletedSaleReads,&$unpostReads,&$loseUpdUnpostReceipt,&$loseUpdDeleteReceipt,&$rejectSaleDelete,
        $collections,$ids,$base,$prefix,$amounts,$references):array {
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
            if ($id!=='') {
                $row = $rows[$kind]??$references[$kind]??null;
                return ($row['Ref_Key']??null)===$id ? [200,$row] : [404,null];
            }
            $values = match ($kind) {
                'currency' => [$references['currency']],
                'party' => isset($rows['party'])?[$rows['party']]:[],
                'upd','upd_basis' => isset($rows['upd'])?[['Ref_Key'=>$rows['upd']['Ref_Key']]]:[],
                'sale' => isset($rows['sale'])?[['Ref_Key'=>$rows['sale']['Ref_Key']]]:[],
                'contract' => isset($rows['contract'])?[['Ref_Key'=>$rows['contract']['Ref_Key']]]:[],
                'invoice' => $foreign?[['Ref_Key'=>Support::uuid()]]:(isset($rows['invoice'])?[['Ref_Key'=>$rows['invoice']['Ref_Key']]]:[]),
                default => [],
            };
            return [200,['value'=>$values]];
        }

        if ($method==='POST' && $id==='' && in_array($kind,['contract','invoice'],true)) {
            verify(!isset($rows[$kind]),'No second creation for this stage');
            $writes[] = 'CREATE:'.$kind;
            $wire = json_decode(OnecMapping::json($body),true,16,JSON_THROW_ON_ERROR);
            $rows[$kind] = $wire+$base+['Number'=>'TEST-NEW','Posted'=>false,'СуммаДокумента'=>1488.4];
            return [201,$rows[$kind]];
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
            if ($kind==='upd' && $verb==='Unpost' && $loseUpdUnpostReceipt) {
                throw new RuntimeException(YakovlevSandbox::NETWORK_TIMEOUT);
            }
            if ($verb==='Post' && $kind==='sale' && $rows['sale']['ЭтоУниверсальныйДокумент']) {
                $rows['upd'] = ['Ref_Key'=>$ids['upd'],'Number'=>'TEST-UPD','Posted'=>true,'ВидСчетаФактуры'=>'НаРеализацию',
                    'ДокументОснование'=>$ids['sale'],'ДокументОснование_Type'=>'StandardODATA.Document_РеализацияТоваровУслуг']
                    +$prefix+$base+$amounts;
            }
        } elseif ($method==='DELETE') {
            verify(in_array('If-Match: QQ==',$headers,true) && empty($rows[$kind]['Posted']),'Only unposted records can be deleted');
            if ($kind==='sale' && $rejectSaleDelete) {
                return [500,['odata.error'=>['message'=>['value'=>'Удаление отклонено тестовым провайдером.']]]];
            }
            $removed = $rows[$kind];
            unset($rows[$kind]);
            if ($kind==='upd' && $loseUpdDeleteReceipt) {
                throw new RuntimeException(YakovlevSandbox::NETWORK_TIMEOUT);
            }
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
    $legacy = $state;
    unset($legacy['records']['invoice'],$legacy['records']['sale']);
    $legacy['results']['invoice'] = ['id'=>$ids['contract'],'status'=>'Учебный договор подтверждён. Можно создать счёт.','date'=>'2026-11-29'];
    file_put_contents($file,Support::json($legacy));
    $view = $service->read();
    verify($view['records']['contract']['id']===$ids['contract'] && $view['results']['contract']['id']===$ids['contract']
        && !isset($view['results']['invoice']),'Legacy contract is displayed in its own row');
    verify(YakovlevSandboxRun::problem($view,'invoice',true)===null && YakovlevSandboxRun::problem($view,'invoice',false)!==null,
        'Before invoice creation only its create command is available');
    file_put_contents($file,Support::json($state));
    $notice = $service->clean($state['id'],$state['revision']);
    $state = $service->read();
    verify(!$writes && !isset($state['pending']) && $rows['sale']['Posted'],'Timed-out read stops before any mutation');
    verify(str_contains($notice,YakovlevSandbox::TIMEOUT_MESSAGE)
        && $state['results']['sale']['number']==='TEST-SALE','Timeout explains the failure and keeps the affected document number');
    $state = $service->apply('upd',true,$state['id'],$state['revision']);
    verify(($state['records']['upd']['number']??null)==='TEST-UPD','Native issued invoice is checked before success '.Support::json([$state['results']['upd']??null,$writes]));
    $issuedRows = $rows;
    $issueWrites = $writes;
    $loseUpdUnpostReceipt = true;
    $loseUpdDeleteReceipt = true;
    $removed = $service->apply('upd',false,$state['id'],$state['revision']);
    verify(!isset($rows['upd']) && !isset($removed['records']['upd']) && !isset($removed['upd_intent'])
        && !isset($removed['pending'])
        && $rows['sale']['Posted'] && !$rows['sale']['ЭтоУниверсальныйДокумент'],
        'Single UPD removal continues after readback and preserves the posted sale');
    verify(array_slice($writes,count($issueWrites))===['PATCH:sale','POST:upd:Unpost','DELETE:upd'],
        'Single removal sends each write just once, even when both responses are lost');

    $loseUpdUnpostReceipt = $loseUpdDeleteReceipt = false;
    $rows = $issuedRows;
    $rows['sale']['ЭтоУниверсальныйДокумент'] = false;
    $rows['upd']['Posted'] = false;
    $unposted = $state;
    $unposted['results']['upd']['status'] = 'Проведение снято. Можно продолжить удаление.';
    file_put_contents($file,Support::json($unposted));
    $writes = $issueWrites;
    $removed = $service->apply('upd',false,$unposted['id'],$unposted['revision']);
    verify(!isset($rows['upd']) && !isset($removed['records']['upd'])
        && array_slice($writes,count($issueWrites))===['DELETE:upd'],
        'An existing run with unposting already confirmed resumes from the exact deletion');
    $rows = $issuedRows;
    $writes = $issueWrites;
    file_put_contents($file,Support::json($state));
    $service->clean($state['id'],$state['revision']);
    $state = $service->read();
    verify($state['pending']['kind']==='sale' && $state['pending']['operation']==='delete'
        && YakovlevSandboxRun::canRetryDeletion($state)
        && str_contains($state['results']['sale']['status'],YakovlevSandbox::NETWORK_TIMEOUT),
        'A still-present read shows retry and retains the error while holding earlier steps');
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

    $rows['party'] = $partyFixture;
    $fresh = $service->apply('party',true,$final['id'],$final['revision']);
    verify(YakovlevSandboxRun::problem($fresh,'invoice',true)!==null,'Invoice requires a contract');
    $contract = $service->apply('contract',true,$fresh['id'],$fresh['revision']);
    verify(isset($rows['contract']) && !isset($rows['invoice']) && end($writes)==='CREATE:contract',
        'Contract action creates only the contract');
    $invoice = $service->apply('invoice',true,$contract['id'],$contract['revision']);
    verify(($invoice['records']['invoice']['basis']??null)===$rows['contract']['Ref_Key']
        && end($writes)==='CREATE:invoice','Invoice action uses the existing contract. '.($invoice['results']['invoice']['status']??''));
    verify(YakovlevSandboxRun::problem($invoice,'invoice',true)!==null
        && YakovlevSandboxRun::problem($invoice,'invoice',false)===null
        && YakovlevSandboxRun::problem($invoice,'contract',false)!==null,'Only invoice deletion is available');
    $cleanInvoice = $service->apply('invoice',false,$invoice['id'],$invoice['revision']);
    verify(!isset($rows['invoice']) && isset($rows['contract']) && end($writes)==='DELETE:invoice'
        && YakovlevSandboxRun::problem($cleanInvoice,'invoice',false)!==null,'Invoice deletion preserves the contract');
    $rows=$initialRows;
    $rows['sale']['Posted']=false;
    $trial=$initialRun;
    $trial['records']['sale']['posted']=false;
    $trial['pending']=['operation'=>'delete','kind'=>'sale','id'=>$ids['sale']];
    file_put_contents($file,Support::json($trial));
    $before=count($writes);
    try {
        $service->retryDeletion($trial['id'],$trial['revision']);
        verify(false,'A pending deletion without a confirmed read must not retry');
    } catch (RuntimeException $e) {
        verify($e->getCode()===409 && count($writes)===$before,'A missing proof blocks writes');
    }
    $service->reconcile($trial['id'],$trial['revision']);
    $ready=$service->read();
    verify(YakovlevSandboxRun::canRetryDeletion($ready) && count($writes)===$before
        && $ready['results']['sale']['date']===$trial['records']['sale']['date'],
        'A read confirms the original realization is still present and preserves its date');
    $rejectSaleDelete=true;
    $notice=$service->retryDeletion($ready['id'],$ready['revision']);
    $denied=$service->read();
    verify(str_starts_with($notice,'Очистка приостановлена') && count($writes)===$before+1
        && end($writes)==='DELETE:sale' && YakovlevSandboxRun::canRetryDeletion($denied)
        && $denied['pending']['failure_code']==='ONEC_SANDBOX_DELETE_HTTP_500'
        && $denied['pending']['provider_error']['messages']===['Удаление отклонено тестовым провайдером.'],
        'A failed retry targets only this sale and retains provider evidence');
    $rejectSaleDelete=false;
    $notice=$service->retryDeletion($denied['id'],$denied['revision']);
    $removed=$service->read();
    verify(str_contains($notice,'Удаление подтверждено') && !isset($removed['records']['sale'],$removed['pending'])
        && count($writes)===$before+2 && end($writes)==='DELETE:sale' && isset($rows['invoice'],$rows['party']),
        'A successful retry unblocks the remaining steps without removing other records');

    file_put_contents($file,Support::json($ready));
    $notice=$service->retryDeletion($ready['id'],$ready['revision']);
    verify(str_contains($notice,'Удаление подтверждено') && count($writes)===$before+2,
        'If the former delete took effect, retry confirms absence without a second write');

    $rows=$initialRows;
    file_put_contents($file,Support::json($ready));
    $service->retryDeletion($ready['id'],$ready['revision']);
    verify(!YakovlevSandboxRun::canRetryDeletion($service->read()) && count($writes)===$before+2,
        'A record that has been posted again cannot be deleted by the retry');
    echo "Sandbox native UPD and cleanup commands OK\n";
} finally {
    foreach ([$file,$file.'.tmp',$file.'.lock'] as $path) if (is_file($path)) unlink($path);
    if ($createdDirectory) rmdir($directory);
}
