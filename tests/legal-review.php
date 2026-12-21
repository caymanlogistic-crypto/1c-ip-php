<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,'FAIL: '.$error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});

use App\{Auth, DB, PagePolicy};
use Modules\Integrations\YakovlevDiadocApi;
use Modules\Rental\{AccountantReviewCard, ContractPacketNext, ContractReviewFiles, Controller, DirectoryDetails, Documents, FileOrder, Importer, InitialInvoice, InitialInvoiceCard, LeasePaymentTerms, LegalHandoff, LegalReview, NativePacket, PacketEdoDelivery, PacketSendCard, PartyDeliveryChannel, PartyLegalReview, Service, SourceCards, WorkflowEvents};
use Modules\Rental\{AddendumController, ApprovalRegistry, Evidence, ExpiryNotice, ExpiryNoticeCard, ManagerPacketReview, ManagerPacketReviewCard};

// Run only against a verified, separately restored local worktree copy.
$db=DB::pdo();
$name=$db->query('SELECT DATABASE()')->fetchColumn();
$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,512,JSON_THROW_ON_ERROR);
if (!preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$name) || $receipt['database']!==$name
    || realpath($receipt['app_root'])!==realpath(APP_ROOT)
    || !$receipt['isolated_test_data'] || getenv('IPPHP_ALLOW_EXTERNAL') || getenv('IPPHP_RENTAL_MAX_POSTCOMMIT')) {
    throw new RuntimeException('Verified isolated local database required.');
}
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function actor(string $role): void {
    $q=DB::pdo()->prepare('SELECT u.id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role WHERE p.kind=? AND u.active=1 ORDER BY u.id LIMIT 1');
    $q->execute([$role]);$user=$q->fetch();
    check((bool)$user,'Missing test role '.$role);
    $_SESSION=['user_id'=>$user['id'],'auth_version'=>$user['auth_version']];
}
function command(string $action,array $input): array {
    return Service::command($action,$input+['command_key'=>bin2hex(random_bytes(16))]);
}
function denied(callable $fn,string $message,?int $code=null): void {
    try { $fn(); } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(),$message),'Unexpected rejection: '.$e->getMessage());
        if ($code!==null) check($e->getCode()===$code,'Wrong rejection status');
        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}
function managerForms(array $record,string $kind,string $card): void {
    $formId='manager-packet-return-'.$kind.'-'.$record['id'];
    $nested=ManagerPacketReviewCard::render($kind,$record,true);
    check(!str_contains($card,'id="'.$formId.'"') && str_contains($nested,'id="'.$formId.'"')
        && str_contains($nested,'form="'.$formId.'"') && str_contains($nested,'name="reason"'),
        'The nested return button must belong to its own form while the review form is still open');
}
function record(int $id): array { return Service::get(DB::pdo(),'contracts',$id); }
function approveInput(int $id): array {
    $c=record($id);
    $db=DB::pdo();
    return ['id'=>$id,'version'=>$c['version'],'security_multiple'=>InitialInvoice::legalSecurityMultiple($db,$c),
        'packet_fingerprint'=>LegalHandoff::fingerprint(LegalHandoff::files($db,$c))];
}
function stageFiles(PDO $db,array $contract,int $amount,array &$paths): void {
    $data=$db->prepare("SELECT fact_json FROM rental_facts WHERE namespace='legal_handoff_draft' AND source_key=?");
    $data->execute([$contract['id']]);$draft=Importer::decodeExact($data->fetchColumn());
    $draft['version']=(int)$contract['version'];$draft['files']=[];
    for ($i=0;$i<$amount;$i++) {
        $id=bin2hex(random_bytes(16));$name='test-'.$id.'.pdf';$path=Documents::directory().'/'.$name;
        $paths[]=$path;
        file_put_contents($path,Documents::renderPdf('<p>Учебный документ '.($i+1).'</p>'));
        $hash=hash_file('sha256',$path);
        $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
            VALUES(?,'contract',?,?,'lawyer-file',?,?,?,'application/pdf')")
            ->execute([$id,$contract['id'],$contract['version'],$name,$name,$hash]);
        FileOrder::assign($db,$id);
        $draft['files'][]=['id'=>$id,'filename'=>$name,'sha256'=>$hash];
    }
    $db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='legal_handoff_draft' AND source_key=?")
        ->execute([Importer::json($draft),$contract['id']]);
}
function fixture(string $inn='7701234560',?string $documentDate=null,string $type='Офис',int $count=1): int {
    $db=DB::pdo();actor('manager');
    $pid=(int)$db->query('SELECT MAX(id)+1 FROM parties')->fetchColumn();
    $oid=(int)$db->query('SELECT MAX(id)+1 FROM rental_objects')->fetchColumn();
    $cid=(int)$db->query('SELECT MAX(id)+1 FROM cadastre')->fetchColumn();
    $db->prepare("INSERT INTO parties(id,name,inn,address,source_json) VALUES(?,'Тест согласования договоров',?,'Тестовый адрес','{}')")->execute([$pid,$inn]);
    PartyLegalReview::requireOnNewParty($db,$pid);
    $amounts=[];
    for ($i=0;$i<$count;$i++) {
        $db->prepare("INSERT INTO cadastre(id,number,area,type,source_json) VALUES(?,?,20,?,'{}')")
            ->execute([$cid+$i,'77:01:000000:'.($cid+$i),$type]);
        $db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES(?,'Тестовое помещение юриста',?,20,?,'{}')")
            ->execute([$oid+$i,$type,$cid+$i]);
        $amounts[$oid+$i]='10000.00';
    }
    $r=command('contract.create',['party_id'=>$pid,'start_date'=>'2026-12-01','end_date'=>'2027-11-30',
        'amount'=>bcmul('10000.00',(string)$count,2),'objects'=>array_keys($amounts),'term_amount'=>$amounts,'intent'=>'submit']
        +($documentDate?['document_date'=>$documentDate]:[]));
    return (int)$r['id'];
}
$files=[];$db->beginTransaction();
try {
    $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE');
    $id=fixture();$c=record($id);check($c['status']==='legal','Manager handoff');
    $db->prepare("UPDATE parties SET kpp='770101001',edo='Диадок',edo_id='00000000-0000-0000-0000-000000000002' WHERE id=?")
        ->execute([$c['party_id']]);
    $party=Service::get($db,'parties',(int)$c['party_id']);
    check(ContractReviewFiles::legalPresentation($c,$party)==='','An empty review omits the attachments section');
    actor('lawyer');
    check(!LegalHandoff::files($db,$c),'No historical file reuse');
    denied(fn()=>command('contract.legal',approveInput($id)),'подтвердите контрагента',409);
    $partyInput=['id'=>$id,'version'=>$c['version'],'party_basis'=>LegalHandoff::partyBasis($db,$c)];
    $db->prepare('UPDATE parties SET version=version+1 WHERE id=?')->execute([$party['id']]);
    denied(fn()=>command(LegalHandoff::PARTY,$partyInput),'Реквизиты или исходная карточка изменились',409);
    $partyInput['party_basis']=LegalHandoff::partyBasis($db,$c);
    DirectoryDetails::store($db,'party_legal_review',(int)$party['id'],['status'=>'accepted','signature'=>'legacy']);
    denied(fn()=>command(LegalHandoff::PARTY,array_replace($partyInput,['party_basis'=>LegalHandoff::partyBasis($db,$c)])),
        'Исходная карточка недоступна',409);
    PartyLegalReview::requireOnNewParty($db,(int)$party['id']);
    command(LegalHandoff::PARTY,$partyInput);
    check(PartyLegalReview::state($db,(int)$party['id'])===['status'=>'draft'],'No independent counterparty case was submitted');
    $conditions=['id'=>$id,'version'=>$c['version']];
    command(LegalHandoff::TERMS,$conditions+['lease_form'=>'D17','multiple'=>'1','reason'=>'Устаревшая форма']);
    check(InitialInvoice::approvalTerms($db,$id)===null && InitialInvoice::legalSecurityMultiple($db,$c)===null,
        'The former combined payload only confirms the general terms');
    stageFiles($db,$c,2,$files);
    denied(fn()=>command('contract.legal',approveInput($id)+['multiple'=>'1']),'Согласуйте кратность обеспечения',409);
    $_GET=['id'=>$id];
    check(str_contains(SourceCards::show(),'form="legal-handoff" disabled'), 'Transfer button awaits separate approval');
    command(LegalHandoff::SECURITY_MULTIPLE,$conditions+['multiple'=>'1']);
    check(LegalHandoff::ready($db,$c) && InitialInvoice::legalSecurityMultiple($db,$c)===1
        && str_contains(SourceCards::show(),'form="legal-handoff" data-legal-transfer-ready'),
        'Separate approval preserves prior checks and enables transfer');
    $input=approveInput($id);
    command(LegalHandoff::SECURITY_MULTIPLE,$conditions+['multiple'=>'2']);
    denied(fn()=>command('contract.legal',$input),'Кратность обеспечения изменилась',409);
    command(LegalHandoff::SECURITY_MULTIPLE,$conditions+['multiple'=>'1']);
    actor('manager');denied(fn()=>command('contract.legal',$input),'Недостаточно прав',403);
    actor('accountant');denied(fn()=>command('contract.legal',$input),'Недостаточно прав',403);
    actor('lawyer');stageFiles($db,$c,1,$files);
    denied(fn()=>command('contract.legal',$input),'Комплект изменился',409);
    $input=approveInput($id);$input['command_key']=bin2hex(random_bytes(16));
    $r=Service::command('contract.legal',$input);check($r['status']==='accounting','Legal handoff');
    $handoff=LegalHandoff::history($db,$id)[0];
    check($handoff['party_source']===null && $handoff['security_multiple']===1,'The legal bundle records the approved multiplier');
    $firstHandoffEvent=WorkflowEvents::latest($db,'contract',$id);
    check($firstHandoffEvent['event_kind']==='legalApprove' && !array_key_exists('security_multiple_change',$firstHandoffEvent),
        'The first transfer has no previous multiplier');
    $billingInput=['id'=>$id,'version'=>record($id)['version'],'multiple'=>'0'];
    denied(fn()=>command(LegalHandoff::SECURITY_MULTIPLE,$billingInput),'Договор не у юриста',409);
    denied(fn()=>command(InitialInvoice::TERMS,$billingInput+['lease_form'=>'D17','reason'=>'Поздняя правка','confirmed'=>'1']),
        'Действие недоступно',403);
    InitialInvoice::assertIssueParty($db,record($id));
    actor('accountant');
    $preview=NativePacket::preview($db,'contract',$id,Auth::user());
    $_GET=['id'=>$id];
    $card=SourceCards::show();
    $billingContract=record($id);
    $question=InitialInvoice::preview($db,$billingContract,InitialInvoiceCard::defaultIssueDate($billingContract))['questions'][0]??'';
    check(str_contains($card,'Первый расчёт') && str_contains($card,'Требует уточнения')
        && $question!=='' && str_contains($card,$question),
        'An unavailable first calculation shows the actual plan question');
    $currentFile=LegalHandoff::history($db,$id)[0]['files'][0]['filename'];
    check(str_contains($card,$currentFile) && str_contains($card,'decision=confirm&amp;packet='.$preview['expected_packet_hash']),
        'Accountant opens confirmation for the package currently displayed');
    $partyDetailsRoute='/rental/accountant-party-details';
    check(str_contains($card,$partyDetailsRoute.'?contract_id='.$id),'The accountant card links to the contract party details');
    $accountantRole=Auth::user()['role_id'];
    $db->exec('SAVEPOINT party_details_access');
    $db->prepare('UPDATE roles SET grants_configured=1 WHERE id=?')->execute([$accountantRole]);
    $grant=$db->prepare('INSERT INTO role_page_grants (role_id,page_key,level) VALUES (?,?,1)
        ON DUPLICATE KEY UPDATE level=1');
    $grant->execute([$accountantRole,'rental.approvals']);
    $grant->execute([$accountantRole,'rental.parties']);
    foreach (['/rental/accountant-decision',ContractPacketNext::URL,ContractPacketNext::PARTY_URL] as $route) {
        PagePolicy::guard($route,'GET');
    }
    $_GET=['contract_id'=>$id];
    PagePolicy::guard($partyDetailsRoute,'GET');
    check(str_contains(AccountantReviewCard::partyDetails(),$party['name']),'The accountant sees the current party details');
    $db->prepare("DELETE FROM role_page_grants WHERE role_id=? AND page_key='rental.parties'")->execute([$accountantRole]);
    denied(fn()=>AccountantReviewCard::partyDetails(),'Недостаточно прав',403);
    $db->exec('ROLLBACK TO SAVEPOINT party_details_access');
    $db->exec('RELEASE SAVEPOINT party_details_access');
    actor('manager');
    denied(fn()=>AccountantReviewCard::partyDetails(),'Действие доступно бухгалтерии',403);
    actor('accountant');
    $_GET=['id'=>$id,'decision'=>'confirm','packet'=>$preview['expected_packet_hash']];
    $confirm=\Modules\Rental\AccountantReviewCard::decision();
    check(str_contains($confirm,'name="expected_packet_hash"') && substr_count($confirm,'name="packet_next[]"')===3
        && !str_contains($confirm,'value="party" checked') && str_contains($confirm,'Счета по графику выпускаются отдельно'),
        'The second dialog retains the exact packet and makes the additional steps opt-in');
    $_GET=['id'=>$id];
    $db->prepare('UPDATE parties SET name=? WHERE id=?')->execute(['Изменённый контрагент',$party['id']]);
    $blockedCard=SourceCards::show();
    check(str_contains($blockedCard,$currentFile) && str_contains($blockedCard,'Проверка пакета недоступна')
        && !str_contains($blockedCard,'decision=confirm'),'Unavailable confirmation keeps the current lawyer files visible');
    $packet=['id'=>$id,'version'=>record($id)['version'],'packet_confirmed'=>1,
        'expected_packet_hash'=>$preview['expected_packet_hash'],'counterparty_confirmed'=>1,
        'financial_confirmed'=>1,'document_confirmed'=>1];
    denied(fn()=>command('contract.packet',$packet),NativePacket::PREVIEW_CHANGED,409);
    denied(fn()=>InitialInvoice::assertIssueParty($db,record($id)),'актуальные реквизиты',409);
    $db->prepare('UPDATE parties SET name=? WHERE id=?')->execute([$party['name'],$party['id']]);
    $db->exec('SAVEPOINT packet_next');
    DirectoryDetails::store($db,'party_delivery',(int)$party['id'],['mode'=>'edo','revision'=>1]);
    $options=['party','invoices','edo'];
    $packet['expected_packet_hash']=NativePacket::preview($db,'contract',$id,Auth::user())['expected_packet_hash'];
    $approved=command('contract.packet',$packet+['packet_next'=>$options]);
    check($approved['status']==='active' && Controller::completionTarget('contract.packet',['packet_next'=>$options],$approved)
        ===ContractPacketNext::route($id,$options),'With choices, confirmation opens the selected next actions.');
    check(InitialInvoice::issuedFor($db,$id)===[] && PacketEdoDelivery::latest($db,'contract',$id)===null,
        'Confirming with choices does not issue invoices or create a delivery intent.');
    $_GET=['id'=>$id,'packet_next'=>['invoices']];
    $next=ContractPacketNext::page();
    check(str_contains($next,'Открыть первые счета') && !str_contains($next,'Открыть пакет ЭДО'),'Only selected actions are offered.');
    $_GET=['id'=>$id,'packet_next'=>['party','edo']];
    $next=ContractPacketNext::page();
    check(str_contains($next,'Открыть пакет ЭДО') && str_contains($next,'Открыть проверку в 1С'),'Approved lease offers the existing checked paths.');
    check(str_contains(ContractPacketNext::party(),'data-onec-subject'),'Counterparty operation is scoped to the approved contract.');
    $active=record($id);
    check(str_contains(PacketSendCard::render('contract',$active),'Сохранить в черновиках Диадока'),'An unsigned active contract can open the EDO draft form.');
    $currentPacket=NativePacket::current($db,'contract',$id,Auth::user(),'prepare');
    $draftInput=['id'=>$id,'version'=>$active['version'],'send_packet_sha'=>$currentPacket['b_packet']['sha256']];
    $oldVersion=(int)$active['version']-2;
    DirectoryDetails::store($db,'contract_revision',$id,[
        'from_version'=>$oldVersion,'version'=>$oldVersion+1,'retain_occupancy'=>true,
    ]);
    $priorId=bin2hex(random_bytes(16));
    $priorPayload=['binding'=>['version'=>$oldVersion],'invoice_ids'=>[]];
    $priorReceipt=['draft_id'=>'prior-draft','outgoing_id'=>'prior-message',
        'observation'=>['status'=>'rejected','entity_id'=>'prior-pdf','outgoing_id'=>'prior-message']];
    $db->prepare("INSERT INTO rental_delivery_intents
        (id,request_key,provider,operation,entity_type,entity_id,entity_version,baseline_hash,actor_id,payload_json,status,receipt_json)
        VALUES (?,?,'diadoc',?,'contract',?,?,?,?,?,'accepted',?)")->execute([
        $priorId,$priorId,PacketEdoDelivery::OPERATION,$id,$oldVersion,
        hash('sha256',Importer::canonicalJson($priorPayload)),Auth::user()['id'],
        Importer::json($priorPayload),Importer::json($priorReceipt),
    ]);
    $updateReceipt=$db->prepare('UPDATE rental_delivery_intents SET receipt_json=? WHERE id=?');
    $updateReceipt->execute([Importer::json(array_replace($priorReceipt,[
        'observation'=>array_replace($priorReceipt['observation'],['status'=>'sent']),
    ])),$priorId]);
    denied(fn()=>command('contract.edo-draft',$draftInput),'Сначала проверьте прежний пакет',409);
    check(str_contains(PacketSendCard::render('contract',$active),'Проверить отправку в ЭДО'),
        'A previous packet awaiting signature still blocks a new draft.');
    $updateReceipt->execute([Importer::json($priorReceipt),$priorId]);
    $sendCard=PacketSendCard::render('contract',$active);
    check(str_contains($sendCard,'Сохранить в черновиках Диадока') && !str_contains($sendCard,'Проверить отправку в ЭДО')
        && str_contains($sendCard,$currentPacket['file']['id']),'A rejected earlier packet does not hide the draft action for the reapproved file.');
    denied(fn()=>command('contract.edo-status',$draftInput),'Черновик Диадока ещё не подтверждён',409);
    $edo=command('contract.edo-draft',$draftInput);
    $intent=PacketEdoDelivery::latest($db,'contract',$id);
    check($intent['id']===$edo['edo_intent'] && record($id)===$active,
        'The draft intent uses the approved version and leaves the active contract intact.');
    $currentAttachment=PacketEdoDelivery::payload($intent)['attachments'][0];
    check($currentAttachment['sha256']===$currentPacket['file']['sha256'],'The draft uses the exact reapproved file.');
    $buyer='00000000-0000-0000-0000-000000000002';
    $draftId='00000000-0000-0000-0000-000000000007';
    $draftMessage=null;
    $posts=0;
    $exchange=static function(string $method,string $url,array $headers,?string $body) use (
        $buyer,$draftId,$currentAttachment,&$draftMessage,&$posts
    ): array {
        $path=parse_url($url,PHP_URL_PATH);
        if ($path==='/connect/token') return [200,['token_type'=>'Bearer','access_token'=>'fixture']];
        if ($path==='/GetMyOrganizations') return [200,['Organizations'=>[[
            'Inn'=>'390613939405','FnsParticipantId'=>'2BM-390613939405-202201010000000000000',
            'Boxes'=>[['BoxIdGuid'=>YakovlevDiadocApi::SELLER_BOX]],
        ]]]];
        if ($path==='/V3/GetCounteragents') return [200,['Counteragents'=>[['CurrentStatus'=>'IsMyCounteragent','Organization'=>[
            'Inn'=>'7701234560','Kpp'=>'770101001','IsActive'=>true,'Boxes'=>[['BoxIdGuid'=>$buyer]],
        ]]]]];
        if ($path==='/V3/PostMessage') {
            $payload=json_decode($body,true,512,JSON_THROW_ON_ERROR);
            $content=$payload['DocumentAttachments'][0]['SignedContent']['Content'];
            check($method==='POST' && $payload['IsDraft']===true && count($payload['DocumentAttachments'])===1
                && hash('sha256',base64_decode($content,true))===$currentAttachment['sha256'],'Only the approved attachment may be sent to the draft endpoint.');
            $posts++;
            $draftMessage=['IsDraft'=>true,'MessageId'=>$draftId,'FromBoxId'=>YakovlevDiadocApi::SELLER_BOX,'ToBoxId'=>$buyer,
                'Entities'=>[['EntityType'=>'Attachment','FileName'=>$currentAttachment['filename'],
                    'NeedRecipientSignature'=>true,'Content'=>['Data'=>$content]]]];
            return [200,$draftMessage];
        }
        if ($path==='/V6/GetMessage' && $method==='GET') return [200,$draftMessage];
        throw new LogicException('Unexpected Diadoc request: '.$method.' '.$path);
    };
    $api=(Closure::bind(static function(Closure $exchange): YakovlevDiadocApi {
        $api=new YakovlevDiadocApi(['client_id'=>YakovlevDiadocApi::CLIENT,'client_secret'=>'fixture','refresh_token'=>'fixture'],
            APP_ROOT.self::RENTAL_DRAFT_JOURNAL,$exchange,true);
        $api->authorize();
        return $api;
    },null,YakovlevDiadocApi::class))($exchange);
    $transport=static fn(Closure $work)=>$work($api);
    PacketEdoDelivery::run($edo['edo_intent'],false,$transport);
    $currentIntent=PacketEdoDelivery::latest($db,'contract',$id);
    check($currentIntent['status']==='draft' && json_decode($currentIntent['receipt_json'],true)['draft_id']===$draftId,
        'The current approval has a verified draft receipt.');
    check(command('contract.edo-status',$draftInput)['edo_intent']===$currentIntent['id'],
        'Checking the new draft targets the current version.');
    check(command('contract.edo-draft',$draftInput)['edo_intent']===$currentIntent['id'],'Retry must use the current draft intent.');
    PacketEdoDelivery::run($edo['edo_intent'],false,$transport);
    check($posts===1,'Retry must not create another draft.');
    $priorQuery=$db->prepare('SELECT receipt_json FROM rental_delivery_intents WHERE id=?');
    $priorQuery->execute([$priorId]);
    check(Importer::canonicalJson(json_decode($priorQuery->fetchColumn(),true))===Importer::canonicalJson($priorReceipt),
        'Keep the earlier refusal unchanged.');
    actor('manager');
    denied(fn()=>ContractPacketNext::page(),'доступны бухгалтеру',403);
    $db->exec('ROLLBACK TO SAVEPOINT packet_next');
    $db->exec('RELEASE SAVEPOINT packet_next');
    actor('lawyer');
    $count=(int)$db->query('SELECT COUNT(*) FROM rental_events')->fetchColumn();
    check(Service::command('contract.legal',$input)===$r,'Idempotent receipt');
    check((int)$db->query('SELECT COUNT(*) FROM rental_events')->fetchColumn()===$count,'No duplicate event');
    denied(fn()=>command('contract.legal',approveInput($id)),'Договор не у юриста');
    actor('manager');
    denied(fn()=>AccountantReviewCard::decision($id,'return'),'Действие доступно бухгалтерии',403);
    actor('accountant');
    PagePolicy::guard('/rental/accountant-decision','GET');
    $returnForm=AccountantReviewCard::decision($id,'return');
    check(str_contains($returnForm,'name="reason"') && str_contains($returnForm,'value="contract.return"'),
        'The accountant can open the return form from the approvals card');
    command('contract.return',['id'=>$id,'version'=>record($id)['version'],'reason'=>'Уточнить текст оплаты']);
    actor('lawyer');$c=record($id);check(LegalReview::assigned($c),'Returned to lawyer');
    actor('manager');denied(fn()=>command('contract.edit',['id'=>$id,'version'=>$c['version'],'number'=>$c['number']]),'Исправление назначено юристу',409);
    actor('lawyer');
    $_GET=['id'=>$id];check(str_contains(SourceCards::show(),'Уточнить текст оплаты'),'Returned card action');
    check(LegalHandoff::ready($db,$c) && InitialInvoice::legalSecurityMultiple($db,$c)===1,
        'The checks survive an accounting return with unchanged data');
    check(!LegalHandoff::files($db,$c),'Return requires current-version files');
    denied(fn()=>command('contract.legal',approveInput($id)),'Загрузите итоговый файл',422);
    stageFiles($db,$c,2,$files);
    $stale=approveInput($id);$stale['version']--;
    denied(fn()=>command('contract.legal',$stale),'Запись изменена другим сотрудником',409);
    $r=command('contract.legal',approveInput($id));check($r['status']==='accounting','Reapproval after accountant return');
    $history=LegalHandoff::history($db,$id);
    check(count($history)===2 && count($history[0]['files'])===2 && count($history[1]['files'])===1,
        'Current and prior accounting handoffs are separate');
    $unchanged=WorkflowEvents::latest($db,'contract',$id);
    check($unchanged['target_role']==='accountant' && !array_key_exists('security_multiple_change',$unchanged),
        'A repeated transfer with the same multiplier has no change');
    foreach ([
        [2,['previous'=>1,'current'=>2,'amount'=>'20000.00']],
        [0,['previous'=>2,'current'=>0,'amount'=>'0.00']],
        [1,null],
    ] as [$multiple,$expectedChange]) {
        if ($expectedChange===null) {
            $previous=LegalHandoff::history($db,$id,1)[0];
            $db->prepare("UPDATE rental_facts SET fact_json=JSON_REMOVE(fact_json,'$.security_multiple')
                WHERE namespace='legal_handoff_sent' AND source_key=?")->execute([$id.':'.$previous['version']]);
        }
        actor('accountant');
        command('contract.return',['id'=>$id,'version'=>record($id)['version'],'reason'=>'Проверить обеспечение']);
        $returnedEvent=WorkflowEvents::latest($db,'contract',$id);
        check($returnedEvent['event_kind']==='accountantReturn' && !array_key_exists('security_multiple_change',$returnedEvent),
            'The accountant return does not carry the multiplier change');
        actor('lawyer');
        $returned=record($id);
        command(LegalHandoff::SECURITY_MULTIPLE,['id'=>$id,'version'=>$returned['version'],'multiple'=>(string)$multiple]);
        check(WorkflowEvents::latest($db,'contract',$id)===$returnedEvent,
            'Approving the multiplier alone does not create a committed workflow notice');
        stageFiles($db,$returned,1,$files);
        $handoffInput=approveInput($id)+['command_key'=>bin2hex(random_bytes(16))];
        $handoffResult=Service::command('contract.legal',$handoffInput);
        $event=WorkflowEvents::latest($db,'contract',$id);
        check($event['event_kind']==='legalApprove' && ($expectedChange===null
            ? !array_key_exists('security_multiple_change',$event)
            : Importer::canonicalJson($event['security_multiple_change']??[])===Importer::canonicalJson($expectedChange)),
            'A transfer compares the immediate previous bundle and preserves the exact new amount');
        check(Service::command('contract.legal',$handoffInput)===$handoffResult
            && WorkflowEvents::latest($db,'contract',$id)===$event,
            'Replaying a handoff does not publish a second multiplier change');
    }
    actor('accountant');command('contract.return',['id'=>$id,'version'=>record($id)['version'],'reason'=>'Нужна правка менеджера']);
    actor('lawyer');command('contract.forward',['id'=>$id,'version'=>record($id)['version'],'reason'=>'Уточнить срок']);
    denied(fn()=>command('contract.legal',approveInput($id)),'Договор не у юриста');
    actor('manager');command('contract.submit',['id'=>$id,'version'=>record($id)['version']]);
    actor('lawyer');denied(fn()=>command('contract.return',['id'=>$id,'version'=>record($id)['version'],'reason'=>'']),'Укажите причину');
    command('contract.return',['id'=>$id,'version'=>record($id)['version'],'reason'=>'Исправить условия']);
    check(record($id)['return_to']==='manager','Legal return recipient');
    check((int)$db->query('SELECT COUNT(*) FROM invoices WHERE contract_id='.$id)->fetchColumn()===0,'Legal approval never bills');
    actor('manager');
    $prior=record($id);
    $object=(int)$db->query("SELECT object_id FROM contract_objects WHERE contract_id=".$id." LIMIT 1")->fetchColumn();
    $training=['party_id'=>$prior['party_id'],'start_date'=>'2028-01-01','end_date'=>'2028-01-31',
        'amount'=>'10000.00','objects'=>[$object],'term_amount'=>[$object=>'10000.00'],'intent'=>'submit'];
    $deny=command('contract.create',$training)['id'];
    $before=$training;
    $before['start_date']='2028-03-01';$before['end_date']='2028-03-31';
    $existing=command('contract.create',$before)['id'];
    actor('lawyer');
    denied(fn()=>command(LegalHandoff::BLOCK,['id'=>$deny,'version'=>1,'reason'=>'']),'Укажите причину');
    command(LegalHandoff::BLOCK,['id'=>$deny,'version'=>1,'reason'=>'Учебный отказ']);
    check(record($deny)['return_to']==='manager' && record($existing)['status']==='legal',
        'Only the selected review is returned, existing review continues');
    command(LegalHandoff::PARTY,['id'=>$existing,'version'=>1,'party_basis'=>LegalHandoff::partyBasis($db,record($existing))]);
    actor('manager');
    denied(fn()=>command('contract.create',$training),'заблокирована');

    $withSource=record(fixture('7701234561'));
    $sourceParty=Service::get($db,'parties',(int)$withSource['party_id']);
    $sourceInput=['id'=>$withSource['id'],'version'=>$withSource['version'],'party_basis'=>LegalHandoff::partyBasis($db,$withSource)];
    $sourceId=bin2hex(random_bytes(16));$sourceName=$sourceId.'.pdf';$sourcePath=Documents::directory().'/'.$sourceName;
    $files[]=$sourcePath;
    $sourceBytes="%PDF-1.4\n% synthetic party source\n%%EOF\n";
    file_put_contents($sourcePath,$sourceBytes);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'party',?,?,'party-source',?,?,?,'application/pdf')")
        ->execute([$sourceId,$sourceParty['id'],$sourceParty['version'],$sourceName,$sourceName,hash('sha256',$sourceBytes)]);
    FileOrder::assign($db,$sourceId);
    actor('lawyer');
    $attachments=ContractReviewFiles::legalPresentation($withSource,$sourceParty);
    check(str_contains($attachments,'aria-label="Приложенные файлы"')&&!str_contains($attachments,'>Приложенные файлы<')
        &&str_contains($attachments,'Исходная карточка контрагента')
        &&str_contains($attachments,'/rental/download?id='.$sourceId),'The source is visible in the review attachments');
    denied(fn()=>command(LegalHandoff::PARTY,$sourceInput),'исходная карточка изменились',409);
    $sourceInput['party_basis']=LegalHandoff::partyBasis($db,$withSource);
    file_put_contents($sourcePath,'changed');
    denied(fn()=>command(LegalHandoff::PARTY,$sourceInput),'целостности документа');
    file_put_contents($sourcePath,$sourceBytes);
    actor('manager');
    command(PartyLegalReview::SUBMIT,['id'=>$sourceParty['id'],'version'=>$sourceParty['version'],'file_id'=>$sourceId]);
    $sourceInput['party_basis']=LegalHandoff::partyBasis($db,$withSource);
    actor('lawyer');
    command(LegalHandoff::PARTY,$sourceInput);
    $sourceReview=PartyLegalReview::state($db,(int)$sourceParty['id']);
    check($sourceReview['status']==='accepted' && $sourceReview['file_id']===$sourceId,'Explicit source review was lost');
    InitialInvoice::assertIssueParty($db,$withSource);
    file_put_contents($sourcePath,'changed');
    denied(fn()=>InitialInvoice::assertIssueParty($db,$withSource),'целостности документа');

    $legacy=record(fixture('7701234562'));
    DirectoryDetails::store($db,'party_legal_review',(int)$legacy['party_id'],[]);
    $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES('legal_handoff_draft',?,?,1)")
        ->execute([$legacy['id'],Importer::json(['version'=>(int)$legacy['version'],
            'party'=>LegalHandoff::partyBasis($db,$legacy,legacy:true),'files'=>[]])]);
    InitialInvoice::assertIssueParty($db,$legacy);

    $billingId=fixture('7701234563',date('Y-m-d'));
    $billing=record($billingId);
    actor('lawyer');
    $_GET=['id'=>$billingId];
    $legalCard=SourceCards::show();
    check(str_contains($legalCard,'id="legal-security-multiple"')
        && str_contains($legalCard,'name="multiple" min="0" step="1" value="1"')
        && !str_contains($legalCard,'name="lease_form"'),
        'The legal review exposes only the proposed multiplier');
    $firstTerms=['id'=>$billingId,'version'=>$billing['version'],'multiple'=>'0','command_key'=>bin2hex(random_bytes(16))];
    actor('manager');
    denied(fn()=>Service::command(LegalHandoff::SECURITY_MULTIPLE,$firstTerms),'Недостаточно прав',403);
    actor('lawyer');
    denied(fn()=>command(LegalHandoff::SECURITY_MULTIPLE,array_replace($firstTerms,['version'=>0])),
        'Запись изменена другим сотрудником',409);
    denied(fn()=>command(LegalHandoff::SECURITY_MULTIPLE,array_replace($firstTerms,['multiple'=>'0.5'])),
        'Укажите целую кратность',422);
    $saved=Service::command(LegalHandoff::SECURITY_MULTIPLE,$firstTerms);
    $eventCount=(int)$db->query("SELECT COUNT(*) FROM rental_events WHERE contract_id=$billingId")->fetchColumn();
    check(Service::command(LegalHandoff::SECURITY_MULTIPLE,$firstTerms)===$saved
        && (int)$db->query("SELECT COUNT(*) FROM rental_events WHERE contract_id=$billingId")->fetchColumn()===$eventCount,
        'The multiplier confirmation uses the existing idempotent command');
    check(!LegalHandoff::checks($db,$billing)['terms'], 'Multiplier confirmation never approves the general terms');
    $zero=InitialInvoice::preview($db,$billing,date('Y-m-d'));
    check(array_column($zero['rows'],'kind')===['Первый период'] && $zero['rows'][0]['amount']==='10000.00',
        'An explicitly confirmed zero omits security while keeping rent');
    $changed=$billing;
    $changed['end_date']='2027-12-01';
    check(InitialInvoice::legalSecurityMultiple($db,$changed)===null
        && InitialInvoice::preview($db,$changed,date('Y-m-d'))['rows']===[], 'Changed terms require a renewed confirmation');
    $firstTerms['multiple']='1';
    $firstTerms['command_key']=bin2hex(random_bytes(16));
    Service::command(LegalHandoff::SECURITY_MULTIPLE,$firstTerms);
    $security=InitialInvoice::securityFirst(InitialInvoice::preview($db,$billing,date('Y-m-d'))['rows'])[0];
    check($security['kind']==='Обеспечительный платёж' && $security['amount']==='10000.00' && $security['due']===null,
        'Known security amount remains in the plan before the due date is established');
    check(InitialInvoice::issuedFor($db,$billingId)===[], 'Confirming the calculation does not issue first invoices');
    $parkingId=fixture('7701234564',date('Y-m-d'),'Машиноместо',2);
    $parking=record($parkingId);
    actor('lawyer');
    $parkingInput=['id'=>$parkingId,'version'=>$parking['version']];
    command(LegalHandoff::PARTY,$parkingInput+['party_basis'=>LegalHandoff::partyBasis($db,$parking)]);
    command(LegalHandoff::SECURITY_MULTIPLE,$parkingInput+['multiple'=>'0','lease_form'=>'D09']);
    command(LegalHandoff::TERMS,$parkingInput);
    check(LeasePaymentTerms::allowedForms($db,$parking)===[] && InitialInvoice::approvalTerms($db,$parkingId)===null,
        'Two parking spaces have no applicable initial payment form');
    $plan=InitialInvoice::preview($db,$parking,date('Y-m-d'));
    check($plan['rows']===[] && str_contains($plan['questions'][0],'Кратность обеспечения согласована'),
        'An approved multiplier alone cannot create a calculation without an applicable form');
    stageFiles($db,$parking,1,$files);
    $r=command('contract.legal',approveInput($parkingId));
    check($r['status']==='accounting' && LegalHandoff::history($db,$parkingId)[0]['security_multiple']===0,
        'An explicit zero enables legal handoff for two parking spaces');

    $rentalId=fixture('7701234567');
    $rental=record($rentalId);
    actor('lawyer');
    $reviewInput=['id'=>$rentalId,'version'=>$rental['version']];
    command(LegalHandoff::PARTY,$reviewInput+['party_basis'=>LegalHandoff::partyBasis($db,$rental)]);
    command(LegalHandoff::SECURITY_MULTIPLE,$reviewInput+['multiple'=>'1']);
    command(LegalHandoff::TERMS,$reviewInput);
    stageFiles($db,$rental,2,$files);
    $agreementFiles=LegalHandoff::files($db,$rental);
    $legalInput=approveInput($rentalId)+['review_by_manager'=>'1','command_key'=>bin2hex(random_bytes(16))];
    $handoff=Service::command('contract.legal',$legalInput);
    check($handoff===Service::command('contract.legal',$legalInput),'Exact legal replay changed the receipt');
    $review=record($rentalId);
    check(ManagerPacketReview::pending($review) && WorkflowEvents::latest($db,'contract',$rentalId)['event_kind']==='submit',
        'The manager step must remain internal until it reaches accounting');
    actor('accountant');
    $_GET=['flag'=>'mine','q'=>$rental['number']];
    check(!str_contains(ApprovalRegistry::page(),'Проверка менеджером</td>'),'The accountant cannot act while it is with the manager');
    $managerInput=['id'=>$rentalId,'version'=>$review['version'],'review_confirmed'=>'1','approval_file_id'=>$agreementFiles[0]['id']];
    denied(fn()=>command('contract.manager-review',$managerInput),'Недостаточно прав',403);
    actor('manager');
    $_GET=['flag'=>'mine','q'=>$rental['number']];
    check(str_contains(ApprovalRegistry::page(),'Проверка менеджером</td>'),'Manager queue must contain the legal package');
    $_GET=['id'=>$rentalId];
    $managerCard=SourceCards::show();
    managerForms($review,'contract',$managerCard);
    check(str_contains($managerCard,$agreementFiles[0]['filename']) && str_contains($managerCard,$agreementFiles[1]['filename'])
        && str_contains($managerCard,'Период аренды') && str_contains($managerCard,'Тестовое помещение юриста'),
        'The manager sees every legal file and the rental details');
    denied(fn()=>command('contract.edit',$managerInput+['number'=>$rental['number']]),'комплект на проверке менеджера',409);
    denied(fn()=>command('contract.submit',$managerInput),'не готов к отправке юристу',409);
    denied(fn()=>command('contract.manager-review',array_replace($managerInput,['approval_file_id'=>$agreementFiles[1]['id']])),
        'актуальной редакции',409);
    command('contract.manager-return',$managerInput+['reason'=>'Проверьте формулировку аренды']);
    actor('lawyer');
    $returned=record($rentalId);
    check(LegalReview::assigned($returned) && LegalHandoff::ready($db,$returned)
        && str_contains(SourceCards::show(),'Проверьте формулировку аренды'),'Manager return belongs to the lawyer with a reason');
    stageFiles($db,$returned,1,$files);
    $replacement=LegalHandoff::files($db,$returned)[0];
    $db->prepare('UPDATE rental_files SET filename=? WHERE id=?')->execute([$agreementFiles[0]['filename'],$replacement['id']]);
    $draftQuery=$db->prepare("SELECT fact_json FROM rental_facts WHERE namespace='legal_handoff_draft' AND source_key=?");
    $draftQuery->execute([$rentalId]);
    $draft=Importer::decodeExact($draftQuery->fetchColumn());
    $draft['files'][0]['filename']=$agreementFiles[0]['filename'];
    $db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='legal_handoff_draft' AND source_key=?")
        ->execute([Importer::json($draft),$rentalId]);
    command('contract.legal',approveInput($rentalId)+['review_by_manager'=>'1']);
    actor('manager');
    denied(fn()=>command('contract.manager-review',$managerInput),'Запись изменена другим сотрудником',409);
    $managerInput['version']=record($rentalId)['version'];
    denied(fn()=>command('contract.manager-review',$managerInput),'актуальной редакции',409);
    $managerInput['approval_file_id']=$replacement['id'];
    $managerInput['command_key']=bin2hex(random_bytes(16));
    $checked=Service::command('contract.manager-review',$managerInput);
    check($checked===Service::command('contract.manager-review',$managerInput),'Manager replay changed the receipt');
    check(WorkflowEvents::latest($db,'contract',$rentalId)['event_kind']==='submit',
        'Internal manager review does not emit a second lawyer approval event');
    actor('accountant');
    $_GET=['flag'=>'mine','q'=>$rental['number']];
    check(str_contains(ApprovalRegistry::page(),'На проверке у бухгалтера</td>'),'Accounting receives the checked package');
    $accounting=record($rentalId);
    $packet=NativePacket::preview($db,'contract',$rentalId,Auth::user());
    check(str_contains(Importer::json($packet),$replacement['id']) && $accounting['status']==='accounting',
        'The accountant sees the exact unchanged legal file');
    command('contract.return',['id'=>$rentalId,'version'=>$accounting['version'],'reason'=>'Сверить текст после проверки']);
    actor('lawyer');
    $accountantReturn=record($rentalId);
    check(LegalHandoff::ready($db,$accountantReturn) && !LegalHandoff::files($db,$accountantReturn),
        'The accounting return preserves legal checks and requires current-version files after manager review');
    stageFiles($db,$accountantReturn,1,$files);
    check(command('contract.legal',approveInput($rentalId))['status']==='accounting','The prior direct path still works');

    $db->prepare("UPDATE contracts SET status='active' WHERE id=?")->execute([$rentalId]);
    $document=(int)$db->query('SELECT COALESCE(MAX(id),900000)+1 FROM rental_documents')->fetchColumn();
    $db->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,document_date,effective_date,start_date,end_date,amount,base_hash,source_json)
        VALUES(?,?,'ДС-МП','renewal','legal','2026-12-01','2026-12-01','2026-12-01','2027-11-30',10000,?,'{}')")
        ->execute([$document,$rentalId,Evidence::documentBase($db,$rentalId)]);
    $db->prepare('INSERT INTO document_terms(document_id,object_id,start_date,end_date,amount)
        SELECT ?,object_id,start_date,end_date,amount FROM contract_terms WHERE contract_id=?')
        ->execute([$document,$rentalId]);
    $documentFile=static function(int $version) use($db,$document,&$files): array {
        $id=bin2hex(random_bytes(16));
        $name=$id.'.pdf';
        $path=Documents::directory().'/'.$name;
        $files[]=$path;
        file_put_contents($path,Documents::renderPdf('<p>Учебная редакция ДС '.$version.'</p>'));
        $hash=hash_file('sha256',$path);
        $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
            VALUES(?,'document',?,?,'lawyer-file','ДС.pdf',?,?,'application/pdf')")
            ->execute([$id,$document,$version,$name,$hash]);
        FileOrder::assign($db,$id);
        return ['id'=>$id,'hash'=>$hash];
    };
    $dsFile=$documentFile(1);
    $legalDs=['id'=>$document,'version'=>1,'approval_file_id'=>$dsFile['id'],'review_by_manager'=>'1'];
    command('document.legal',$legalDs);
    $dsInput=['id'=>$document,'version'=>2,'approval_file_id'=>$dsFile['id'],'review_confirmed'=>'1'];
    actor('accountant');
    denied(fn()=>command('document.manager-review',$dsInput),'Недостаточно прав',403);
    actor('manager');
    $_GET=['id'=>$document];
    $dsCard=AddendumController::card();
    managerForms(Service::get($db,'rental_documents',$document),'document',$dsCard);
    check(str_contains($dsCard,'ДС.pdf') && str_contains($dsCard,'Действуют с') && str_contains($dsCard,'Тестовое помещение юриста'),
        'The same step shows the saved DS and its terms');
    denied(fn()=>command('document.edit',$dsInput),'Редактирование ДС не назначено менеджеру');
    denied(fn()=>command('document.submit',$dsInput),'ДС не готово');
    command('document.manager-return',$dsInput+['reason'=>'Сверить дату ДС']);
    actor('lawyer');
    $dsReplacement=$documentFile(3);
    command('document.legal',array_replace($legalDs,['version'=>3,'approval_file_id'=>$dsReplacement['id'],'review_by_manager'=>'']));
    check(Service::get($db,'rental_documents',$document)['status']==='accounting','Direct DS route survives manager return');
    actor('accountant');
    command('document.return',['id'=>$document,'version'=>4,'reason'=>'Сверить отредактированную дату']);
    actor('lawyer');
    $dsReplacement=$documentFile(5);
    command('document.legal',array_replace($legalDs,['version'=>5,'approval_file_id'=>$dsReplacement['id']]));
    actor('manager');
    denied(fn()=>command('document.manager-review',$dsInput),'Запись изменена другим сотрудником',409);
    $reviewedDs=array_replace($dsInput,['version'=>6,'approval_file_id'=>$dsReplacement['id'],'command_key'=>bin2hex(random_bytes(16))]);
    $checkedDs=Service::command('document.manager-review',$reviewedDs);
    check($checkedDs===Service::command('document.manager-review',$reviewedDs),'DS replay changed the receipt');
    check(Service::get($db,'rental_documents',$document)['status']==='accounting'
        && Evidence::addendumApprovalFile($db,$document)['sha256']===$dsReplacement['hash'],
        'The accountant receives the saved DS unchanged');
    $db->exec('SAVEPOINT personal_addendum');
    \Modules\Rental\SourceCalendar::localTest()->recordReference($db);
    DirectoryDetails::store($db,'parties',(int)$accounting['party_id'],['party_type'=>'person']);
    actor('accountant');
    $preview=NativePacket::preview($db,'document',$document,Auth::user());
    command('document.packet',['id'=>$document,'version'=>Service::get($db,'rental_documents',$document)['version'],
        'expected_packet_hash'=>$preview['expected_packet_hash'],'packet_confirmed'=>1,
        'counterparty_confirmed'=>1,'financial_confirmed'=>1,'document_confirmed'=>1]);
    actor('manager');
    $_GET=['id'=>$document];
    check(str_contains(AddendumController::card(),'Документы переданы клиенту'),
        'The accountant approval actually assigns the saved addendum to the manager');
    $db->exec('ROLLBACK TO SAVEPOINT personal_addendum');
    $db->exec('RELEASE SAVEPOINT personal_addendum');

    $personalId=fixture('770000000001','2026-12-01');
    $personalContract=record($personalId);
    $personalParty=(int)$personalContract['party_id'];
    DirectoryDetails::store($db,'parties',$personalParty,['party_type'=>'person']);
    actor('lawyer');
    $personalInput=['id'=>$personalId,'version'=>$personalContract['version']];
    command(LegalHandoff::PARTY,$personalInput+['party_confirmed'=>'1','party_basis'=>LegalHandoff::partyBasis($db,$personalContract)]);
    command(LegalHandoff::TERMS,$personalInput);
    command(LegalHandoff::SECURITY_MULTIPLE,$personalInput+['multiple'=>'1']);
    stageFiles($db,$personalContract,1,$files);
    command('contract.legal',approveInput($personalId));
    actor('accountant');
    $preview=NativePacket::preview($db,'contract',$personalId,Auth::user());
    $personalPacket=['id'=>$personalId,'version'=>record($personalId)['version'],'packet_confirmed'=>1,
        'expected_packet_hash'=>$preview['expected_packet_hash'],'counterparty_confirmed'=>1,
        'financial_confirmed'=>1,'document_confirmed'=>1];
    command('contract.packet',$personalPacket);
    $personalContract=record($personalId);
    denied(fn()=>command('contract.edo-draft',['id'=>$personalId,'version'=>$personalContract['version']]),'передаёт менеджер лично',409);
    check(InitialInvoice::issuedFor($db,$personalId)===[] && PacketEdoDelivery::latest($db,'contract',$personalId)===null,
        'Personal delivery does not issue invoices or create an EDO draft');
    actor('manager');
    $_GET=['id'=>$personalId];
    $personalCard=SourceCards::show();
    check(str_contains($personalCard,'Распечатать и передать документы арендатору')
        && str_contains($personalCard,'Документы от юриста') && str_contains($personalCard,'Загрузить подписанный договор'),
        'Manager receives the actual approved contract file and the next signature step');

    foreach (['renewal','termination'] as $kind) {
        $personalDoc=(int)$db->query('SELECT MAX(id)+1 FROM rental_documents')->fetchColumn();
        $db->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,document_date,effective_date,base_hash,source_json)
            VALUES(?,?,'Учебный',?,'approved','2026-12-01','2026-12-01',?,'{}')")
            ->execute([$personalDoc,$personalId,$kind,Evidence::documentBase($db,$personalId)]);
        $_GET=['id'=>$personalDoc];
        actor('accountant');
        denied(fn()=>command('document.handed',['id'=>$personalDoc,'version'=>1,'confirmed'=>'1']),'Действие недоступно',403);
        denied(fn()=>command('document.send',['id'=>$personalDoc,'version'=>1]),'передаёт менеджер лично',409);
        actor('manager');
        $card=AddendumController::card();
        check(str_contains($card,'Документы переданы клиенту') && !str_contains($card,'Отправить ДС и счета'),
            'Manager can record delivery for '.$kind);
        $key=bin2hex(random_bytes(16));
        $handoff=['id'=>$personalDoc,'version'=>1,'confirmed'=>'1','command_key'=>$key];
        $done=Service::command('document.handed',$handoff);
        check($done===Service::command('document.handed',$handoff)
            && Service::get($db,'rental_documents',$personalDoc)['status']==='sent',
            'Personal delivery advances once for '.$kind);
    }

    $end=$personalContract['end_date'];
    $noticeInputs=['id'=>$personalId,'version'=>$personalContract['version'],'notice_end'=>$end];
    command(ExpiryNotice::PREPARE,$noticeInputs+['price_mode'=>'same','channel'=>'personal','recipient'=>'Учебный получатель',
        'recipient_name_manual'=>'Проверяемому Адресату Отчеству',
        'notice_number'=>'УВ-71','signer'=>'Учебный подписант','new_end'=>'2028-11-30','notice_date'=>'2026-12-01','response_due'=>'2027-10-30']);
    command(ExpiryNotice::SUBMIT,$noticeInputs+['notice_version'=>1]);
    actor('lawyer');
    command(ExpiryNotice::LEGAL,$noticeInputs+['notice_version'=>2]);
    actor('accountant');
    $result=command(ExpiryNotice::FINANCE,$noticeInputs+['notice_version'=>3]);
    check(!isset($result['expiry_edo_intent'])
        && ExpiryNotice::read($db,$personalId,$end)['offer']['recipient_name']==='Проверяемому Адресату Отчеству',
        'Personal notice approval keeps its printed addressee and does not prepare an EDO draft');
    actor('lawyer');
    denied(fn()=>command(ExpiryNotice::SENT,$noticeInputs+['notice_version'=>4]),'Действие недоступно',403);
    actor('manager');
    $_GET=['id'=>$personalId,'end'=>$end];
    $noticeCard=ExpiryNoticeCard::page();
    check(str_contains($noticeCard,'Личная передача') && str_contains($noticeCard,'Файл с подтверждением вручения'),
        'Manager sees the approved notice and proof form');
    $_GET=['flag'=>'mine','q'=>$personalContract['number']];
    check(str_contains(ApprovalRegistry::page(),'Уведомление · №'),'Personal notice is on the manager’s task list');
    $notice=ExpiryNotice::read($db,$personalId,$end);
    $proofId=bin2hex(random_bytes(16));
    $proofName=$proofId.'.pdf';
    $proofPath=Documents::directory().'/'.$proofName;
    $files[]=$proofPath;
    file_put_contents($proofPath,Documents::renderPdf('<p>Учебная отметка о вручении</p>'));
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime,baseline_hash)
        VALUES(?,'contract',?,?,'expiry-send-proof','Подтверждение.pdf',?,?,'application/pdf',?)")
        ->execute([$proofId,$personalId,$personalContract['version'],$proofName,hash_file('sha256',$proofPath),ExpiryNotice::fingerprint($notice)]);
    command(ExpiryNotice::SENT,$noticeInputs+['notice_version'=>4,'sent_at'=>date('Y-m-d\TH:i'),'file_id'=>$proofId,
        'reference'=>'Учебная расписка','confirmed'=>'1']);
    check(ExpiryNotice::read($db,$personalId,$end)['sent']['channel']==='personal'
        && !str_contains(ApprovalRegistry::page(),'Уведомление · №'),'Recorded handoff removes the manager task');
    echo "PASS: legal handoff, manager review for contracts and addenda, separate multiplier, stale terms, permissions, idempotency and files\n";
} finally {
    $db->rollBack();
    foreach ($files as $path) if (is_file($path)) unlink($path);
}
