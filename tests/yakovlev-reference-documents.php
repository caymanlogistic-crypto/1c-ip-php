<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{
    OnecMapping,Support,YakovlevReferenceDocuments,YakovlevRentalExample,YakovlevSandbox,
    YakovlevSandboxRun,YakovlevSandboxSale,YakovlevSandboxUpd,YakovlevTestRun
};

function verify(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$run = YakovlevTestRun::start();
$ids = array_combine(['party','contract','invoice','item','sale','upd','currency'],
    array_map(static fn(): string=>Support::uuid(),range(1,7)));
$data = [
    'contract_number'=>'Т-ДЕМО-301','contract_date'=>'2026-11-01',
    'lines'=>[
        ['code'=>'ТЕСТ1','description'=>'Учебное отопление по договору {договор}','quantity'=>'0.469','price'=>'3374.46','unit'=>'0000'],
        ['code'=>'ТЕСТ1','description'=>'Учебная услуга по договору {договор}','quantity'=>'1.005','price'=>'100.05','unit'=>'796'],
    ],
];
$run['reference'] = $data;
$run['contract'] = ['id'=>$ids['contract'],'description'=>YakovlevRentalExample::contractName($data),'owned'=>true];
$run['records']['party'] = ['id'=>$ids['party'],'owned'=>false];
$invoice = [
    'Ref_Key'=>$ids['invoice'],'Организация_Key'=>OnecMapping::ORGANIZATION,'Контрагент_Key'=>$ids['party'],
    'ДоговорКонтрагента_Key'=>$ids['contract'],'ВалютаДокумента_Key'=>$ids['currency'],
    'Комментарий'=>'Тест ERP '.$run['id'],'Number'=>'АЯИП-000456','Posted'=>false,'DeletionMark'=>false,
    'Date'=>'2026-11-29T00:00:00','СуммаВключаетНДС'=>false,
    'Товары'=>[
        ['Номенклатура'=>$ids['item'],'Содержание'=>'Учебное отопление по договору '.YakovlevRentalExample::contractCaption($data),
            'Количество'=>0.469,'Цена'=>3374.46,'Сумма'=>1582.62,'СуммаНДС'=>79.13,'СтавкаНДС'=>'НДС5'],
        ['Номенклатура'=>$ids['item'],'Содержание'=>'Учебная услуга по договору '.YakovlevRentalExample::contractCaption($data),
            'Количество'=>1.005,'Цена'=>100.05,'Сумма'=>100.55,'СуммаНДС'=>5.03,'СтавкаНДС'=>'НДС5'],
    ],
];
$lines = YakovlevRentalExample::lines($invoice['Товары'],array_column($data['lines'],'unit'));
$totals = YakovlevRentalExample::totals($lines);
verify($totals===['net'=>'1683.17','vat'=>'84.16','gross'=>'1767.33'],'5% is rounded on each line');
$invoice['СуммаДокумента'] = (float)$totals['gross'];
$run['records']['invoice'] = [
    'id'=>$ids['invoice'],'run'=>$run['id'],'number'=>$invoice['Number'],'posted'=>false,'owned'=>true,
    'date'=>'2026-11-29','lines'=>$lines,
] + $totals;
$run['reference_item_keys'] = [$ids['item'],$ids['item']];
$run['pending'] = ['operation'=>'post','kind'=>'invoice','id'=>$ids['invoice']];
$api = new YakovlevSandbox([], $ids['item'], 1, Support::uuid(),
    static function(string $method,string $url) use (&$invoice): array {
        verify($method==='GET' && str_starts_with($url,YakovlevSandbox::BASE),'A delayed confirmation uses only a demo read');
        verify(str_contains($url,$invoice['Ref_Key']),'Read the exact original invoice');
        return [200,$invoice];
    },reference:$data);
$stateFile = tempnam(sys_get_temp_dir(),'yakovlev-reference-');
$service = new YakovlevSandboxRun($api,1);
(new ReflectionProperty($service,'file'))->setValue($service,$stateFile);
try {
    $ready = YakovlevTestRun::start();
    $ready['records']['party'] = $run['records']['party'];
    file_put_contents($stateFile,Support::json($ready));
    $adopted = $service->read();
    verify($adopted['reference']===$data && $adopted['records']===$ready['records']
        && $adopted['id']===$ready['id'] && $adopted['revision']===$ready['revision']+1,
        'Enable the reference before the contract while retaining the existing demo party');
    verify($service->read()['revision']===$adopted['revision'],'Reading again does not change the revision');
    $invoice['Posted'] = true;
    file_put_contents($stateFile,Support::json($run));
    $service->reconcile($run['id'],$run['revision']);
    $run = $service->read();
    verify(!isset($run['pending']) && $run['records']['invoice']['posted'],'An already posted invoice is confirmed without reposting');
    verify(YakovlevSandboxRun::problem($run,'invoice',true)!==null,'A posted invoice cannot be created again');
} finally {
    unlink($stateFile);
    unlink($stateFile.'.lock');
}

$row = ['Номенклатура_Key'=>$ids['item'],'Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы'];
foreach (['СчетДоходов_Key','СчетРасходов_Key','Субконто','СчетУчетаНДСПоРеализации_Key'] as $field) $row[$field] = Support::uuid();
$sample = [
    'Организация_Key'=>OnecMapping::ORGANIZATION,'ВалютаДокумента_Key'=>$ids['currency'],
    'Posted'=>true,'DeletionMark'=>false,'ВидОперации'=>'Услуги',
    'СчетУчетаРасчетовСКонтрагентом_Key'=>Support::uuid(),'СчетУчетаРасчетовПоАвансам_Key'=>Support::uuid(),
    'Услуги'=>[$row],
];
$mapped = YakovlevSandboxSale::build($invoice,$sample,$ids['item'],$ids['sale'],'2026-11-29',true);
$sale = json_decode(OnecMapping::json($mapped),true,12,JSON_THROW_ON_ERROR)
    + ['Number'=>'АЯИП-000368','Posted'=>true,'DeletionMark'=>false];
verify(YakovlevSandboxSale::verified($run,$sale,$ids['item']),'Preserve both service rows through realization');
$run['records']['sale'] = ['id'=>$ids['sale']] + $totals;
$body = YakovlevSandboxUpd::body($sale,$totals,$ids['upd']);
$issued = json_decode(OnecMapping::json($body),true,12,JSON_THROW_ON_ERROR)
    + ['Number'=>'АЯИП-0000368','Posted'=>true,'DeletionMark'=>false];
verify(YakovlevSandboxUpd::verified($run,$issued),'Issued invoice references the exact posted sale');
$foreign = array_replace($issued,['ДокументОснование'=>Support::uuid(),'ДокументыОснования'=>[]]);
verify(!YakovlevSandboxUpd::verified($run,$foreign),'A foreign shipment cannot be attached');

$retryRun=$run;
$retryRun['records']['sale']+=['owned'=>true,'run'=>$run['id'],'posted'=>true];
$retryRun['upd_intent']=$ids['sale'];
$retryRun['pending']=['operation'=>'upd-create','kind'=>'upd','id'=>$ids['upd']];
$retryRun['records']['sale']['number']='АЯИП-001207';
$testPage = \Modules\Integrations\YakovlevTestPage::class;
$operation = new ReflectionMethod($testPage,'operation');
$dialogs = new ReflectionMethod($testPage,'pendingUpdDialogs');
$render = static fn(array $trial,string $slot,bool $canEdit=true): string => $operation->invoke(null,$trial,$slot,
    \Modules\Integrations\YakovlevTestRun::GROUPS[$slot],$canEdit,true,true,false,false,true,false);
$row=$render($retryRun,'upd');
$retryDialogs=$dialogs->invoke(null,$retryRun,true,false);
verify(str_contains($row,'<td><div class="demo-row" data-yakovlev-pending=')
    && str_contains($row,'value="reconcile"') && str_contains($row,'data-dialog="yakovlev-upd-retry"')
    && !str_contains($render($retryRun,'sale'),'data-yakovlev-pending')
    && !str_contains($render($retryRun,'upd',false),'data-yakovlev-pending')
    && !str_contains($row,'yakovlev-upd-cancel')
    && substr_count($retryDialogs,'value="retry:upd"')===1
    && str_contains($retryDialogs,'АЯИП-001207 в боевой 1С'),'Only the editable failing row offers retry and status');
$pendingPost=$retryRun;
$pendingPost['pending']['operation']='upd-post';
verify(!YakovlevSandboxRun::canRetryUpd($pendingPost)
    && !str_contains($render($pendingPost,'upd'),'yakovlev-upd-retry'),
    'A pending posting does not expose the create retry');
$retrySale=$sale+['ЭтоУниверсальныйДокумент'=>true,'DataVersion'=>'QQ=='];
$retryFile=tempnam(sys_get_temp_dir(),'yakovlev-upd-retry-');
$existing=null;
$rejectCreate=true;
$createCount=$postCount=$patchCount=0;
$saleFlag=true;
$failRead=$lostPatch=false;
$retryClient=new YakovlevSandbox(['username'=>'fixture-login','password'=>'fixture-password'],$ids['item'],1,$ids['sale'],
    static function(string $method,string $url,array $headers,?array $body) use (
        $ids,$retrySale,$issued,&$existing,&$rejectCreate,&$createCount,&$postCount,
        &$saleFlag,&$failRead,&$patchCount,&$lostPatch
    ): array {
        verify(str_starts_with($url,YakovlevSandbox::PRODUCTION_BASE),'Use the fixed production endpoint on retry');
        $path=rawurldecode(parse_url($url,PHP_URL_PATH));
        if (str_contains($path,'Document_РеализацияТоваровУслуг')) {
            verify(str_contains($path,$ids['sale']),'Check only the realization of this run');
            if ($method==='PATCH') {
                verify($body===['ЭтоУниверсальныйДокумент'=>false],'Cancellation only removes the UPD flag');
                ++$patchCount;
                $saleFlag=false;
                if ($lostPatch) throw new RuntimeException('ONEC_SANDBOX_NETWORK_28');
                return [204,null];
            }
            verify($method==='GET','Retry checks the sale without rewriting it');
            return [200,array_replace($retrySale,['ЭтоУниверсальныйДокумент'=>$saleFlag])];
        }
        verify(str_contains($path,'Document_СчетФактураВыданный'),'Retry only touches the UPD collection');
        if ($method==='GET' && !str_contains($path,'(guid')) {
            if ($failRead) throw new RuntimeException('ONEC_SANDBOX_NETWORK_28');
            return [200,['value'=>$existing ? [['Ref_Key'=>$existing['Ref_Key']]] : []]];
        }
        if ($method==='GET') {
            return $existing && str_contains($path,$existing['Ref_Key']) ? [200,$existing] : [404,null];
        }
        verify($method==='POST','Retry does not delete or patch the UPD');
        if (str_ends_with($path,'/Post')) {
            verify($existing && str_contains($path,$ids['upd']),'Posting uses the saved UUID');
            ++$postCount;
            $existing['Posted']=true;
            return [204,null];
        }
        verify($body['Ref_Key']===$ids['upd'] && !$existing,'Create only with the originally assigned UUID');
        $request=json_decode(OnecMapping::json($body),true,12,JSON_THROW_ON_ERROR);
        verify($request['КодСпособаВыставления']===1,'OData Edm.Int16 is sent as a JSON number');
        ++$createCount;
        if ($rejectCreate) return [500,['odata.error'=>[
            'message'=>['value'=>"Ошибка записи счёта-фактуры.\nПользователь fixture-login."],
            'innererror'=>['message'=>'Закрыт период. token=sample-token Authorization: Basic '
                .base64_encode('fixture-login:fixture-password'),'stacktrace'=>'private-provider-trace'],
        ]]];
        $existing=array_replace($issued,['Posted'=>false]);
        return [201,$existing];
    },reference:$data,production:true);
$retryService=new YakovlevSandboxRun($retryClient,1);
(new ReflectionProperty($retryService,'file'))->setValue($retryService,$retryFile);
try {
    file_put_contents($retryFile,Support::json($retryRun));
    $failed=$retryService->apply('upd',true,$retryRun['id'],$retryRun['revision'],retry:true);
    verify($failed['pending']['id']===$ids['upd'] && str_contains($failed['results']['upd']['status'],'ONEC_SANDBOX_CREATE_HTTP_500'),
        'Failed retry preserves UUID and original error after automatic checks');
    $detail=$retryService->read()['pending']['provider_error'];
    verify($detail['http']===500 && count($detail['messages'])===2
        && str_contains($detail['messages'][0],'Ошибка записи счёта-фактуры')
        && str_contains($detail['messages'][1],'Закрыт период')
        && !preg_match('/fixture-login|fixture-password|sample-token|private-provider-trace/',Support::json($detail))
        && !str_contains(Support::json($detail),base64_encode('fixture-login:fixture-password')),
        'Persist only bounded, redacted provider details across reconciliation');
    verify(!str_contains($render($failed,'upd'),'Закрыт период'),'Raw provider detail stays in the private journal');
    $rejectCreate=false;
    $complete=$retryService->apply('upd',true,$failed['id'],$failed['revision'],retry:true);
    verify($complete['records']['upd']['id']===$ids['upd'] && !isset($complete['pending'])
        && $createCount===2 && $postCount===1,'Successful retry creates and posts the original UUID');
    try {
        $retryService->apply('upd',true,$failed['id'],$failed['revision'],retry:true);
        verify(false,'A duplicate form must be rejected');
    } catch (RuntimeException $error) {
        verify($error->getCode()===409 && $createCount===2 && $postCount===1,'A stale form causes no extra writes');
    }
    file_put_contents($retryFile,Support::json($retryRun));
    $confirmed=$retryService->apply('upd',true,$retryRun['id'],$retryRun['revision'],retry:true);
    verify($confirmed['records']['upd']['id']===$ids['upd'] && $createCount===2 && $postCount===1,
        'A posted UPD found by the preflight is confirmed without further writes');
    file_put_contents($retryFile,Support::json($retryRun));
    $existing['Ref_Key']=Support::uuid();
    $conflict=$retryService->apply('upd',true,$retryRun['id'],$retryRun['revision'],retry:true);
    verify(isset($conflict['pending']) && str_contains($conflict['results']['upd']['status'],'ONEC_SANDBOX_UPD_ALREADY_LINKED')
        && $createCount===2 && $postCount===1 && !YakovlevSandboxRun::canCancelUpd($conflict),
        'Another linked UPD blocks cancellation and further writes');

    $existing=null;
    file_put_contents($retryFile,Support::json($retryRun));
    try {
        $retryService->apply('upd',false,$retryRun['id'],$retryRun['revision']);
        verify(false,'No rollback before checking absence');
    } catch (RuntimeException $error) {
        verify($error->getCode()===409 && $patchCount===0,'Unknown result blocks rollback');
    }
    $retryService->reconcile($retryRun['id'],$retryRun['revision']);
    $missing=$retryService->read();
    verify(YakovlevSandboxRun::canCancelUpd($missing) && str_contains($missing['results']['upd']['status'],'УПД в 1С не найден')
        && str_contains($render($missing,'upd'),'data-dialog="yakovlev-upd-cancel"')
        && substr_count($dialogs->invoke(null,$missing,true,false),'value="undo:upd"')===1
        && YakovlevSandboxRun::problem($missing,'sale',false)!==null && $patchCount===0,
        'Reading absence reveals cancellation while locking earlier steps');
    $cancelled=$retryService->apply('upd',false,$missing['id'],$missing['revision']);
    verify($patchCount===1 && !$saleFlag && $cancelled['records']['sale']['posted']
        && !isset($cancelled['pending'],$cancelled['upd_intent'])
        && YakovlevSandboxRun::cleanupOrder($cancelled)[0]==='sale'
        && YakovlevSandboxRun::problem($cancelled,'sale',false)===null,
        'Explicit cancellation removes the flag and unlocks rollback without modifying other documents');

    $saleFlag=true;
    file_put_contents($retryFile,Support::json($missing));
    $existing=$issued;
    $found=$retryService->apply('upd',false,$missing['id'],$missing['revision']);
    verify($saleFlag && $patchCount===1 && ($found['upd_draft']??null)===$ids['upd']
        && isset($found['upd_intent']) && str_contains($found['results']['upd']['status'],'УПД найден'),
        'A late document blocks cancellation after the earlier negative read');

    $existing=null;
    $failRead=true;
    file_put_contents($retryFile,Support::json($missing));
    $retryService->reconcile($missing['id'],$missing['revision']);
    $uncertain=$retryService->read();
    verify(!YakovlevSandboxRun::canCancelUpd($uncertain) && $patchCount===1,'A failed refresh revokes the prior absence proof');

    $failRead=false;
    $lostPatch=true;
    file_put_contents($retryFile,Support::json($missing));
    $recovered=$retryService->apply('upd',false,$missing['id'],$missing['revision']);
    verify($patchCount===2 && !$saleFlag && !isset($recovered['pending'],$recovered['upd_intent']),
        'A lost response to flag removal is confirmed without another PATCH');
} finally {
    unlink($retryFile);
    unlink($retryFile.'.lock');
}

$plainError = new \Modules\Integrations\YakovlevOnecHttpError('CREATE',500,null,"Ошибка 1С\n".str_repeat('я',650),date(DATE_ATOM),[]);
verify(mb_strlen($plainError->details['messages'][0])===601
    && str_starts_with($plainError->details['messages'][0],'Ошибка 1С '),'Bound the UTF-8 plain-text fallback');
$emptyError = new \Modules\Integrations\YakovlevOnecHttpError('CREATE',500,null,'<html>Proxy error</html>',date(DATE_ATOM),[]);
verify($emptyError->details['messages']===[],'No diagnostic text is invented for an HTML response');

$progress = new \Modules\Integrations\YakovlevTestProgress();
(new ReflectionProperty($progress,'started'))->setValue($progress,hrtime(true));
$existing=null;
$rejectCreate=true;
$retryClient->reportProgress($progress);
ob_start();
try {
    try {
        $retryClient->create('upd',$body);
        verify(false,'Expected HTTP 500 to reject UPD creation');
    } catch (RuntimeException $error) {
        verify($error->getMessage()==='ONEC_SANDBOX_CREATE_HTTP_500','Report the original HTTP code');
    }
} finally {
    $trace=ob_get_clean();
}
$events=array_map(
    static fn(string $line): array=>json_decode(substr($line,6),true,8,JSON_THROW_ON_ERROR),
    array_values(array_filter(explode("\n",$trace),static fn(string $line): bool=>str_starts_with($line,'data: ')))
);
verify(count($events)===2 && $events[0]['label']==='Создание счёта-фактуры в 1С'
    && $events[1]['type']==='step-end' && $events[1]['failed']===true,
    'A rejected POST marks the creation step as failed');

$run['records']['upd'] = ['id'=>$ids['upd'],'number'=>$issued['Number'],'date'=>'2026-11-29','basis_number'=>$sale['Number']] + $totals;
$file = YakovlevReferenceDocuments::upd($run);
$doc = new DOMDocument();
verify($doc->loadXML($file['xml'],LIBXML_NONET),'Seller XML parses');
if (isset($argv[1])) verify($doc->schemaValidate($argv[1]),'Seller XML complies with XSD');
$path = new DOMXPath($doc);
verify($path->evaluate('string(//СвСчФакт/@НомерДок)')==='368','Use the issued document number');
verify($path->evaluate('string(//ОснПер/@РеквНомерДок)')===$data['contract_number'],'Use the rental contract as transfer basis');
verify($path->evaluate('string(//СведТов[2]/@КолТов)')==='1.01','Keep XML quantity rounding separate from amounts');
verify($path->evaluate('string(//СведТов[2]/@СтТовБезНДС)')==='100.55','XML retains saved net amount at rounded display quantity');
verify($path->evaluate('string(//ВсегоОпл/@СтТовУчНалВсего)')===$totals['gross'],'XML retains saved total');

$fixture = [
    'contract_number'=>'Т-АРЕНДА-301','contract_date'=>'2026-10-01',
    'rent'=>[
        'office'=>'405','period'=>'2026-10-01','gross'=>'500000.00','item_code'=>'АРЕНДА-1',
        'invoice_header'=>Support::uuid(),
        'seller'=>['name'=>'ИП Яковлев Андрей Анатольевич','inn'=>'390613939405','address'=>'Адрес образца',
            'surname'=>'Яковлев','given'=>'Андрей','patronymic'=>'Анатольевич','ogrnip'=>'319774600645470',
            'registration'=>'08.11.2019','okpo'=>'0123456789','phone'=>'+7 900 000-00-01','edo'=>'2BM-390613939405-20201115011142246842400000000',
            'bank'=>['name'=>'Банк образца','bik'=>'999999999','account'=>str_repeat('1',20),'correspondent'=>str_repeat('2',20)]],
        'buyer'=>YakovlevTestRun::PARTY+['address'=>'Адрес покупателя','edo'=>'2BM-5406854242-540601001-202010200000000000001',
            'bank'=>['name'=>'Банк покупателя','bik'=>'888888888','account'=>str_repeat('3',20),'correspondent'=>str_repeat('4',20)]],
    ],
];
$fixtureFile = tempnam(sys_get_temp_dir(),'yakovlev-office-rent-');
try {
    file_put_contents($fixtureFile,Support::json($fixture));
    $reference = YakovlevRentalExample::load($fixtureFile);
} finally {
    unlink($fixtureFile);
}
$line = $reference['lines'][0];
verify(count($reference['lines'])===1 && $line['unit']==='362' && $line['price']==='476190.48',
    'Fixed office rent is one month with the agreed VAT-inclusive total');
$rentDescription = str_replace('{договор}',YakovlevRentalExample::contractCaption($reference),$line['description']);
verify(str_contains($rentDescription,'Аренда офиса №405') && str_contains($rentDescription,'за октябрь 2026 г.'),
    'Rent refers to the premises, agreement and billing period');
$rentTotals = ['net'=>'476190.48','vat'=>'23809.52','gross'=>'500000.00'];
$run['reference'] = $reference;
$run['records']['invoice']['lines'] = [[
    'description'=>$rentDescription,'unit'=>'362','quantity'=>'1.000','price'=>$line['price'],'net'=>$rentTotals['net'],'tax'=>$rentTotals['vat'],
]];
$run['records']['upd'] = array_replace($run['records']['upd'],$rentTotals,['date'=>'2026-10-31']);
$run['results']['upd'] = $run['records']['upd']+['status'=>'Оформлен в демобазе'];
$result = YakovlevReferenceDocuments::upd($run);
verify($doc->loadXML($result['xml'],LIBXML_NONET),'Rental UPD parses');
if (isset($argv[1])) verify($doc->schemaValidate($argv[1]),'Rental UPD passes seller XSD');
$path = new DOMXPath($doc);
verify($path->evaluate('string(//СвПрод//СвИП/@ИННФЛ)')==='390613939405','UPD uses the supplier from the rent case');
verify($path->evaluate('string(//СвПокуп//СвЮЛУч/@ИННЮЛ)')===YakovlevTestRun::PARTY['inn'],'UPD uses the confirmed buyer');
verify($path->evaluate('string(//СведТов/@НаимТов)')===$rentDescription
    && $path->evaluate('string(//СведТов/@ОКЕИ_Тов)')==='362','UPD uses the same rent description and unit');
verify(str_contains($result['name'],$fixture['rent']['buyer']['edo'].'_'.$fixture['rent']['seller']['edo']),'UPD names both participants');
$stateFile = tempnam(sys_get_temp_dir(),'yakovlev-draft-source-');
(new ReflectionProperty($service,'file'))->setValue($service,$stateFile);
try {
    file_put_contents($stateFile,Support::json($run));
    verify($service->draftUpd($run['id'],$run['revision'])===$result,'Existing run retains the original draft bytes');
    $run['records']['upd']['xml_details'] = true;
    file_put_contents($stateFile,Support::json($run));
    $created = $service->referenceUpd($run['id'],$run['revision'],$ids['upd']);
    $savedRun = json_decode(file_get_contents($stateFile),true,12,JSON_THROW_ON_ERROR);
    $stamp = new DateTimeImmutable($savedRun['records']['upd']['xml_formed_at']);
    verify(abs(time()-$stamp->getTimestamp())<=5,'Record actual formation time when XML is generated');
    verify($service->draftUpd($run['id'],$run['revision'])===$created
        && $service->referenceUpd($run['id'],$run['revision'],$ids['upd'])===$created,
        'Use identical bytes for retries, downloads and the Diadoc draft');
    verify($doc->loadXML($created['xml'],LIBXML_NONET),'Enriched rental UPD parses');
    if (isset($argv[1])) verify($doc->schemaValidate($argv[1]),'Enriched rental UPD passes seller XSD');
    $path = new DOMXPath($doc);
    verify(str_contains($created['name'],'_'.$stamp->format('Ymd').'_')
        && $path->evaluate('string(//Документ/@ДатаИнфПр)')===$stamp->format('d.m.Y')
        && $path->evaluate('string(//Документ/@ВремИнфПр)')===$stamp->format('H.i.s')
        && $path->evaluate('string(//СвСчФакт/@ДатаДок)')==='31.10.2026'
        && $path->evaluate('string(//СвПер/@ДатаПер)')==='31.10.2026',
        'Use the actual creation date in XML and its name, preserving the document and service date');
    foreach (['СвПрод'=>'seller','СвПокуп'=>'buyer'] as $element=>$party) {
        $bank = $reference['rent'][$party]['bank'];
        verify($path->evaluate('string(//'.$element.'/БанкРекв/@НомерСчета)')===$bank['account']
            && $path->evaluate('string(//'.$element.'/БанкРекв/СвБанк/@БИК)')===$bank['bik']
            && $path->evaluate('string(//'.$element.'/БанкРекв/СвБанк/@КорСчет)')===$bank['correspondent']
            && $path->evaluate('string(//'.$element.'/БанкРекв/СвБанк/@НаимБанк)')===$bank['name'],
            'Use the exact configured bank account for each party');
    }
    verify($path->evaluate('string(//СвПрод/@ОКПО)')==='0123456789'
        && $path->evaluate('string(//СвПрод/Контакт/Тлф)')==='+7 900 000-00-01'
        && $path->evaluate('string(//ДопСведТов/@КодТов)')===$line['code']
        && $path->evaluate('string(//ВсегоОпл/@КолНеттоВс)')==='1'
        && $path->evaluate('string(//ВсегоОпл/@СтТовУчНалВсего)')===$rentTotals['gross']
        && !$path->evaluate('boolean(//СвПРД)'), 'Add standard rent details and keep the verified amount without inserting a payment');

    try {
        $service->draftUpd($run['id'],$run['revision']+1);
        verify(false,'A stale confirmation must fail');
    } catch (RuntimeException $error) {
        verify($error->getCode()===409,'A stale confirmation requires a fresh decision');
    }
    $missing = $run;
    unset($missing['records']['upd'],$missing['reference']['rent']['buyer']['bank']);
    $missing['records']['sale']['posted'] = true;
    file_put_contents($stateFile,Support::json($missing));
    $noTransport = new YakovlevSandbox([], $ids['item'], 1, $ids['sale'],
        static fn()=>throw new LogicException('Incomplete UPD must never contact 1C'));
    $withoutDetails = new YakovlevSandboxRun($noTransport,1);
    (new ReflectionProperty($withoutDetails,'file'))->setValue($withoutDetails,$stateFile);
    try {
        $withoutDetails->apply('upd',true,$run['id'],$run['revision']);
        verify(false,'A new rental UPD needs the full details');
    } catch (RuntimeException $error) {
        verify($error->getCode()===409 && str_contains($error->getMessage(),'банковские реквизиты'),
            'Report missing details before starting any operation');
    }
    verify(json_decode(file_get_contents($stateFile),true,12,JSON_THROW_ON_ERROR)===$missing,
        'A blocked issuance leaves the run unchanged');
    $pending = $run+['pending'=>['operation'=>'delete','kind'=>'upd','id'=>$ids['upd']]];
    $noUpd = $run;
    unset($noUpd['records']['upd']);
    $unposted = $run;
    $unposted['results']['upd']['status'] = 'Проведение снято. Можно продолжить удаление.';
    foreach ([$pending,$noUpd,$unposted] as $unavailable) {
        verify(!YakovlevSandboxRun::hasRentalUpd($unavailable),'The draft action needs a completed rental UPD');
        file_put_contents($stateFile,Support::json($unavailable));
        try {
            $service->draftUpd($run['id'],$run['revision']);
            verify(false,'An unavailable UPD cannot be used for a draft');
        } catch (RuntimeException $error) {
            verify($error->getCode()===409,'An unavailable UPD is rejected before transport');
        }
    }
} finally {
    unlink($stateFile);
    unlink($stateFile.'.lock');
}
echo "Yakovlev reference documents OK\n";
