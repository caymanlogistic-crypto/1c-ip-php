<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\{Config,OnecMapping,Support,YakovlevClosingDocuments,YakovlevClosingSale,YakovlevDiadocApi,YakovlevReferenceDocuments,YakovlevSandbox};
use Modules\Rental\{Importer,Service,VariableExpenseUpd};

function check(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$db=DB::pdo();
check(PHP_SAPI==='cli' && !getenv('APP_STAND') && !getenv('IPPHP_ALLOW_EXTERNAL')
    && $db->query('SELECT DATABASE()')->fetchColumn()==='ip_ya_php_scratch_variable_expenses_test',
    'Use the isolated variable-expense fixture database.');

$invoices=[];
foreach (['140','162','164','113','154-Ф','155','139','144','137'] as $index=>$number) {
    $invoices[]=['key'=>Support::uuid(),'number'=>$number,'party'=>$index+1,
        'invoice'=>['number'=>'TEST-'.($index+1)],'state'=>'complete','data'=>['confirmed'=>true]];
}
$invoices[6]['state']='rolled_back';
$invoices[7]['state']='failed'; // Invoice exists even if its PDF draft failed.
unset($invoices[8]['invoice']);
check(array_column(VariableExpenseUpd::selection($invoices,[],'mass'),'number')===['140','162','164','155','144'],
    'Only issued organization invoices are eligible, including manual PDF and a failed invoice draft.');
check(count(VariableExpenseUpd::selection($invoices,[],'five'))===5
    && !VariableExpenseUpd::selection($invoices,[$invoices[0]['key']=>['state'=>'failed']],'five'),
    'Five distinct counterparties, with a reserved invoice continued through its original job.');
check(!VariableExpenseUpd::selection($invoices,[],'one',4)
    && array_column(VariableExpenseUpd::selection($invoices,[],'one',3),'number')===['164'],'Single selection uses the same exclusions.');
$firstKey=$invoices[0]['key'];
check(array_column(VariableExpenseUpd::selection($invoices,[$firstKey=>['state'=>'rolled_back']],'one',1),'number')===['140'],
    'A successfully rolled back UPD can be released again against the original payment invoice.');
check(!VariableExpenseUpd::resumeTargets($invoices,[$firstKey=>['state'=>'failed','rollback'=>true]]),
    'A failed rollback must not continue as a release.');
check(VariableExpenseUpd::closingDate(['166Н/16'=>range(1,4)])==='2026-11-04'
    && VariableExpenseUpd::closingDate(['166Н/16'=>range(5,30)])==='2026-11-30'
    && VariableExpenseUpd::closingDate(['room A'=>range(1,11),'room B'=>range(5,10)])==='2026-11-11',
    'Document dates follow the last included day across each invoice’s rooms.');

$db->beginTransaction();
try {
    $db->prepare('INSERT INTO users(username,name,password_hash,role) VALUES(?,?,?,?)')
        ->execute(['test-upd-manager','Менеджер','unused','manager']);
    $_SESSION=['user_id'=>(int)$db->lastInsertId(),'auth_version'=>1];
    foreach ([VariableExpenseUpd::START,VariableExpenseUpd::ROLLBACK] as $action) {
        try {
            Service::command($action,['month'=>'2026-11','mode'=>'mass','command_key'=>bin2hex(random_bytes(16))]);
            throw new RuntimeException('Managers cannot reserve this queue.');
        } catch (RuntimeException $error) {
            check($error->getCode()===403,'Only finance roles can reserve the queue.');
        }
    }

    $partyId=999990;
    $db->prepare('INSERT INTO parties(id,name,inn,kpp,legal_address,source_json) VALUES(?,?,?,?,?,JSON_OBJECT())')
        ->execute([$partyId,'ООО Учебное','1234567890','123456789','Учебный адрес']);
    $item=Support::uuid();
    $second=Support::uuid();
    $unit=Support::uuid();
    $heatUnit=Support::uuid();
    $contract=Support::uuid();
    $party=Support::uuid();
    $currency=Support::uuid();
    $invoice=Support::uuid();
    $sale=Support::uuid();
    $upd=Support::uuid();
    $sample=Support::uuid();
    $active=['DeletionMark'=>false,'IsFolder'=>false,'DataVersion'=>'WzE='];
    $accounts=['Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы','Субконто'=>Support::uuid(),
        'СчетДоходов_Key'=>Support::uuid(),'СчетРасходов_Key'=>Support::uuid(),'СчетУчетаНДСПоРеализации_Key'=>Support::uuid()];
    $rows=[
        $contract=>['Номер'=>'140','Дата'=>'2026-01-15T00:00:00','Закрыт'=>true,'ВидДоговора'=>'СПокупателем',
            'Owner_Key'=>$party,'Организация_Key'=>OnecMapping::ORGANIZATION,'ВалютаВзаиморасчетов_Key'=>$currency],
        $party=>['ИНН'=>'1234567890','КПП'=>'123456789','ЮридическоеФизическоеЛицо'=>'ЮридическоеЛицо','НаименованиеПолное'=>'ООО Учебное'],
        $currency=>['Code'=>'643'],
        $item=>['Code'=>'TEST-1','Услуга'=>true,'ЕдиницаИзмерения_Key'=>$heatUnit],
        $second=>['Code'=>'TEST-2','Услуга'=>true,'ЕдиницаИзмерения_Key'=>$unit],
        $unit=>['Code'=>'113'],
        $heatUnit=>['Code'=>'1','Description'=>'Гкал'],
        $sample=>['Posted'=>true,'Date'=>'2026-10-25T00:00:00','ДоговорКонтрагента_Key'=>$contract,'ВидОперации'=>'Услуги',
            'Организация_Key'=>OnecMapping::ORGANIZATION,'ВалютаДокумента_Key'=>$currency,
            'СчетУчетаРасчетовСКонтрагентом_Key'=>Support::uuid(),'СчетУчетаРасчетовПоАвансам_Key'=>Support::uuid(),
            'Услуги'=>array_map(static fn(string $id):array=>['Номенклатура_Key'=>$id,'СтавкаНДС'=>'НДС5']+$accounts,[$item,$second])],
    ];
    foreach ($rows as $ref=>&$row) $row+=['Ref_Key'=>$ref]+$active;
    unset($row);

    $source=['Ref_Key'=>$invoice,'Контрагент_Key'=>$party,'ДоговорКонтрагента_Key'=>$contract,
        'ВалютаДокумента_Key'=>$currency,'СуммаВключаетНДС'=>false,'СуммаДокумента'=>'2041.11','Товары'=>[
            ['Номенклатура'=>$item,'Содержание'=>'Отопление · 1–4 ноября','Количество'=>'0.483','Цена'=>'3374.46',
                'Сумма'=>'1629.86','СуммаНДС'=>'81.49','СтавкаНДС'=>'НДС5'],
            ['Номенклатура'=>$second,'Содержание'=>'Водоснабжение · 1–4 ноября','Количество'=>'2.000','Цена'=>'157.03',
                'Сумма'=>'314.06','СуммаНДС'=>'15.70','СтавкаНДС'=>'НДС5'],
        ]];
    $current=VariableExpenseUpd::basis($source);
    $readback=$db->prepare("SELECT JSON_EXTRACT(?,'$')");
    $readback->execute([Importer::json($current)]);
    $saved=json_decode($readback->fetchColumn(),true,flags:JSON_THROW_ON_ERROR);
    check($saved!==$current && VariableExpenseUpd::basis($source,$saved)===$current,
        'Retry accepts the same invoice after MySQL reorders JSON object keys.');
    $changedQuantity=$source;
    $changedQuantity['Товары'][0]['Количество']='0.484';
    $changedOrder=$source;
    $changedOrder['Товары']=array_reverse($source['Товары']);
    foreach ([$changedQuantity,$changedOrder] as $changed) {
        try {
            VariableExpenseUpd::basis($changed,$saved);
            throw new RuntimeException('Retry must reject changed quantities and order of lines.');
        } catch (RuntimeException $error) {
            check($error->getCode()===409,'Invoice changes must remain blocked.');
        }
    }
    $writes=[];
    $attempt=static function(string $method,string $url,array $headers,?array $body)use(&$rows,&$writes,$sample,$active):array {
        $path=rawurldecode(parse_url($url,PHP_URL_PATH));
        preg_match("~/([^/()]+)(?:\\(guid'([a-f0-9-]+)'\\))?(?:/(Post|Unpost))?$~u",$path,$match);
        $ref=($match[2] ?? '') ?: ($body['Ref_Key'] ?? null);
        if ($method==='GET') {
            if ($ref) return isset($rows[$ref]) ? [200,$rows[$ref]] : [404,null];
            $values=$match[1]==='Document_РеализацияТоваровУслуг' ? [$rows[$sample]] : [];
            return [200,['value'=>$values,'odata.count'=>count($values)]];
        }
        $writes[]=[$method,$ref];
        if (isset($match[3])) {
            $rows[$ref]['Posted']=$match[3]==='Post';
            return [204,null];
        }
        if ($method==='DELETE') {
            unset($rows[$ref]);
            return [204,null];
        }
        if ($method==='PATCH') {
            $rows[$ref]=array_replace($rows[$ref],$body);
            return [204,null];
        }
        check(!isset($rows[$ref]),'Do not recreate an existing reference.');
        $rows[$ref]=Support::decode(OnecMapping::json($body))+['Posted'=>false,'Number'=>'T-'.count($writes)]+$active;
        return [201,$rows[$ref]];
    };
    $seller=['name'=>'ИП Пример','inn'=>'390613939405','surname'=>'Примеров','given'=>'Иван','patronymic'=>'Иванович',
        'ogrnip'=>'326990000000010','registration'=>'01.01.2026','address'=>'Учебный адрес','okpo'=>'1234567890',
        'phone'=>'+70000000000','edo'=>'2BM-390613939405-202201010000000000001'];
    $payee=['inn'=>$seller['inn'],'bankDetails'=>['bank'=>'Учебный банк','bik'=>'222222222','account'=>str_repeat('2',20),
        'correspondent_account'=>str_repeat('2',20)]];
    $onec=new YakovlevSandbox([],$item,1,exchange:$attempt,reference:['rent'=>['seller'=>$seller]],closing:['sale'=>$sale,'upd'=>$upd]);
    $noDiadoc=static function():never {throw new RuntimeException('Manual delivery cannot contact Diadoc.');};
    $documents=new YakovlevClosingDocuments($onec,$noDiadoc);
    $intent=['date'=>'2026-11-04','month'=>'2026-11','sale'=>$sale,'upd'=>$upd,'expense_contract'=>1,'manual_pdf'=>true,
        'basis'=>VariableExpenseUpd::basis($source)];
    $intent['case']=$documents->prepareExpense($intent,$source,$partyId,$payee,[]);
    check(!$writes,'Preparation only reads source records and accounting templates.');
    $method=YakovlevClosingSale::ADVANCE_METHOD;
    $prepared=Support::decode($intent['case']['sale_body']);
    check($prepared[$method]==='НеЗачитывать','Variable-expense sales never offset advances.');
    $ordinaryIntent=$intent;
    unset($ordinaryIntent['expense_contract']);
    $ordinary=YakovlevClosingSale::body($ordinaryIntent,$intent['basis'],$source,[$item=>$rows[$sample],$second=>$rows[$sample]]);
    check($ordinary[$method]==='Автоматически','Fixed rent keeps automatic offset of advances.');

    $prepared[$method]='Автоматически';
    $intent['case']['sale_body']=Support::json($prepared);
    $legacy=$intent;
    $documents->issue($intent,[],static function():void {});
    check($intent['state']==='onec_only' && !isset($intent['draft']) && $rows[$sale]['Posted'] && $rows[$upd]['Posted']
        && $rows[$sale]['СчетНаОплатуПокупателю_Key']===$invoice && $rows[$upd]['ДокументОснование']===$sale,
        'Manual route creates and conducts the linked realization and issued invoice without EDO.');
    check(count($rows[$sale]['Услуги'])===2 && $rows[$sale]['Услуги'][0]['Количество']==='0.483'
        && $rows[$sale]['Услуги'][0]['Цена']==='3374.46' && $rows[$upd]['СуммаДокумента']==='2041.11',
        'The issued invoice lines, quantity, tariff and total survive the 1C write and read-back.');
    check($rows[$sale][$method]==='НеЗачитывать' && Support::decode($intent['case']['sale_body'])[$method]==='НеЗачитывать',
        'An older queued plan is corrected before creating the sale and the exact setting survives 1C read-back.');
    $count=count($writes);
    $rows[$sale][$method]='Автоматически';
    try {
        $documents->issue($legacy,[],static function():void {});
        throw new RuntimeException('Existing sale with an automatic offset must be blocked.');
    } catch (RuntimeException $error) {
        check($error->getCode()===409 && str_contains($error->getMessage(),'Аванс не зачитывается') && count($writes)===$count,
            'An existing sale with the old mode requires correction in 1C without a write or a duplicate.');
    }
    $rows[$sale][$method]='НеЗачитывать';
    $documents->issue($intent,[],static function():void {});
    check(count($writes)===$count,'Repeat with existing posted 1C references performs no write.');

    $link='СчетНаОплатуПокупателю_Key';
    foreach ($rows[$sale]['Услуги'] as &$service) $service[$link]='00000000-0000-0000-0000-000000000000';
    unset($service);
    $expected=(new ReflectionMethod(YakovlevClosingDocuments::class,'saleBody'))->invoke(null,$intent['case']['sale_body']);
    $mixed=$rows[$sale];
    $mixed['Услуги'][0][$link]=$invoice;
    $wrongLine=$rows[$sale];
    $wrongLine['Услуги'][0][$link]=Support::uuid();
    $wrongHeader=array_replace($rows[$sale],[$link=>Support::uuid()]);
    check(YakovlevClosingSale::verify($rows[$sale],$expected,variableExpense:true)
        && !YakovlevClosingSale::verify($rows[$sale],$expected)
        && !YakovlevClosingSale::verify($mixed,$expected,variableExpense:true)
        && !YakovlevClosingSale::verify($wrongLine,$expected,variableExpense:true)
        && !YakovlevClosingSale::verify($wrongHeader,$expected,variableExpense:true),
        'Only variable expenses without advance offset accept the expected invoice solely in the header.');
    $documents->issue($intent,[],static function():void {});
    check(count($writes)===$count,'Reading the invoice link in the header does not recreate posted documents.');

    $intent['formed']='2026-12-09T15:00:00+03:00';
    $details=$intent['case'];
    $details['reference']['rent']['buyer']['edo']='2BM-1234567890-123456789-202601110000000000001';
    $xml=YakovlevReferenceDocuments::closingUpd($intent,$rows[$upd],$rows[$sale],$details);
    $document=new DOMDocument();
    check($document->loadXML($xml,LIBXML_NONET),'The XML must parse.');
    $xpath=new DOMXPath($document);
    check($document->documentElement->getAttribute('ВерсФорм')==='5.03'
        && $document->documentElement->firstElementChild->getAttribute('Функция')==='СЧФДОП'
        && $xpath->evaluate('string(//СведТов[1]/@ЦенаТов)')==='3374.46'
        && $xpath->evaluate('string(//СведТов[1]/@ОКЕИ_Тов)')==='233'
        && $xpath->evaluate('string(//ВсегоОпл/@СтТовУчНалВсего)')==='2041.11'
        && $xpath->evaluate('string(//СвСчФакт/@ДатаДок)')==='04.11.2026',
        'The shared rental XML format preserves the date, tariff and invoice total.');
    $sellerBox=['box'=>YakovlevDiadocApi::SELLER_BOX,'edo'=>$seller['edo'],'inn'=>$seller['inn']];
    $buyerBox=['box'=>Support::uuid(),'inn'=>'1234567890','kpp'=>'123456789','edo'=>$details['reference']['rent']['buyer']['edo']];
    $journal=APP_ROOT.'/private/integrations/yakovlev-expense-upd-drafts.json';
    check(!file_exists($journal),'The mocked exchange requires its own empty draft journal.');
    Config::key();
    $postedDrafts=0;
    $recycledDrafts=0;
    $message=null;
    $diadoc=YakovlevDiadocApi::local(journal:$journal,
        profile:['client_id'=>YakovlevDiadocApi::CLIENT,'client_secret'=>'fixture','refresh_token'=>'fixture'],
        exchange:static function(string $method,string $url,array $headers,?string $body)use(&$message,&$postedDrafts,&$recycledDrafts):array {
            $path=parse_url($url,PHP_URL_PATH);
            if ($path==='/connect/token') return [200,['token_type'=>'Bearer','access_token'=>'fixture']];
            if ($path==='/V3/GetDocuments') return [200,['Documents'=>[]]];
            if ($path==='/V6/GetMessage') return [200,$message];
            if ($method==='POST' && $path==='/RecycleDraft') {
                $message['DraftIsRecycled']=true;
                $recycledDrafts++;
                return [200,[]];
            }
            check($method==='POST' && $path==='/V3/PostMessage','Unexpected Diadoc request.');
            $data=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
            $attachment=$data['DocumentAttachments'][0];
            check($data['IsDraft']===true && count($data['DocumentAttachments'])===1
                && $attachment['TypeNamedId']==='UniversalTransferDocument' && !isset($attachment['SignedContent']['Signature']),
                'Only a single unsigned UPD draft may be created.');
            $postedDrafts++;
            $message=['IsDraft'=>true,'MessageId'=>Support::uuid(),'FromBoxId'=>$data['FromBoxId'],'ToBoxId'=>$data['ToBoxId'],
                'Entities'=>[['EntityId'=>Support::uuid(),'EntityType'=>'Attachment','AttachmentType'=>'UniversalTransferDocument',
                    'Content'=>['Data'=>$attachment['SignedContent']['Content']]]]];
            return [200,$message];
        });
    try {
        (new ReflectionMethod(YakovlevDiadocApi::class,'authorize'))->invoke($diadoc);
        $key=Support::uuid();
        $receipt=$diadoc->closingDraft($key,$sellerBox,$buyerBox,$xml);
        $again=$diadoc->closingDraft($key,$sellerBox,$buyerBox,$xml);
        check($receipt===$again && $postedDrafts===1,'The same release intent reuses the verified Diadoc draft.');
        $intent['case']['sale_body']=$legacy['case']['sale_body'];
        $intent['case']['boxes']=[$sellerBox,$buyerBox];
        $intent['operation']=$key;
        $intent['was_saved']=true;
        $intent['draft']=array_reverse($receipt,true);
        $rows[$invoice]=$source;
        $events=[];
        $progress=\Modules\Integrations\YakovlevTestProgress::recording(static function(array $event) use (&$events): void {
            $events[]=$event;
        });
        $onec->reportProgress($progress);
        $withDiadoc=new YakovlevClosingDocuments($onec,static fn(string $month,Closure $call)=>$call($diadoc),$progress);
        $before=count($writes);
        $originalMessage=$message;
        $changedLine=$rows[$sale]['Услуги'][0];
        $rows[$sale]['Услуги'][0]['Содержание']='Другая услуга';
        try {
            $withDiadoc->rollback($intent,static function():void {});
            throw new RuntimeException('A modified 1C sale must never be rolled back.');
        } catch (RuntimeException $error) {
            check($error->getCode()===409 && count($writes)===$before && !$recycledDrafts,'Modified 1C documents remain intact.');
        }
        $rows[$sale]['Услуги'][0]=$changedLine;
        foreach (['changed','sent'] as $edit) {
            $message=$originalMessage;
            if ($edit==='changed') $message['Entities'][0]['Content']['Data']=base64_encode('<changed/>');
            else $message['DraftIsTransformedToMessageIdList']=[Support::uuid()];
            try {
                $withDiadoc->rollback($intent,static function():void {});
                throw new LogicException('A changed or sent UPD must never be rolled back.');
            } catch (RuntimeException) {
                check(count($writes)===$before && !$recycledDrafts,'Changed and sent drafts block all 1C writes.');
            }
        }
        $message=$originalMessage;
        $intent['operation']=Support::uuid();
        try {
            $withDiadoc->rollback($intent,static function():void {});
            throw new LogicException('A previously confirmed draft requires its receipt.');
        } catch (RuntimeException $error) {
            check($error->getCode()===409 && count($writes)===$before && !$recycledDrafts,'Missing Diadoc receipt protects 1C.');
        }
        $intent['operation']=$key;
        $withDiadoc->rollback($intent,static function():void {});
        check($intent['state']==='rolled_back' && $recycledDrafts===1 && !isset($rows[$sale]) && !isset($rows[$upd]) && isset($rows[$invoice])
            && !in_array($invoice,array_column($writes,1),true),
            'Rollback deletes only the original draft and linked 1C closing records after the legacy advance correction clears service invoice links.');
        $notes=array_filter($events,static fn(array $event): bool=>$event['type']==='note');
        check(array_column($notes,'result','label')===[
            'Черновик УПД в Диадоке'=>'Активного черновика нет.',
            'Счёт-фактура'=>'В 1С отсутствует.',
            'Реализация'=>'В 1С отсутствует.',
        ],'Only confirmed rollback results appear in 1C and Diadoc progress.');
        $before=count($writes);
        $withDiadoc->rollback($intent,static function():void {});
        check(count($writes)===$before && $recycledDrafts===1,'Repeating a completed rollback has no external effect.');
    } finally {
        if (is_file($journal)) unlink($journal);
    }

    $profile=APP_ROOT.'/.local/onec-yakovlev-variable-expenses-2026-11.json';
    check(!file_exists($profile),'The queue fixture requires an empty expense profile.');
    file_put_contents($profile,Importer::json(['scope'=>'yakovlev-variable-expense-invoice-draft','month'=>'2026-11',
        'invoice_header'=>Support::uuid(),'contracts'=>[],'billing'=>[1=>[],2=>[]]]));
    try {
        putenv('APP_STAND=ui');
        $db->prepare('INSERT INTO users(username,name,password_hash,role) VALUES(?,?,?,?)')
            ->execute(['test-upd-accountant','Бухгалтер','unused','accountant']);
        $_SESSION=['user_id'=>(int)$db->lastInsertId(),'auth_version'=>1];
        $secondKey=$invoices[1]['key'];
        $jobs=[
            $firstKey=>array_replace($intent,['state'=>'complete','contract_number'=>'140']),
            $secondKey=>array_replace($intent,['state'=>'complete','contract_number'=>'162','expense_contract'=>2,'operation'=>Support::uuid()]),
        ];
        $queue=['key'=>Support::uuid(),'state'=>'finished','targets'=>[$secondKey],'jobs'=>$jobs];
        $fact=$db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)');
        $fact->execute(['rental_variable_expense_upd','2026-11',Importer::json($queue)]);
        $input=['month'=>'2026-11','batch'=>$queue['key'],'upd_targets'=>[$firstKey],'command_key'=>Support::uuid()];
        $command=Service::command(VariableExpenseUpd::ROLLBACK,$input);
        $queue=VariableExpenseUpd::current($db);
        check($queue['rollback'] && $queue['targets']===[$firstKey] && $queue['jobs'][$firstKey]['rollback']
            && empty($queue['jobs'][$secondKey]['rollback']) && $queue['jobs'][$secondKey]['state']==='complete',
            'The accountant can reserve a selected UPD from an older batch, preserving unselected documents.');
        check(Service::command(VariableExpenseUpd::ROLLBACK,$input)===$command,'The same command cannot reserve twice.');
        $queue['state']='finished';
        $queue['jobs'][$firstKey]['state']='rolled_back';
        $fact->execute(['rental_variable_expense_upd','2026-11',Importer::json($queue)]);
        $invoiceJobs=[1=>$invoices[0]+['room_days'=>['room'=>range(1,4)]],2=>$invoices[1]];
        VariableExpenseUpd::assertCanUndoInvoices($db,$invoiceJobs,[1]);
        try {
            VariableExpenseUpd::assertCanUndoInvoices($db,$invoiceJobs,[2]);
            throw new LogicException('A payment invoice with a live UPD cannot be rolled back.');
        } catch (RuntimeException $error) {
            check($error->getCode()===409,'Invoice rollback is blocked while its UPD exists.');
        }
        $fact->execute(['rental_variable_expense_issue','2026-11',Importer::json(['state'=>'finished','jobs'=>$invoiceJobs])]);
        $oldOperation=$queue['jobs'][$firstKey]['operation'];
        Service::command(VariableExpenseUpd::START,['month'=>'2026-11','batch'=>$queue['key'],'mode'=>'one','party'=>1,
            'command_key'=>Support::uuid()]);
        $queue=VariableExpenseUpd::current($db);
        check($queue['targets']===[$firstKey] && $queue['jobs'][$firstKey]['operation']!==$oldOperation
            && $queue['jobs'][$firstKey]['state']==='queued'
            && (bool)$db->query("SELECT 1 FROM rental_facts WHERE namespace='rental_variable_expense_upd_history'")->fetchColumn(),
            'Reissue starts from the same payment invoice, with new references and the previous rollback retained.');
    } finally {
        putenv('APP_STAND');
        unlink($profile);
    }
    echo "Variable expense UPD: release, rollback, access, reissue, XML and draft checks passed.\n";
} finally {
    unset($_SESSION);
    $db->rollBack();
}
