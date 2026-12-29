<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevClosingDocuments,YakovlevClosingSale,YakovlevDiadocApi,YakovlevReferenceDocuments,YakovlevSandbox,YakovlevSandboxUpd};
use Modules\Rental\{UpdCard,UpdClosing,UpdReleaseBasis};

function closingCheck(bool $valid,string $case): void
{
    if (!$valid) throw new RuntimeException($case);
    echo "PASS $case\n";
}

if (PHP_SAPI!=='cli' || getenv('APP_STAND')) throw new RuntimeException('Local closing fixture only.');
$rollbackJob=['kind'=>'sample-rollback','key'=>'current'];
$sample=['mode'=>'sample','state'=>'saved'];
closingCheck(UpdClosing::jobPending($sample,$rollbackJob)
    && !UpdClosing::jobPending(array_replace($sample,['mode'=>'batch']),$rollbackJob),
    'five-company rollback only processes its own sample documents');
$sampleError=['mode'=>'sample','state'=>'error','rollback_run'=>'current'];
closingCheck(!UpdClosing::jobPending($sampleError,$rollbackJob)
    && UpdClosing::jobPending($sampleError,array_replace($rollbackJob,['key'=>'new'])),
    'failed sample rollback advances the queue and can be explicitly retried');
$sampleIds=new ReflectionMethod(UpdClosing::class,'sampleIds');
closingCheck(count($sampleIds->invoke(null,'2,3,4,5,6'))===5,'sample takes exactly five selected invoices');
try {
    $sampleIds->invoke(null,'2,3,4,4,6');
    throw new LogicException('Expected duplicate sample invoices to be rejected.');
} catch (RuntimeException $error) {
    closingCheck($error->getCode()===422,'duplicate sample invoice is rejected');
}
$selectedIds=new ReflectionMethod(UpdClosing::class,'selectedIds');
closingCheck($selectedIds->invoke(null,UpdClosing::BATCH,['selected_ids'=>'3,10,7'])===[3=>true,10=>true,7=>true],
    'selected release uses only the requested invoice IDs');
closingCheck($selectedIds->invoke(null,UpdClosing::BATCH,['selected_ids'=>'3'])===[3=>true],
    'one selected invoice uses the ordinary batch action');
closingCheck($selectedIds->invoke(null,UpdClosing::BATCH,[])===[],
    'the existing all-invoices action still works without a selection field');
foreach (['','3,3',[3,10],implode(',',range(1,101))] as $invalid) {
    try {
        $selectedIds->invoke(null,UpdClosing::BATCH,['selected_ids'=>$invalid]);
        throw new LogicException('Invalid selection was accepted');
    } catch (RuntimeException $error) {
        closingCheck($error->getCode()===422,'invalid explicit selection cannot run an all-invoices release');
    }
}
$_SERVER['HTTP_X_REQUESTED_WITH']='ERP-Fetch';
$render=new ReflectionMethod(UpdCard::class,'closingPreview');
$popup=$render->invoke(null,'2026-12','review',[
    ['invoice'=>['id'=>10,'party_id'=>3,'number'=>'TEST-10','party_name'=>'Альфа'],'amount'=>'105.00','reason'=>null],
    ['invoice'=>['id'=>11,'party_id'=>4,'number'=>'TEST-11','party_name'=>'Бета'],'amount'=>'105.00','reason'=>null],
    ['invoice'=>['id'=>12,'party_id'=>5,'number'=>'TEST-12','party_name'=>'Гамма'],'amount'=>'105.00','reason'=>'Проверьте сумму.'],
    ['invoice'=>['id'=>13,'party_id'=>6,'number'=>'TEST-13','party_name'=>'Дельта'],'amount'=>'105.00','reason'=>null],
],[
    11=>['mode'=>'batch','state'=>'rolled_back','stage'=>'Откат завершён','operation'=>'rollback'],
    13=>['mode'=>'batch','state'=>'saved','stage'=>'Сохранён черновик','operation'=>'saved'],
],['date'=>'2026-12-29'],true);
unset($_SERVER['HTTP_X_REQUESTED_WITH']);
closingCheck(substr_count($popup,'data-upd-closing-action="upd.closing-batch"')===1
    && !str_contains($popup,'data-upd-closing-action="upd.closing-trial"')
    && !str_contains($popup,'data-upd-closing-action="upd.closing-sample"')
    && preg_match('~data-upd-closing-action="upd.closing-batch-rollback"[^>]*>.*?</form><form[^>]*data-upd-closing-action="upd.closing-batch"~s',$popup)===1
    && str_contains($popup,'name="selected_ids" value="" disabled'),
    'one release action follows the batch rollback and starts in all-ready mode');
closingCheck(substr_count($popup,'>Готов к выпуску<')===2 && substr_count($popup,'data-upd-choice')===2
    && str_contains($popup,'Проверьте сумму.') && !str_contains($popup,'>Разобрать<') && !str_contains($popup,'>Решение<'),
    'fresh and rolled-back eligible rows show the same status, and disagreements have no action in the release popup');
$renderEntry=new ReflectionMethod(UpdCard::class,'closingEntry');
$retryEntry=['mode'=>'batch','invoice_id'=>10,'operation'=>'retry','stage'=>'preflight','error'=>'Сбой 1С.'];
foreach (['queued'=>false,'running'=>false,'error'=>true,'rolled_back'=>false] as $state=>$showRetry) {
    $html=$renderEntry->invoke(null,'2026-12','review',$retryEntry+['state'=>$state],true);
    closingCheck(str_contains($html,'data-upd-closing-action="upd.closing-retry"')===$showRetry,
        'retry button visibility for '.$state);
}
$rollbackError=$renderEntry->invoke(null,'2026-12','review',$retryEntry+['state'=>'error','rollback_started'=>true],true);
closingCheck(!str_contains($rollbackError,'data-upd-closing-action="upd.closing-retry"'),
    'a failed rollback does not offer a release retry');
$journal=APP_ROOT.'/private/integrations/yakovlev-diadoc-monthly-closing.json';
if (is_file($journal)) throw new RuntimeException('Closing fixture needs an empty local journal.');
\Modules\Integrations\Config::key();

$basis=['ref'=>Support::uuid(),'party'=>Support::uuid(),'contract'=>Support::uuid(),'month'=>'2026-11',
    'includesTax'=>false,'amount'=>'105.00','tax'=>'5.00','lines'=>[['description'=>'Аренда офиса № 10 за ноябрь 2026 г.',
        'item'=>Support::uuid(),'quantity'=>'1.000','price'=>'100.00','net'=>'100.00','tax'=>'5.00','gross'=>'105.00']]];
$intent=['basis'=>$basis,'month'=>'2026-11','date'=>'2027-01-03','sale'=>Support::uuid(),'upd'=>Support::uuid(),
    'operation'=>Support::uuid(),'formed'=>'2026-11-30T17:00:00+03:00','state'=>'running'];
$item=$basis['lines'][0]['item'];
$currency=Support::uuid();
$sample=['Posted'=>true,'DeletionMark'=>false,'Организация_Key'=>OnecMapping::ORGANIZATION,'ВалютаДокумента_Key'=>$currency,
    'ВидОперации'=>'Услуги','СчетУчетаРасчетовСКонтрагентом_Key'=>Support::uuid(),'СчетУчетаРасчетовПоАвансам_Key'=>Support::uuid(),
    'Услуги'=>[['Номенклатура_Key'=>$item,'СтавкаНДС'=>'НДС5','Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы',
        'СчетДоходов_Key'=>Support::uuid(),'СчетРасходов_Key'=>Support::uuid(),'Субконто'=>Support::uuid(),
        'СчетУчетаНДСПоРеализации_Key'=>Support::uuid()]]];
$expected=YakovlevClosingSale::body($intent,$basis,['ВалютаДокумента_Key'=>$currency],[$item=>$sample]);
$combined=$basis;
$combined['rent_supplement']=['reference'=>Support::uuid()];
$combined['amount']='119.70';
$combined['tax']='5.70';
$combined['lines'][]=array_replace($basis['lines'][0],['description'=>'Доплата по ДС № 1 за ноябрь 2026 г.',
    'invoice_ref'=>$combined['rent_supplement']['reference'],'price'=>'14.00','net'=>'14.00','tax'=>'0.70','gross'=>'14.70']);
$combinedBody=YakovlevClosingSale::body($intent,$combined,['ВалютаДокумента_Key'=>$currency],[$item=>$sample]);
closingCheck(array_column($combinedBody['Услуги'],'СчетНаОплатуПокупателю_Key')===[$basis['ref'],$combined['rent_supplement']['reference']],
    'The two service lines refer to the correct separate original invoices.');
closingCheck(YakovlevClosingSale::duplicate(['СчетНаОплатуПокупателю_Key'=>$combined['rent_supplement']['reference']],$combined)
    && YakovlevClosingSale::duplicate(['Date'=>'2026-11-30T00:00:00','Услуги'=>[$combinedBody['Услуги'][1]]],$combined),
    'An existing sale against just the supplement prevents a second release.');
$seller=['name'=>'ИП Пример','inn'=>'390613939405','surname'=>'Примеров','given'=>'Иван','patronymic'=>'Иванович',
    'ogrnip'=>'326990000000010','registration'=>'01.01.2026','address'=>'Адрес магазина, д. 1','okpo'=>'1234567890','phone'=>'+70000000000',
    'edo'=>'2BM-390613939405-202201010000000000001','bank'=>['name'=>'Учебный банк','bik'=>'111111111',
        'account'=>'11111111111111111111','correspondent'=>'22222222222222222222']];
$buyer=['name'=>'ООО «Арендатор»','inn'=>'9900007196','kpp'=>'990001001','address'=>'Адрес организации, д. 2',
    'edo'=>'2BM-9900007196-990001001-202201010000000000002'];
$sellerBox=['box'=>YakovlevDiadocApi::SELLER_BOX,'edo'=>$seller['edo']];
$buyerBox=['box'=>Support::uuid(),'edo'=>$buyer['edo'],'inn'=>$buyer['inn'],'kpp'=>$buyer['kpp']];
$intent['case']=['sale_body'=>OnecMapping::json($expected),'buyer'=>$buyer,'boxes'=>[$sellerBox,$buyerBox],
    'lines'=>[array_replace($basis['lines'][0],['unit'=>'362','price'=>'100.00000000'])],
    'reference'=>['contract_number'=>'А-10','contract_date'=>'2025-01-01','lines'=>[['code'=>'TEST-SVC']], 'rent'=>compact('seller','buyer')]];

$documents=[];
$writes=[];
$issueLost=true;
$vatDisabledOnPost=null;
$lookups=[];
$onecExchange=static function(string $method,string $url,array $headers,?array $body)use(&$documents,&$writes,&$issueLost,&$vatDisabledOnPost,&$lookups):array {
    $path=rawurldecode(parse_url($url,PHP_URL_PATH));
    $kind=str_contains($path,'СчетФактураВыданный') ? 'upd' : 'sale';
    preg_match("/guid'([a-f0-9-]{36})'/",$path,$match);
    $key=$match[1] ?? $body['Ref_Key'] ?? null;
    if ($method==='GET') {
        if ($key) return isset($documents[$key]) ? [200,$documents[$key]] : [404,null];
        parse_str(parse_url($url,PHP_URL_QUERY) ?? '',$query);
        $lookups[$kind]=$query['$filter'] ?? '';
        $rows=array_values(array_filter($documents,static fn(array $row):bool=>$row['type']===$kind));
        return [200,['odata.count'=>count($rows),'value'=>$rows]];
    }
    $writes[]=$method.' '.$path;
    if ($method==='DELETE') {
        unset($documents[$key]);
        return [204,null];
    }
    if ($method==='PATCH') {
        $documents[$key]=array_replace($documents[$key],$body);
        return [204,null];
    }
    if (str_ends_with($path,'/Post') || str_ends_with($path,'/Unpost')) {
        $documents[$key]['Posted']=str_ends_with($path,'/Post');
        if ($documents[$key]['Posted'] && $vatDisabledOnPost===$kind) {
            $field=$kind==='sale' ? YakovlevClosingSale::WITHOUT_VAT : YakovlevSandboxUpd::WITHOUT_VAT;
            $documents[$key][$field]=true;
        }
        return [204,null];
    }
    if (isset($documents[$key])) throw new RuntimeException('Duplicate fake 1C creation.');
    $record=Support::decode(OnecMapping::json($body));
    $documents[$key]=$record+['type'=>$kind,'Posted'=>false,'DeletionMark'=>false,'Number'=>$kind==='sale' ? '1234':'1235','DataVersion'=>'WzE='];
    if ($kind==='upd' && $issueLost) {
        $issueLost=false;
        throw new RuntimeException('ONEC_SANDBOX_NETWORK_28');
    }
    return [201,$documents[$key]];
};
$drafts=[];
$draftLost=true;
$duplicateOnNextPage=false;
$exchangeScenario='confirmed';
$diadocExchange=static function(string $method,string $url,array $headers,?string $body)use(
    &$drafts,&$draftLost,&$duplicateOnNextPage,&$exchangeScenario,$seller,$buyer,$sellerBox,$buyerBox):array {
    $path=parse_url($url,PHP_URL_PATH);
    parse_str(parse_url($url,PHP_URL_QUERY) ?? '',$query);
    return match ($path) {
        '/connect/token'=>[200,['token_type'=>'Bearer','access_token'=>str_repeat('a',40)]],
        '/GetMyOrganizations'=>[200,['Organizations'=>[['Inn'=>$seller['inn'],'FnsParticipantId'=>$seller['edo'],
            'Boxes'=>[['BoxIdGuid'=>$sellerBox['box']]]]]]],
        '/V3/GetCounteragents'=>(static function()use($query,$exchangeScenario,$buyer,$buyerBox):array {
            $match=['CurrentStatus'=>'IsMyCounteragent','Organization'=>['Inn'=>$buyer['inn'],
                'Kpp'=>$buyer['kpp'],'IsActive'=>true,'FnsParticipantId'=>$buyer['edo'],'Boxes'=>[['BoxIdGuid'=>$buyerBox['box']]]]];
            return match ($exchangeScenario) {
                'missing'=>[200,['TotalCount'=>0]],
                'malformed'=>[200,['TotalCount'=>1]],
                'ambiguous'=>[200,['Counteragents'=>[array_replace_recursive($match,['Organization'=>['Boxes'=>[['BoxIdGuid'=>'invalid']]]])]]],
                'paginated'=>isset($query['afterIndexKey'])
                    ? [200,['Counteragents'=>[$match]]]
                    : [200,['Counteragents'=>array_fill(0,100,['IndexKey'=>'next page/+','Organization'=>['Inn'=>'9900000000']])]],
                default=>[200,['Counteragents'=>[$match]]],
            };
        })(),
        '/V3/GetDocuments'=>(static function()use($method,$query,$sellerBox,$buyerBox,$duplicateOnNextPage):array {
            $firstPage=['boxId'=>$sellerBox['box'],'counteragentBoxId'=>$buyerBox['box'],
                'filterCategory'=>'UniversalTransferDocument.Outbound','fromDocumentDate'=>'03.01.2027','toDocumentDate'=>'03.01.2027'];
            if ($method!=='GET' || !in_array($query,[$firstPage,$firstPage+['afterIndexKey'=>'next page/+']],true)) {
                throw new LogicException('Search must use recipient and date without documentNumber.');
            }
            $other=['DocumentNumber'=>'999','DocumentDate'=>'03.01.2027','IndexKey'=>'next page/+'];
            if (isset($query['afterIndexKey'])) {
                return [200,['Documents'=>[['DocumentNumber'=>'1235','DocumentDate'=>'03.01.2027']]]];
            }
            if ($duplicateOnNextPage) return [200,['Documents'=>array_fill(0,100,$other)]];
            $removed=['DocumentNumber'=>'1235','DocumentDate'=>'03.01.2027','IsDeleted'=>true];
            return [200,['Documents'=>[$other,$removed]]];
        })(),
        '/V3/PostMessage'=>(static function()use($body,$query,&$drafts,&$draftLost):array {
            $payload=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            $title=$payload['DocumentAttachments'][0];
            if (($payload['IsDraft'] ?? null)!==true || ($payload['StrictDraftValidation'] ?? null)!==true
                || isset($title['SignedContent']['Signature']) || $title['Function']!=='СЧФДОП') throw new RuntimeException('Unsafe fake draft.');
            $op=$query['operationId'];
            $drafts[$op]??=['IsDraft'=>true,'MessageId'=>Support::uuid(),'FromBoxId'=>$payload['FromBoxId'],'ToBoxId'=>$payload['ToBoxId'],
                'Entities'=>[['EntityId'=>Support::uuid(),'EntityType'=>'Attachment','AttachmentType'=>'UniversalTransferDocument',
                    'Content'=>['Data'=>$title['SignedContent']['Content']]]]];
            if ($draftLost) { $draftLost=false; throw new RuntimeException('DIADOC_LOCAL_NETWORK'); }
            return [200,$drafts[$op]];
        })(),
        '/V6/GetMessage'=>(static function()use($query,&$drafts):array {
            foreach ($drafts as $draft) if ($draft['MessageId']===$query['messageId']) return [200,$draft];
            return [404,null];
        })(),
        '/RecycleDraft'=>(static function()use($query,&$drafts):array {
            foreach ($drafts as &$draft) if ($draft['MessageId']===$query['draftId']) $draft['DraftIsRecycled']=true;
            return [200,[]];
        })(),
        default=>throw new RuntimeException('Unexpected Diadoc call.'),
    };
};
$scope=['sale'=>$intent['sale'],'upd'=>$intent['upd'],'samples'=>[]];
$onec=new YakovlevSandbox(['username'=>'fixture','password'=>'fixture'],$item,1,exchange:$onecExchange,reference:['rent'=>true],closing:$scope);
$ref=new ReflectionClass(YakovlevDiadocApi::class);
$api=$ref->newInstanceWithoutConstructor();
$ref->getConstructor()->invoke($api,['client_id'=>'fixture','client_secret'=>'fixture','refresh_token'=>'fixture'],$journal,$diadocExchange,true);
$ref->getMethod('authorize')->invoke($api);
$provider=new YakovlevClosingDocuments($onec,static fn(string $month,Closure $work):mixed=>$work($api));
$stages=[];
$persist=static function(array $row)use(&$stages):void { $stages[]=$row['stage']; };

try {
    closingCheck($api->closingExchange($buyer['inn'],$buyer['kpp'],$intent['month'])['status']==='confirmed',
        'exchange check confirms the same unique Diadoc box used for release');
    closingCheck($api->closingExchange($buyer['inn'],'990002001',$intent['month'])['status']==='not_connected' && !$drafts,
        'different KPP does not confirm exchange or create a draft');
    $exchangeScenario='paginated';
    closingCheck($api->closingExchange($buyer['inn'],$buyer['kpp'],$intent['month'])['status']==='confirmed',
        'exchange check reads the next page before declaring the recipient unconnected');
    $exchangeScenario='ambiguous';
    closingCheck($api->closingExchange($buyer['inn'],$buyer['kpp'],$intent['month'])['status']==='ambiguous',
        'an active account with unusable box details does not qualify as no exchange');
    $exchangeScenario='malformed';
    try {
        $api->closingExchange($buyer['inn'],$buyer['kpp'],$intent['month']);
        throw new LogicException('Expected an incomplete exchange response to fail.');
    } catch (RuntimeException $error) {
        closingCheck($error->getMessage()==='DIADOC_LOCAL_RECEIPT' && !$documents,
            'an incomplete Diadoc response cannot trigger 1C-only release');
    }
    $exchangeScenario='confirmed';
    for ($attempt=0;$attempt<2;$attempt++) {
        if ($attempt===1) {
            $duplicateOnNextPage=true;
            try {
                $provider->issue($intent,[],$persist);
                throw new LogicException('Expected an existing outgoing UPD to block the draft.');
            } catch (RuntimeException $error) {
                closingCheck($error->getMessage()==='УПД с этим номером и датой уже есть в исходящих Диадока.' && !$drafts,
                    'existing outgoing UPD on the next page blocks creation before PostMessage');
            }
            $duplicateOnNextPage=false;
        }
        try {
            $provider->issue($intent,[],$persist);
            throw new LogicException('Expected lost confirmation.');
        } catch (RuntimeException $error) {
            closingCheck(in_array($error->getMessage(),['ONEC_SANDBOX_NETWORK_28','DIADOC_LOCAL_NETWORK'],true),
                'lost confirmation stays tied to the same release attempt ('.$error->getMessage().')');
        }
    }
    $provider->issue($intent,[],$persist);
    closingCheck($intent['state']==='saved' && count($documents)===2 && count($drafts)===1,'retry creates exactly one posted UPD and one draft');
    $sale=$documents[$intent['sale']];
    $issued=$documents[$intent['upd']];
    closingCheck($sale['Date']==='2027-01-03T00:00:00' && $issued['Date']===$sale['Date']
        && str_contains($lookups['sale'],"datetime'2026-11-01T00:00:00'")
        && str_contains($lookups['sale'],"datetime'2027-01-03T00:00:00'")
        && str_contains($lookups['upd'],"datetime'2027-01-03T00:00:00'"),
        '1C uses the selected date and checks duplicates in the original window and on the selected day');
    $later=$intent;
    $later['sale']=Support::uuid();
    $later['upd']=Support::uuid();
    $writesBeforeDuplicate=$writes;
    foreach ([true=>'УПД уже оформлен в 1С № 1235 от 03.01.2027 на 105,00 ₽.',
        false=>'В 1С уже проведена реализация № 1234 от 03.01.2027 на 105,00 ₽. Сверьте этот документ перед выпуском УПД.']
        as $posted=>$message) {
        $documents[$intent['upd']]['Posted']=(bool)$posted;
        try {
            $provider->issue($later,[],$persist);
            throw new LogicException('A duplicate release was accepted.');
        } catch (RuntimeException $error) {
            closingCheck($error->getCode()===409 && $error->getMessage()===$message && $writes===$writesBeforeDuplicate,
                $posted ? 'a posted UPD gives its real number, date and amount without a duplicate write'
                    : 'an unposted invoice does not produce a claim of an issued UPD');
        }
    }
    $documents[$intent['upd']]['Posted']=true;
    closingCheck($sale['ДокументБезНДС']===false && $issued['СчетФактураБезНДС']===false
        && $sale['СуммаВключаетНДС']===false && $sale['Услуги'][0]['Сумма']==='100.00'
        && $sale['Услуги'][0]['СтавкаНДС']==='НДС5' && $sale['Услуги'][0]['СуммаНДС']==='5.00'
        && $sale['СуммаДокумента']==='105.00' && $issued['СуммаНДСДокумента']==='5.00' && $issued['СтавкаНДС']==='БезНДС',
        'VAT on top preserves 1C flags, rate on the service and gross total');
    $doc=reset($drafts);
    $rendered=base64_decode($doc['Entities'][0]['Content']['Data'],true);
    $xml=simplexml_load_string($rendered,SimpleXMLElement::class,LIBXML_NONET);
    closingCheck($xml!==false, 'draft XML can be parsed from Diadoc');
    $description=(string)$xml->Документ->ТаблСчФакт->СведТов['НаимТов'];
    $date=(string)$xml->Документ->СвСчФакт['ДатаДок'];
    closingCheck($description===$basis['lines'][0]['description'] && $date==='03.01.2027',
        'draft uses the original rental service and document date ('.$date.' · '.$description.')');
    closingCheck((string)$xml->Документ['ДатаИнфПр']===(new DateTimeImmutable($intent['formed']))->format('d.m.Y'),
        'XML formation date is assigned at generation and preserved after retry');
    $line=$xml->Документ->ТаблСчФакт->СведТов;
    closingCheck((string)$line['КолТов']==='1' && (string)$line['ЦенаТов']==='100.00',
        'monthly XML removes trailing zeroes in quantity and price');
    $details=$intent['case'];
    $details['lines'][0]=array_replace($details['lines'][0],['quantity'=>'2.50000000','price'=>'40.00000001']);
    $fractional=YakovlevReferenceDocuments::closingUpd($intent,$documents[$intent['upd']],$documents[$intent['sale']],$details);
    $fractionalLine=simplexml_load_string($fractional,SimpleXMLElement::class,LIBXML_NONET)->Документ->ТаблСчФакт->СведТов;
    closingCheck((string)$fractionalLine['КолТов']==='2.5' && (string)$fractionalLine['ЦенаТов']==='40.00000001',
        'monthly XML preserves significant fractional digits without rounding');
    $drafts[$intent['operation']]['DraftIsTransformedToMessageIdList']=[Support::uuid()];
    try {
        $provider->rollback($intent,$persist);
        throw new LogicException('Rollback touched a transformed draft.');
    } catch (RuntimeException $error) {
        closingCheck(count($documents)===2 && empty($drafts[$intent['operation']]['DraftIsRecycled']), 'rollback stops when a draft is already sent');
    }
    unset($drafts[$intent['operation']]['DraftIsTransformedToMessageIdList']);
    $provider->rollback($intent,$persist);
    closingCheck($intent['state']==='rolled_back' && !$documents && $drafts[$intent['operation']]['DraftIsRecycled'],
        'rollback removes only the confirmed draft and the two allocated 1C records');

    $exchangeScenario='missing';
    $exchange=$api->closingExchange($buyer['inn'],$buyer['kpp'],$intent['month']);
    $localOnly=$intent;
    unset($localOnly['xml_path'],$localOnly['xml_sha'],$localOnly['draft'],$localOnly['was_saved']);
    $localOnly['state']='running';
    $localOnly['case']['without_edo']=$exchange['status']==='not_connected';
    $localOnly['case']['boxes']=null;
    $legacyBody=Support::decode($localOnly['case']['sale_body']);
    unset($legacyBody[YakovlevClosingSale::WITHOUT_VAT]);
    $localOnly['case']['sale_body']=OnecMapping::json($legacyBody);
    $localProvider=new YakovlevClosingDocuments($onec,static fn()=>throw new LogicException('Unexpected Diadoc write.'));
    $localProvider->issue($localOnly,[],$persist);
    closingCheck($localOnly['state']==='onec_only' && $localOnly['number']==='1235' && isset($localOnly['edo_reason'])
        && count($documents)===2 && $documents[$localOnly['upd']]['Posted'] && count($drafts)===1
        && $documents[$localOnly['sale']]['ДокументБезНДС']===false,
        'resuming an older case creates its realization with VAT enabled and no draft without exchange');
    unset($documents[$localOnly['sale']]['ДокументБезНДС'],$documents[$localOnly['upd']]['СчетФактураБезНДС']);
    $localProvider->rollback($localOnly,$persist);
    closingCheck($localOnly['state']==='rolled_back' && !$documents && count($drafts)===1,
        'older 1C records without the VAT flags can still be rolled back');

    foreach (['sale'=>'в реализации','upd'=>'в счёте-фактуре'] as $kind=>$label) {
        $vatDisabledOnPost=$kind;
        $failed=$localOnly;
        $failed['state']='running';
        try {
            $localProvider->issue($failed,[],$persist);
            throw new LogicException('Expected posting to stop on an incorrect VAT flag.');
        } catch (RuntimeException $error) {
            closingCheck($error->getCode()===409 && str_contains($error->getMessage(),'учёт НДС '.$label)
                && $failed['state']==='running' && count($documents)===($kind==='sale' ? 1 : 2),
                'a wrong VAT flag after posting blocks completion of '.$kind);
        }
        $localProvider->rollback($failed,$persist);
        closingCheck($failed['state']==='rolled_back' && !$documents && count($drafts)===1,
            'the allocated '.$kind.' can still be rolled back after a VAT readback failure');
    }
    $vatDisabledOnPost=null;

    $exchangeScenario='confirmed';
    $included=array_replace($basis,['includesTax'=>true,'lines'=>[array_replace($basis['lines'][0],['price'=>'105.00'])]]);
    $erpAmount=(new ReflectionMethod(UpdReleaseBasis::class,'onErpAmount'))->invoke(null,$basis,'104.98',null);
    foreach ([
        [UpdReleaseBasis::onPayment($basis,'104.97'),'104.97','99.97','partial payment amount'],
        [$basis+['received_amount'=>'104.97'],'105.00','100.00','invoice amount after partial payment'],
        [$included,'105.00','100.00','VAT included in price'],
        [$erpAmount,'104.98','99.98','approved ERP amount'],
        [$basis+['received_amount'=>'0.00'],'105.00','100.00','invoice approved with zero bank receipts'],
    ] as [$choice,$gross,$net,$label]) {
        $operation=$intent;
        unset($operation['xml_path'],$operation['xml_sha'],$operation['draft'],$operation['was_saved']);
        $operation=array_replace($operation,['state'=>'running','sale'=>Support::uuid(),'upd'=>Support::uuid(),
            'operation'=>Support::uuid(),'basis'=>$choice]);
        $expected=YakovlevClosingSale::body($operation,$choice,['ВалютаДокумента_Key'=>$currency],[$item=>$sample]);
        $operation['case']['sale_body']=OnecMapping::json($expected);
        $operation['case']['lines']=[array_replace($choice['lines'][0],['unit'=>'362','price'=>$net])];
        $operationOnec=new YakovlevSandbox(['username'=>'fixture','password'=>'fixture'],$item,1,exchange:$onecExchange,
            reference:['rent'=>true],closing:array_replace($scope,['sale'=>$operation['sale'],'upd'=>$operation['upd']]));
        $operationProvider=new YakovlevClosingDocuments($operationOnec,static fn(string $month,Closure $work):mixed=>$work($api));
        $operationProvider->issue($operation,[],$persist);
        $rendered=base64_decode($drafts[$operation['operation']]['Entities'][0]['Content']['Data'],true);
        $xml=simplexml_load_string($rendered,SimpleXMLElement::class,LIBXML_NONET);
        $table=$xml->Документ->ТаблСчФакт;
        $sale=$documents[$operation['sale']];
        closingCheck($operation['state']==='saved' && $sale['СуммаДокумента']===$gross
            && $sale['СуммаВключаетНДС']===$choice['includesTax'] && $sale['ДокументБезНДС']===false
            && $sale['Услуги'][0]['Сумма']===($choice['includesTax'] ? $gross : $net)
            && $documents[$operation['upd']]['СчетФактураБезНДС']===false
            && (string)$table->ВсегоОпл['СтТовУчНалВсего']===$gross
            && (string)$table->СведТов['СтТовБезНДС']===$net
            && (string)$table->СведТов->СумНал->СумНал==='5.00',
            $label.' uses the same totals in 1C and Diadoc XML');
        $operationProvider->rollback($operation,$persist);
    }
} finally {
    if (is_file($journal)) unlink($journal);
}
