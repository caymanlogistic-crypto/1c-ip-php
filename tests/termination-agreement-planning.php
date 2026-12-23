<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Integrations\{Config,Registry,Support,YakovlevDiadocApi};
use Modules\Rental\{ApprovalRegistry, Availability, CustomerBookings, DirectoryScope, Evidence, FileOrder, FinalSettlement,
    DirectoryDetails, FinalSettlementCard, NativePacket, Occupancy, PacketEdoDelivery, ReconciliationRegistry, Service,
    TerminationAgreementEdo};

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR,$error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});

$db=DB::pdo();
$connection=$db->query('SELECT DATABASE() db,CURRENT_USER() account')->fetch();
$proof=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$connection['db'])
    || $connection['account']!==$connection['db'].'@127.0.0.1' || $proof['database']!==$connection['db']
    || empty($proof['isolated_test_data']) || str_replace('\\','/',$proof['app_root'])!==str_replace('\\','/',APP_ROOT)
    || getenv('IPPHP_ALLOW_EXTERNAL') || getenv('IPPHP_RENTAL_MAX_POSTCOMMIT')) {
    throw new RuntimeException('Verified isolated task DB required.');
}

function verify(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejected(Closure $operation,string $expected): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(),$expected),$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected refusal: '.$expected);
}

function useRole(PDO $db,string $role): void
{
    $q=$db->prepare('SELECT id,auth_version FROM users WHERE role=? AND active=1 ORDER BY id LIMIT 1');
    $q->execute([$role]);
    $row=$q->fetch();
    $_SESSION=['user_id'=>$row['id'],'auth_version'=>$row['auth_version']];
}

function day(int $days): string
{
    return (new DateTimeImmutable('today'))->modify(sprintf('%+d days',$days))->format('Y-m-d');
}

function draftFixture(PDO $db,int $id,string &$path,string $heading='Training lease termination'): string
{
    $file=bin2hex(random_bytes(16));
    $path=APP_ROOT.'/.local/documents/'.$file.'.pdf';
    $pdf=new Dompdf\Dompdf();
    $pdf->loadHtml('<!doctype html><meta charset="UTF-8"><h1>'.htmlspecialchars($heading).'</h1>');
    $pdf->render();
    file_put_contents($path,$pdf->output());
    $db->prepare('INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,\'contract\',?,1,?,?,?, ?,\'application/pdf\')')
        ->execute([$file,$id,FinalSettlement::DRAFT_FILE,'Учебный проект расторжения.pdf',basename($path),hash_file('sha256',$path)]);
    FileOrder::assign($db,$file);
    return $file;
}

function draftWord(PDO $db,int $id,string &$path): string
{
    $file=bin2hex(random_bytes(16));
    $path=APP_ROOT.'/.local/documents/'.$file.'.docx';
    $word=new PhpOffice\PhpWord\PhpWord();
    $word->addSection()->addText('Revised training lease termination');
    $word->save($path);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'contract',?,1,?,'Учебный проект расторжения.docx',?,?,'application/vnd.openxmlformats-officedocument.wordprocessingml.document')")
        ->execute([$file,$id,FinalSettlement::DRAFT_FILE,basename($path),hash_file('sha256',$path)]);
    FileOrder::assign($db,$file);
    return $file;
}

$paths=[];
$keep=in_array('--keep',array_slice($argv,1),true);
$db->beginTransaction();
try {
    $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE')->fetchColumn();
    $cadastre=null;
    foreach ($db->query('SELECT * FROM cadastre WHERE rentable=1 ORDER BY id') as $row) {
        if (DirectoryScope::realCadastre($row)) {
            $cadastre=$row['id'];
            break;
        }
    }
    verify($cadastre!==null,'An available cadastral fixture is required.');
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $old=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $new=$old+1;
    $object=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM rental_objects')->fetchColumn();
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Учебный прежний арендатор 80','{}'),(?,'Учебный будущий арендатор 81','{}')")
        ->execute([$party,$party+1]);
    $db->prepare("INSERT INTO rental_objects(id,name,type,cadastre_id,active,area,source_json)
        VALUES(?,'Учебный офис 8081','Офис',?,1,77.60,'{}')")->execute([$object,$cadastre]);
    $insert=$db->prepare('INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,finish_date,amount,status,signed,source_json)
        VALUES(?,?,?,?,?,?,?,10000,?,?,\'{}\')');
    $oldNumber='УЧ-80-'.$old;
    $newNumber='УЧ-81-'.$new;
    $insert->execute([$old,$oldNumber,$party,day(-60),day(-60),day(30),day(5),'reconciling',1]);
    $insert->execute([$new,$newNumber,$party+1,day(0),day(9),day(365),null,'accounting',0]);
    foreach ([[$old,day(-60),day(30)],[$new,day(9),day(365)]] as [$id,$from,$until]) {
        Occupancy::insert($db,'contract_objects',['contract_id'=>$id,'object_id'=>$object]);
        $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json) VALUES(?,?,?,?,10000,'{}')")
            ->execute([$id,$object,$from,$until]);
    }
    $prior=Service::get($db,'contracts',$old);
    $upcoming=Service::get($db,'contracts',$new);

    rejected(fn()=>CustomerBookings::checkActivation($db,$upcoming),'возврат помещения');
    CustomerBookings::checkActivation($db,$upcoming,futureLease:true);
    $planned=array_column(Availability::items(day(9),day(365),$new,futureLease:true),null,'id');
    verify($planned[$object]['available'],'The contract editor must allow the prospective office.');
    verify((int)Occupancy::leasesOn(day(0),$object)[$object]['id']===$old,'The outgoing tenant still occupies the office.');
    rejected(fn()=>Service::available($db,[$object],day(5),day(365),$new,futureLease:true),'возврат помещения');
    rejected(fn()=>Occupancy::assertPreviousReturn($db,$upcoming,$object,day(9)),'Подтвердите возврат');
    $db->prepare('UPDATE contracts SET finish_date=? WHERE id=?')->execute([day(-1),$old]);
    rejected(fn()=>CustomerBookings::checkActivation($db,$upcoming,futureLease:true),'возврат помещения');
    $db->prepare('UPDATE contracts SET finish_date=?,return_confirmed=? WHERE id=?')->execute([day(5),day(7),$old]);
    Occupancy::assertPreviousReturn($db,$upcoming,$object,day(9));
    rejected(fn()=>Occupancy::assertPreviousReturn($db,$upcoming,$object,day(6)),'Подтвердите возврат');
    $db->prepare('UPDATE contracts SET return_confirmed=NULL WHERE id=?')->execute([$old]);
    verify(Service::get($db,'contracts',$old)===$prior,'Planning must not change the outgoing agreement.');
    echo "PASS: future non-overlap, overlapping dates, overdue return, existing occupancy, handover guard.\n";

    useRole($db,'manager');
    $_GET=['flag'=>'termination','q'=>$oldNumber];
    verify(str_contains(ApprovalRegistry::page(),'Подготовить соглашение'),'Draft stage is missing in Approvals.');
    verify(!str_contains(ReconciliationRegistry::page(),'data-rental-url="/rental/contract?id='.$old.'"'),'The final queue still shows a future termination.');
    $path='';
    $file=draftFixture($db,$old,$path);
    $paths[]=$path;
    verify(Evidence::findLatest($db,'contract',$old,FinalSettlement::DRAFT_FILE)['id']===$file,'Draft file is unreadable.');
    $legalFile=bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        SELECT ?,'contract',?,1,'lawyer-file','Учебный договор.pdf',path,sha256,mime FROM rental_files WHERE id=?")
        ->execute([$legalFile,$new,$file]);
    useRole($db,'lawyer');
    $db->prepare("INSERT INTO rental_approvals(entity_type,entity_id,role,baseline_hash,file_id,actor_id)
        VALUES('contract',?,'lawyer',?,?,?)")->execute([$new,Evidence::approvalSignature($db,$new,$legalFile),$legalFile,Auth::user()['id']]);
    if ($keep) {
        $db->commit();
        echo 'Local demo IDs: '.$old.', '.$new.PHP_EOL;
        return;
    }
    useRole($db,'accountant');
    $preview=NativePacket::preview($db,'contract',$new,Auth::user());
    $input=['id'=>$new,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),
        'packet_confirmed'=>'1','expected_packet_hash'=>$preview['expected_packet_hash'],
        'counterparty_confirmed'=>'1','financial_confirmed'=>'1','document_confirmed'=>'1'];
    $db->prepare('UPDATE contracts SET finish_date=? WHERE id=?')->execute([day(9),$old]);
    rejected(fn()=>Service::command('contract.packet',$input),'возврат помещения');
    $db->prepare('UPDATE contracts SET finish_date=? WHERE id=?')->execute([day(5),$old]);
    $approved=Service::command('contract.packet',$input);
    verify($approved['status']==='active' && Service::command('contract.packet',$input)===$approved,
        'Accountant must be able to confirm the prospective lease without duplicating the approval.');
    verify(Service::get($db,'contracts',$old)===$prior,'Confirmation changed the outgoing lease.');
    verify((int)Occupancy::leasesOn(day(9),$object)[$object]['id']===$old,'An unsigned return must not replace the physical occupant.');
    $db->prepare('UPDATE contracts SET return_confirmed=? WHERE id=?')->execute([day(8),$old]);
    verify((int)Occupancy::leasesOn(day(9),$object)[$object]['id']===$new,'The incoming lease must be visible after the return.');
    $db->prepare('UPDATE contracts SET return_confirmed=NULL WHERE id=?')->execute([$old]);
    $effect=$db->prepare("SELECT COUNT(*) FROM rental_delivery_intents WHERE entity_type='contract' AND entity_id=?");
    $effect->execute([$new]);
    verify((int)$effect->fetchColumn()===0,'Approval dispatched a document.');
    echo "PASS: actual accountant packet approval, overlap rejection, retry and no dispatch.\n";

    useRole($db,'manager');
    $command=fn(string $action,int $version,array $more=[])=>Service::command($action,$more+[
        'id'=>$old,'version'=>$version,'file_id'=>$file,'command_key'=>bin2hex(random_bytes(16)),
    ]);
    $submit=['id'=>$old,'version'=>1,'file_id'=>$file,'command_key'=>bin2hex(random_bytes(16))];
    $result=Service::command(FinalSettlement::SUBMIT_AGREEMENT,$submit);
    verify(Service::command(FinalSettlement::SUBMIT_AGREEMENT,$submit)===$result,'Repeated submission must reuse its receipt.');
    rejected(fn()=>$command(FinalSettlement::REVIEW_AGREEMENT,2),'Недостаточно');
    useRole($db,'lawyer');
    $_GET=['flag'=>'mine','q'=>$oldNumber];
    verify(str_contains(ApprovalRegistry::page(),'Проект на проверке'),'The lawyer does not see their pending item.');
    $command(FinalSettlement::RETURN_AGREEMENT,2,['comment'=>'Проверить срок уведомления']);
    useRole($db,'manager');
    verify(str_contains(ApprovalRegistry::page(),'Проверить срок уведомления'),'The manager does not see the return comment.');
    $command(FinalSettlement::SUBMIT_AGREEMENT,3);
    useRole($db,'lawyer');
    $current=Service::get($db,'contracts',$old);
    rejected(fn()=>FinalSettlement::draftUpload($db,$current),'подготовки');
    FinalSettlement::draftUpload($db,$current,true);
    $replacementPath='';
    $replacement=draftWord($db,$old,$replacementPath);
    $paths[]=$replacementPath;
    $replacementHash=hash_file('sha256',$replacementPath);
    FinalSettlement::replaceDraft($db,Auth::user(),$current,$replacement,$replacementHash);
    $saved=FinalSettlement::read($db,$old)['agreement_review'];
    verify($saved['state']==='legal' && $saved['file_id']===$replacement && $saved['sha256']===$replacementHash
        && FinalSettlement::draftFile($db,$current)['id']===$replacement && is_file($paths[0]),
        'The new draft is pinned for the same lawyer and the previous file remains available.');
    rejected(fn()=>$command(FinalSettlement::REVIEW_AGREEMENT,5),'актуальный проект');
    $command(FinalSettlement::REVIEW_AGREEMENT,5,['file_id'=>$replacement]);
    $current=Service::get($db,'contracts',$old);
    $progress=FinalSettlement::agreementProgress($db,$current);
    verify($progress['state']==='ready_to_send' && $progress['owner']==='accountant' && !$progress['draft'],
        'Approval must pass the agreement to accounting and respect the configured channel.');
    rejected(fn()=>FinalSettlement::draftUpload($db,Service::get($db,'contracts',$old),true),'этапе проверки');
    $db->prepare('UPDATE contracts SET finish_date=? WHERE id=?')->execute([day(0),$old]);
    $_GET=['flag'=>'open','q'=>$oldNumber];
    verify(str_contains(ReconciliationRegistry::page(),'data-rental-url="/rental/contract?id='.$old.'"'),'The contract is missing from final review on its termination date.');
    verify(FinalSettlement::agreementProgress($db,Service::get($db,'contracts',$old))['state']==='ready_to_send',
        'A pending agreement must not disappear when the termination date arrives.');
    $db->prepare('UPDATE contracts SET finish_date=? WHERE id=?')->execute([day(5),$old]);
    echo "PASS: manager to lawyer, return and retry, signed agreement pending, role guards and due-date transition.\n";

    $recipient='22222222-2222-4222-8222-222222222222';
    $db->prepare("UPDATE parties SET inn='7701234560',kpp='770101001',edo='Диадок',edo_id=? WHERE id=?")
        ->execute([$recipient,$party]);
    DirectoryDetails::store($db,'party_delivery',$party,['mode'=>'edo','revision'=>1]);
    $current=Service::get($db,'contracts',$old)+['party_name'=>'Учебный прежний арендатор 80'];
    $version=(int)$current['version'];
    rejected(fn()=>$command(TerminationAgreementEdo::DRAFT,$version,['confirmed'=>'1']),'Недостаточно');
    verify(!str_contains(FinalSettlementCard::agreementCard($current),'Создать черновик в Диадоке'),'Lawyer must not see the draft control.');
    $returnAction=FinalSettlement::ACCOUNTANT_RETURN_AGREEMENT;
    rejected(fn()=>$command($returnAction,$version,['file_id'=>$replacement,'comment'=>'Указать дату']),'Недостаточно');
    verify(!str_contains(FinalSettlementCard::agreementCard($current),'Вернуть на доработку'),'Lawyer must not see the accountant return control.');
    useRole($db,'accountant');
    verify(str_contains(FinalSettlementCard::agreementCard($current),'Вернуть на доработку')
        && str_contains(FinalSettlementCard::action($current,$returnAction),'Что нужно исправить'),
        'Accountant needs the return control and its comment form.');
    rejected(fn()=>$command($returnAction,$version,['file_id'=>$replacement,'comment'=>'  ']),'Укажите, что нужно исправить');
    verify(str_contains(FinalSettlementCard::agreementCard($current),'Создать черновик в Диадоке'),'Accountant needs the draft control.');
    rejected(fn()=>$command(TerminationAgreementEdo::DRAFT,$version),'Подтвердите проверку');

    $archiveId=Support::uuid();
    $sourceId=Support::uuid().'/'.Support::uuid();
    $archiveRaw='{"fields":{"record":{"direction":"Outbound","transport":"diadoc_api"}}}';
    $store=Config::store();
    $rawPath=$store->put('raw',$archiveRaw);
    $db->prepare("INSERT INTO external_documents(id,provider,source_id,account_id,document_date,title,status,raw_sha256,raw_path,batch_id)
        VALUES(?,'diadoc',?,?,CURRENT_DATE(),'Учебное соглашение','Ожидается подпись контрагента',?,?,?)")
        ->execute([$archiveId,$sourceId,YakovlevDiadocApi::SELLER_BOX,hash('sha256',$archiveRaw),$rawPath,$archiveId]);
    $original=(new Registry($db,$store))->attach($archiveId,$sourceId,'original.bin',
        file_get_contents($replacementPath),$replacementHash,'original');
    $progress=FinalSettlement::agreementProgress($db,$current);
    verify($progress['state']==='awaiting_signature' && $progress['owner']===null && $progress['archive_id']===$archiveId,
        'The exact archived outgoing original must resolve the apparent legal queue task.');
    verify(!str_contains(FinalSettlementCard::agreementCard($current),'Создать черновик в Диадоке'),'The archive match must hide the draft control.');
    rejected(fn()=>$command(TerminationAgreementEdo::DRAFT,$version,['confirmed'=>'1']),'уже найден');
    rejected(fn()=>$command($returnAction,$version,['file_id'=>$replacement,'comment'=>'Указать дату']),'Этап соглашения изменился');
    $db->prepare("UPDATE external_files SET provenance='native' WHERE id=?")->execute([$original]);

    $returnInput=['id'=>$old,'version'=>$version,'file_id'=>$replacement,'comment'=>'Указать дату передачи',
        'command_key'=>bin2hex(random_bytes(16))];
    $returned=Service::command($returnAction,$returnInput);
    verify(Service::command($returnAction,$returnInput)===$returned,'A repeated return must reuse its receipt.');
    $afterReturn=Service::get($db,'contracts',$old);
    $progress=FinalSettlement::agreementProgress($db,$afterReturn);
    verify($progress['state']==='returned' && $progress['owner']==='manager'
        && $progress['review']['comment']===$returnInput['comment'] && $progress['review']['sha256']===$replacementHash,
        'Return must preserve the attached file and hand the comment to the manager.');
    verify($afterReturn['status']===$current['status'] && $afterReturn['finish_date']===$current['finish_date']
        && $afterReturn['amount']===$current['amount'] && (int)$afterReturn['version']===$version+1
        && !PacketEdoDelivery::latest($db,'termination',$old),
        'Returning the agreement must leave contract terms unchanged and create no delivery intent.');
    useRole($db,'manager');
    $_GET=['flag'=>'mine','q'=>$oldNumber];
    verify(str_contains(ApprovalRegistry::page(),$returnInput['comment']),'Manager must see the accountant comment in their queue.');
    $command(FinalSettlement::SUBMIT_AGREEMENT,$version+1,['file_id'=>$replacement]);
    useRole($db,'lawyer');
    $command(FinalSettlement::REVIEW_AGREEMENT,$version+2,['file_id'=>$replacement]);
    useRole($db,'accountant');
    $current=Service::get($db,'contracts',$old)+['party_name'=>'Учебный прежний арендатор 80'];
    $version=(int)$current['version'];
    $result=$command(TerminationAgreementEdo::DRAFT,$version,['confirmed'=>'1']);
    verify($command(TerminationAgreementEdo::DRAFT,$version,['confirmed'=>'1'])===$result,'A second command must reuse the prepared intent.');
    $intent=PacketEdoDelivery::latest($db,'termination',$old);
    $attachment=PacketEdoDelivery::payload($intent)['attachments'][0];
    verify($attachment['sha256']===$replacementHash && $intent['status']==='prepared','Only the exact approved file may be prepared.');
    rejected(fn()=>$command($returnAction,$version,['file_id'=>$replacement,'comment'=>'Указать дату']),'Этап соглашения изменился');
    echo "PASS: accountant return and comment, manager resubmission, archive match and duplicate guard.\n";

    $draftId='33333333-3333-4333-8333-333333333333';
    $sentId='44444444-4444-4444-8444-444444444444';
    $entityId='55555555-5555-4555-8555-555555555555';
    $draftMessage=[];$sent=false;$signed=false;$posts=0;
    $exchange=static function(string $method,string $url,array $headers,?string $body) use (
        $recipient,$draftId,$sentId,$entityId,$attachment,&$draftMessage,&$sent,&$signed,&$posts
    ): array {
        $path=parse_url($url,PHP_URL_PATH);
        if ($path==='/connect/token') return [200,['token_type'=>'Bearer','access_token'=>'fixture']];
        if ($path==='/GetMyOrganizations') return [200,['Organizations'=>[[
            'Inn'=>'390613939405','FnsParticipantId'=>'2BM-390613939405-202201010000000000000',
            'Boxes'=>[['BoxIdGuid'=>YakovlevDiadocApi::SELLER_BOX]],
        ]]]];
        if ($path==='/V3/GetCounteragents') return [200,['Counteragents'=>[['CurrentStatus'=>'IsMyCounteragent','Organization'=>[
            'Inn'=>'7701234560','Kpp'=>'770101001','IsActive'=>true,'Boxes'=>[['BoxIdGuid'=>$recipient]],
        ]]]]];
        if ($path==='/V3/PostMessage') {
            $payload=json_decode($body,true,512,JSON_THROW_ON_ERROR);
            $file=$payload['DocumentAttachments'][0];
            $bytes=base64_decode($file['SignedContent']['Content'],true);
            verify($method==='POST' && $payload['IsDraft']===true && count($payload['DocumentAttachments'])===1
                && hash('sha256',$bytes)===$attachment['sha256'] && $file['NeedRecipientSignature'],
                'Only the exact approved Word may reach the draft endpoint.');
            $posts++;
            $draftMessage=['IsDraft'=>true,'MessageId'=>$draftId,'FromBoxId'=>YakovlevDiadocApi::SELLER_BOX,'ToBoxId'=>$recipient,
                'Entities'=>[['EntityType'=>'Attachment','EntityId'=>$entityId,'FileName'=>$attachment['filename'],
                    'NeedRecipientSignature'=>true,'Content'=>['Data'=>base64_encode($bytes)]]]];
            return [200,$draftMessage];
        }
        if ($path==='/V6/GetMessage' && $method==='GET') {
            parse_str(parse_url($url,PHP_URL_QUERY),$query);
            if ($sent && $query['messageId']===$sentId) return [200,array_replace($draftMessage,['IsDraft'=>false,'MessageId'=>$sentId])];
            return [200,$draftMessage+($sent?['DraftIsTransformedToMessageIdList'=>[$sentId]]:[])];
        }
        if ($path==='/V3/GetDocument' && $method==='GET' && $sent) return [200,[
            'MessageId'=>$sentId,'EntityId'=>$entityId,'CounteragentBoxId'=>$recipient,'DocumentDirection'=>'Outbound',
            'SendTimestampTicks'=>'1','TypeNamedId'=>'Nonformalized','RecipientResponseStatus'=>$signed?'WithRecipientSignature':'WaitingForRecipientSignature',
            'SenderSignatureStatus'=>'SenderSignatureCheckedAndValid',
        ]];
        throw new LogicException('Unexpected Diadoc request: '.$method.' '.$path);
    };
    $api=(Closure::bind(static function(Closure $exchange): YakovlevDiadocApi {
        $api=new YakovlevDiadocApi(['client_id'=>YakovlevDiadocApi::CLIENT,'client_secret'=>'fixture','refresh_token'=>'fixture'],
            APP_ROOT.self::RENTAL_DRAFT_JOURNAL,$exchange,true);
        $api->authorize();
        return $api;
    },null,YakovlevDiadocApi::class))($exchange);
    $transport=static fn(Closure $work)=>$work($api);
    PacketEdoDelivery::run($intent['id'],false,$transport);
    PacketEdoDelivery::run($intent['id'],false,$transport);
    verify($posts===1,'A second click must leave a single unsent draft.');
    $command(TerminationAgreementEdo::CHECK,$version);
    PacketEdoDelivery::run($intent['id'],true,$transport);
    verify(FinalSettlement::agreementProgress($db,$current)['state']==='edo_draft','A draft does not mean the tenant is signing.');
    $sent=true;
    PacketEdoDelivery::run($intent['id'],true,$transport);
    verify(FinalSettlement::agreementProgress($db,$current)['state']==='awaiting_signature'
        && (FinalSettlement::read($db,$old)['agreement']['state']??'unresolved')==='unresolved',
        'Confirmed sending advances only the delivery status and does not attest a legal signature.');
    echo "PASS: exact Word, one draft on retry, confirmed outbound status and no premature signature.\n";
    useRole($db,'manager');
    $_GET=['flag'=>'mine','q'=>$oldNumber];
    verify(!str_contains(ApprovalRegistry::page(),'Подписанное соглашение из Диадока')
        && !str_contains(FinalSettlementCard::agreementCard($current),'edo_signed_attachment'),
        'Manager cannot attach the signed file before the tenant signs.');
    useRole($db,'accountant');
    $signed=true;
    PacketEdoDelivery::run($intent['id'],true,$transport);
    useRole($db,'manager');
    verify(FinalSettlement::agreementProgress($db,$current)['owner']==='manager'
        && str_contains(ApprovalRegistry::page(),'Подписано в Диадоке')
        && str_contains(FinalSettlementCard::agreementCard($current),'edo_signed_attachment'),
        'The existing signed delivery must appear in the manager queue with the upload action.');
    useRole($db,'accountant');
    verify(!str_contains(FinalSettlementCard::agreementCard($current),'edo_signed_attachment'),
        'An accountant cannot attach a signed agreement on behalf of the manager.');
    $signedPath='';
    $signedFile=draftFixture($db,$old,$signedPath,'Training signed termination PDF');
    $paths[]=$signedPath;
    $db->prepare('UPDATE rental_files SET kind=? WHERE id=?')->execute([FinalSettlement::AGREEMENT_FILE,$signedFile]);
    rejected(fn()=>FinalSettlement::attachEdoSigned($db,Auth::user(),$current,$signedFile),'Загрузить файл может менеджер');
    useRole($db,'manager');
    FinalSettlement::attachEdoSigned($db,Auth::user(),$current,$signedFile);
    $updated=Service::get($db,'contracts',$old)+['party_name'=>$current['party_name']];
    $after=FinalSettlement::agreementProgress($db,$updated);
    verify($after['owner']==='lawyer' && $after['signed_file']['id']===$signedFile && $posts===1
        && (FinalSettlement::read($db,$old)['agreement']['state'] ?? 'unresolved')==='unresolved',
        'Attachment must persist without resending or attesting the legal decision.');
    useRole($db,'lawyer');
    verify(str_contains(FinalSettlementCard::agreementCard($updated),'/rental/download?id='.$signedFile)
        && !str_contains(FinalSettlementCard::agreementCard($updated),'edo_signed_attachment'),
        'Lawyer can open the uploaded file and never receives the manager action.');
    echo "PASS: manager receives confirmed signed task, attachment transfers legal review and no repeat delivery.\n";


    $db->rollBack();
} finally {
    $discard=$db->inTransaction() || !$keep;
    if ($db->inTransaction()) $db->rollBack();
    if ($discard) foreach ($paths as $path) if (is_file($path)) unlink($path);
}
