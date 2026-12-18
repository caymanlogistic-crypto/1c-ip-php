<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Integrations\{Config,OnecMapping,Support,YakovlevDiadocApi,YakovlevImport,YakovlevSandbox};
use Modules\Rental\{DirectoryDetails,FixedRentInvoiceHistory,InvoiceBatch,InvoiceBatchCard,JanuaryRentBilling,RentInvoiceOnec,
    RentInvoiceRelease,Service,YakovlevInvoiceCoverage};

set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,$error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});

function expectRelease(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db=DB::pdo();
expectRelease(PHP_SAPI==='cli' && !getenv('APP_STAND')
    && $db->query('SELECT DATABASE()')->fetchColumn()==='ip_ya_php_scratch_rent_batch',
    'Use a disposable fixture database seeded by invoice-batch-archive.php --browser-fixture.');
$id=901042;
$mode=$argv[1]??'edo';
$manual=in_array($mode,['individual','manual-company','no-exchange'],true);
$lease=$db->query('SELECT * FROM contracts WHERE id=901042')->fetch();
expectRelease(($lease['number'] ?? '')==='УЧ-142','Seed the isolated №142 fixture first.');
$role=$mode==='manual-company'?'admin':'accountant';
$user=(int)$db->query("SELECT id FROM users WHERE username='rent-batch-".$role."'")->fetchColumn();
$_SESSION=['user_id'=>$user,'auth_version'=>(int)Auth::activeUser($user)['auth_version']];
$actor=Auth::user();
$history=InvoiceBatch::archiveHistory($db,[$lease])[$id];
$december=array_values(array_filter($history,static fn(array $i): bool=>isset($i['periods']['2026-12'])))[0];
$partyRef=$december['party_ref'];
$contractRef=$december['contract_ref'];
$sample=$december['reference'];
$partyId=(int)$lease['party_id'];
$identity=['inn'=>'7700000010','kpp'=>'770001001','edo_id'=>'2BM-7700000010-770001001-20261101000000000'];
$db->prepare("UPDATE parties SET inn=?,kpp=?,edo_id=?,edo='Диадок' WHERE id=?")->execute([...array_values($identity),$partyId]);
$tenant=$db->query('SELECT name FROM parties WHERE id='.$partyId)->fetchColumn();
if ($mode==='individual') {
    DirectoryDetails::store($db,'parties',$partyId,['party_type'=>'person']);
    $db->prepare("UPDATE parties SET inn='770000001010',kpp='',edo_id='',edo='' WHERE id=?")->execute([$partyId]);
}
if ($mode==='manual-company') {
    $db->prepare("UPDATE parties SET edo_id='',edo='' WHERE id=?")->execute([$partyId]);
}
$db->exec("INSERT INTO organization(id,name,inn,vat,source_json) VALUES(1,'ИП Учебный','390613939405',5,'{}')");
$db->exec("INSERT INTO organization_bank_accounts(id,organization_id,bank,account,bik,correspondent_account,is_primary,source_json)
    VALUES(901001,1,'Учебный банк','40802810000000000001','044525593','30101810200000000593',1,'{}')");

[$item,$currency,$bank,$oldBank,$bankDirectory,$header]=array_map(static fn()=>Support::uuid(),range(1,6));
$org=OnecMapping::ORGANIZATION;
$make=static fn(string $ref,array $fields): array=>$fields+['Ref_Key'=>$ref,'DeletionMark'=>false,'DataVersion'=>'AA==','IsFolder'=>false];
$rows=[
    $item=>$make($item,['Услуга'=>true]),
    $org=>$make($org,['ИНН'=>'390613939405']),
    $partyRef=>$make($partyRef,['ИНН'=>$mode==='individual'?'':$identity['inn'],
        'КПП'=>$mode==='individual'?'':$identity['kpp'],'НаименованиеПолное'=>$tenant]),
    $currency=>$make($currency,['Code'=>'643']),
    $bank=>$make($bank,['НомерСчета'=>'40802810000000000001','Банк_Key'=>$bankDirectory,'Валютный'=>false,
        'ВалютаДенежныхСредств_Key'=>$currency,'Owner'=>$org,'Owner_Type'=>'StandardODATA.Catalog_Организации']),
    $bankDirectory=>$make($bankDirectory,['Code'=>'044525593','КоррСчет'=>'30101810200000000593']),
    $header=>$make($header,[]),
    $contractRef=>$make($contractRef,['Owner_Key'=>$partyRef,'Организация_Key'=>$org,'ВалютаВзаиморасчетов_Key'=>$currency,
        'ВидДоговора'=>'СПокупателем','Номер'=>($mode==='individual'?'Договор аренды апартаментов №':'').$lease['number'],
        'Дата'=>$lease['document_date'].'T00:00:00']),
    $sample=>$make($sample,['Posted'=>true,'ДоговорКонтрагента_Key'=>$contractRef,'Контрагент_Key'=>$partyRef,
        'Организация_Key'=>$org,'ВалютаДокумента_Key'=>$currency,'СтруктурнаяЕдиница_Key'=>$oldBank,
        'ЗаголовокСчета_Key'=>$header,'ОрганизацияПолучатель_Key'=>$org,
        'Услуги'=>[['Номенклатура_Key'=>$item,'СтавкаНДС'=>'НДС5','Содержание'=>'Аренда офиса за декабрь 2026 г.']]]),
];
$created=0;
$posted=0;
$createdKey=null;
$exchange=static function(string $method,string $url,array $headers,?array $body) use
    (&$rows,&$created,&$posted,&$createdKey,$make,$bank): array {
    $path=rawurldecode(parse_url($url,PHP_URL_PATH));
    preg_match("/\(guid'([a-f0-9-]+)'\)/",$path,$matches);
    $key=$matches[1]??'';
    if ($method==='GET') return isset($rows[$key]) ? [200,$rows[$key]] : [404,[]];
    expectRelease($method==='POST' && str_contains($path,'Document_СчетНаОплатуПокупателю'),'Only the customer invoice may be written.');
    if (str_ends_with($path,'/Post')) {
        expectRelease(isset($rows[$key]) && $key===$createdKey && !$rows[$key]['Posted'],'Posting must target the existing invoice once.');
        $rows[$key]['Posted']=true;
        $rows[$key]['DataVersion']='BA==';
        $posted++;
        return [503,[]]; // The posting completed despite the lost response.
    }
    $line=$body['Товары'][0];
    expectRelease($body['СтруктурнаяЕдиница_Key']===$bank && $body['СуммаДокумента']->decimal==='300000.00'
        && $line['Сумма']->decimal==='285714.29' && $line['СуммаНДС']->decimal==='14285.71'
        && YakovlevInvoiceCoverage::period($line['Содержание'],'2026-12-18')===['2027-01','2027-01-01','2027-01-31'],
        '1C must receive the current bank and the January coverage, net, VAT and gross without changing a kopeck.');
    $createdKey=$body['Ref_Key'];
    $rows[$createdKey]=Support::decode(OnecMapping::json($body))+$make($createdKey,['Posted'=>false,'Number'=>'АЯИП-009142']);
    $created++;
    return [503,[]]; // The invoice was stored despite the lost response.
};

$sender=YakovlevDiadocApi::SELLER_BOX;
$recipient=Support::uuid();
$draftPosts=0;
$drafts=[];
$pdf=null;
$diadocCalls=0;
$diadoc=static function(Closure $work) use ($mode,$identity,$sender,$recipient,&$posted,&$draftPosts,&$drafts,&$pdf,&$diadocCalls): mixed {
    $diadocCalls++;
    expectRelease(!in_array($mode,['individual','manual-company'],true),'Manual PDF must not contact Diadoc.');
    $exchange=static function(string $method,string $url,array $headers,?string $body) use
        ($mode,$identity,$sender,$recipient,&$posted,&$draftPosts,&$drafts,&$pdf): array {
        parse_str(parse_url($url,PHP_URL_QUERY) ?? '',$query);
        switch(parse_url($url,PHP_URL_PATH)) {
            case '/connect/token':
                return [200,['token_type'=>'Bearer','access_token'=>'training']];
            case '/GetMyOrganizations':
                return [200,['Organizations'=>[['Inn'=>'390613939405','FnsParticipantId'=>'2BM-390613939405-20260827001234567',
                    'Boxes'=>[['BoxIdGuid'=>$sender]]]]]];
            case '/V3/GetCounteragents':
                if ($mode==='no-exchange') return [200,['TotalCount'=>0]];
                if ($mode==='unavailable') return [503,[]];
                return [200,['TotalCount'=>1,'Counteragents'=>[['CurrentStatus'=>'IsMyCounteragent','Organization'=>[
                    'Inn'=>$identity['inn'],'Kpp'=>$identity['kpp'],'FnsParticipantId'=>$identity['edo_id'],'IsActive'=>true,
                    'Boxes'=>[['BoxIdGuid'=>$recipient]],
                ]]]]];
            case '/V3/PostMessage':
                $request=Support::decode($body);
                $attachment=$request['DocumentAttachments'][0];
                $bytes=base64_decode($attachment['SignedContent']['Content'],true);
                expectRelease($posted===1 && $method==='POST' && $request['IsDraft']===true
                    && $request['FromBoxId']===$sender && $request['ToBoxId']===$recipient
                    && count($request['DocumentAttachments'])===1 && $attachment['NeedRecipientSignature']===false
                    && str_starts_with($bytes,'%PDF-'),'Only one unsigned PDF of the posted invoice may enter the sender drafts.');
                $draftPosts++;
                $operation=$query['operationId'];
                if (isset($drafts[$operation])) {
                    expectRelease($bytes===$pdf,'A retry must submit precisely the original PDF.');
                    return [200,$drafts[$operation]];
                }
                $pdf=$bytes;
                $drafts[$operation]=['IsDraft'=>true,'FromBoxId'=>$sender,'ToBoxId'=>$recipient,'MessageId'=>Support::uuid(),
                    'Entities'=>[['EntityType'=>'Attachment','FileName'=>$attachment['Metadata'][0]['Value'],
                        'NeedRecipientSignature'=>false,'Content'=>['Data'=>$attachment['SignedContent']['Content']]]]];
                return [503,[]]; // Diadoc accepted the draft, but the ID was lost.
            case '/V6/GetMessage':
                foreach ($drafts as $draft) if ($draft['MessageId']===$query['messageId']) return [200,$draft];
                return [404,[]];
            default:
                throw new LogicException('Unexpected Diadoc method or endpoint.');
        }
    };
    $class=new ReflectionClass(YakovlevDiadocApi::class);
    $api=$class->newInstanceWithoutConstructor();
    $class->getConstructor()->invoke($api,['refresh_token'=>'training'],
        APP_ROOT.'/private/integrations/yakovlev-rental-drafts.json',$exchange,true);
    $class->getMethod('authorize')->invoke($api);
    return $work($api);
};

$checks=0;
$competingInvoice=true;
$release=new RentInvoiceRelease($db,[
    'issued'=>'2026-12-18',
    'settings'=>['bank_account'=>$bank,'contracts'=>[$id=>['sample'=>$sample,'item'=>$item,'contract'=>$contractRef]
        +($mode==='manual-company'?['manual_pdf'=>true]:[])]],
    'onec'=>static fn(int $id,string $key,int $actor): RentInvoiceOnec=>new RentInvoiceOnec(new YakovlevSandbox(
        [],$item,$actor,exchange:$exchange,closing:['invoice'=>$key,'rent_invoice'=>true])),
    'diadoc'=>$diadoc,
    'assert_available'=>static function(PDO $db,array $contract,array $months,string $own) use (&$checks,&$competingInvoice): void {
        FixedRentInvoiceHistory::assertCurrent($db,$contract,$months,$own);
        if ($competingInvoice) throw new RuntimeException('В 1С уже есть счёт за январь.',409);
        $checks++;
    },
]);
$period=JanuaryRentBilling::PERIOD;
$plan=InvoiceBatch::row($db,$lease,$period,[],$history,$release->issued());
expectRelease($release->question($plan)===null,'The existing verified EDI identity must be sufficient for the January draft.');
$input=['period'=>$period,'confirmed'=>'1','choices'=>[$id=>$plan['token']],'command_key'=>Support::uuid()];
$result=DB::transaction(static fn(PDO $db): array=>InvoiceBatch::save($db,$actor,$input,$release));
expectRelease($result['release_contracts']===[$id] && $result['invoice_ids']===[],'Reservation must not create an ERP-only invoice.');
try {
    DB::transaction(static fn(PDO $db): array=>InvoiceBatch::save($db,$actor,$input,$release));
    throw new LogicException('Expected to block a second reservation.');
} catch (RuntimeException $error) {
    expectRelease($error->getCode()===409 && str_contains($error->getMessage(),'уже есть операция'),'A second command may not create another operation.');
}
$job=$release->run($id);
if ($mode==='unavailable') {
    expectRelease($job['state']==='queued' && !$created && !$draftPosts && empty($job['manual_pdf']),
        'A connection failure cannot be interpreted as absence of EDI.');
    $_GET=['period'=>$period,'issue'=>'1'];
    $html=InvoiceBatchCard::page();
    expectRelease(str_contains($html,'name="contract_ids[]" value="'.$id.'"')
        && str_contains($html,'form="january-resume">Продолжить выпуск'),'The pending operation must use the common footer.');
    $resume=['period'=>$period,'command_key'=>Support::uuid(),'contract_ids'=>[(string)$id,(string)$id]];
    $continued=Service::command(RentInvoiceRelease::RESUME,$resume);
    expectRelease($continued['release_contracts']===[$id]
        && Service::command(RentInvoiceRelease::RESUME,$resume)==$continued,
        'The common continue action must preserve exactly one operation per contract.');
    echo "Unavailable EDI: no provider writes; job remains queued.\n";
    exit;
}
expectRelease($job['state']==='queued' && $created===0 && !$drafts
    && $job['question']==='В 1С уже есть счёт за январь.',
    'A fresh conflict in 1C must stop the reserved job before any provider write.');
$competingInvoice=false;
$job=$release->run($id);
expectRelease($job['state']==='creating' && $created===1 && $posted===0 && !$drafts,
    'A lost 1C create response must retain the original GUID. '.($job['question'] ?? ''));
$job=$release->run($id);
expectRelease($job['state']==='posting' && $created===1 && $posted===1 && !$drafts,
    'A repeat finds the same invoice and the lost posting response permits no second write. '.($job['question'] ?? ''));
$job=$release->run($id);
if ($manual) {
    expectRelease($job['state']==='manual_pdf' && RentInvoiceRelease::complete($job) && isset($job['invoice_id'])
        && $created===1 && $posted===1 && !$draftPosts && !$drafts
        && str_starts_with(file_get_contents(Config::store()->verifiedPath($job['pdf'])),'%PDF-'),
        'Manual delivery must retain the posted 1C invoice and the verified PDF, without a draft. '.($job['question']??''));
    $calls=$diadocCalls;
    $release->run($id);
    expectRelease($created===1 && $posted===1 && $draftPosts===0 && $diadocCalls===$calls,
        'A completed manual invoice must not be reissued.');
    expectRelease(RentInvoiceRelease::resume($db,$actor,['contract_ids'=>[(string)$id]])['release_contracts']===[],
        'The common continue action must exclude completed invoices.');
    $invoice=Service::get($db,'invoices',$job['invoice_id']);
    $saved=RentInvoiceRelease::manualInvoicePdf($db,$invoice);
    expectRelease(hash('sha256',$saved['bytes'])===basename($job['pdf']),'The manual download must be the same stored PDF.');
    $_GET=['period'=>$period,'issue'=>'1'];
    expectRelease(str_contains(InvoiceBatchCard::page(),'Скачать PDF'),'Manual PDF must be available from the release window.');
    echo "Manual delivery ($mode): one 1C invoice, one posting, downloadable PDF, zero drafts.\n";
    exit;
}
expectRelease($job['state']==='drafting' && isset($job['invoice_id']) && $posted===1 && count($drafts)===1,
    'A lost draft response must retain the operation and PDF after the posted invoice was read back. '.($job['question'] ?? ''));
$job=$release->run($id);
expectRelease($job['state']==='draft' && $draftPosts===2 && count($drafts)===1
    && array_key_first($drafts)===$job['key'] && $checks===2,'A retry needs the same Diadoc operation ID and never creates another draft.');
$release->run($id);
expectRelease($created===1 && $posted===1 && $draftPosts===2,'Repeating a completed job must produce zero calls that write to either provider.');
$invoice=Service::get($db,'invoices',$job['invoice_id']);
$count=$db->query("SELECT COUNT(*) FROM invoices WHERE contract_id=901042 AND period='2027-01'")->fetchColumn();
expectRelease((int)$count===1 && $invoice['number']==='АЯИП-009142' && $invoice['due']===$plan['documents'][0]['quote']['due']
    && ($invoice['amount']==='300000.00') && hash('sha256',$pdf)===basename($job['pdf']),
    'ERP must contain one posted-source invoice and retain the same PDF as Diadoc.');
$_GET=['period'=>$period];
$page=InvoiceBatchCard::page();
expectRelease(substr_count($page,'Выставлен счёт АЯИП-009142')===1 && str_contains($page,'PDF сохранён в черновиках Диадока.'),
    'The registry must show one confirmed invoice and its draft before the archive refresh.');
$capture=['kind'=>'invoices','fields'=>['record'=>$rows[$createdKey]]];
$original=YakovlevImport::normalize($capture);
$raw=Support::json($capture);
$db->prepare("INSERT INTO external_documents
    (id,provider,source_id,account_id,document_date,number,title,amount,status,raw_sha256,raw_path,batch_id)
    VALUES(?,?,?,?,?,?,?,?,?,?,?,?)")->execute([Support::uuid(),YakovlevImport::PROVIDER,$original['source_id'],'invoices',
        $original['document_date'],$original['number'],'Учебный счёт',$original['amount'],$original['status'],
        hash('sha256',$raw),Config::store()->put('invoice-fixture',$raw),Support::uuid()]);
$archived=InvoiceBatch::archivedInvoices($db,[$lease],$period);
expectRelease(($archived[$id][$createdKey]['id'] ?? null)===$job['invoice_id']
    && substr_count(InvoiceBatchCard::page(),'Выставлен счёт АЯИП-009142')===1,
    'The archive refresh must attach the original to the same ERP invoice.');
$manager=(int)$db->query("SELECT id FROM users WHERE username='rent-batch-manager'")->fetchColumn();
$_SESSION=['user_id'=>$manager,'auth_version'=>(int)Auth::activeUser($manager)['auth_version']];
try {
    $release->run($id);
    throw new LogicException('Expected to deny a manager.');
} catch (RuntimeException $error) {
    expectRelease($error->getCode()===403,'Only a finance user may run or continue the release.');
}
echo 'January №142: 1 ERP invoice, 1 1C create, 1 1C posting, 1 Diadoc draft, no sends; PDF '.Config::store()->verifiedPath($job['pdf']).PHP_EOL;
