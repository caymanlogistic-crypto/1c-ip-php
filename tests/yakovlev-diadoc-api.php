<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\YakovlevDiadocApi as Api;

function need(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function rejects(Closure $run,string $code): void
{
    try { $run(); } catch (RuntimeException $e) {
        need($e->getMessage()===$code,$e->getMessage());
        return;
    }
    throw new RuntimeException('Expected '.$code);
}

$buyer = '11111111-2222-4333-8444-555555555555';
$sellerEdo = '2BM-390613939405-202201010000000000000';
$task = '88888888-2222-4333-8444-555555555555';
$message = 'aaaa1111-2222-4333-8444-555555555555';
$entity = 'bbbb1111-2222-4333-8444-555555555555';
$profile = ['client_id'=>Api::CLIENT,'client_secret'=>'test-key','refresh_token'=>'test-refresh'];
$xml = '<?xml version="1.0" encoding="UTF-8"?><Файл ВерсФорм="5.03" ИдФайл="ON_NSCHFDOPPR_'.Api::BUYER_EDO.'_'.$sellerEdo
    .'_20261031_DOC"><Документ Функция="СЧФДОП" КНД="1115131"><СвСчФакт НомерДок="100" ДатаДок="31.10.2026">'
    .'<СвПрод><ИдСв><СвИП ИННФЛ="390613939405"/></ИдСв></СвПрод><СвПокуп><ИдСв><СвЮЛУч ИННЮЛ="5406854242" КПП="540601001"/></ИдСв></СвПокуп>'
    .'</СвСчФакт></Документ></Файл>';
$journal = tempnam(sys_get_temp_dir(),'diadoc-api-test-');
unlink($journal);
$requests = [];
$invitationCount = 0;
$draftPosts = 0;
$buyerBoxes = [['BoxIdGuid'=>$buyer]];
$authorizationAccepted = true;
$orgAvailable = true;
$invitationFails = false;
$draftFails = true;
$draftDenied = false;
$operationId = null;
$accepted = false;
$taskDone = false;
$outgoing = false;
$revokes = 0;
$draftRemoved = false;
$draftRemovals = 0;
$extraAttachment = false;
$draftIsLetter = false;
$transport = static function(string $method,string $url,array $headers,?string $body) use
    (&$requests,&$invitationCount,&$draftPosts,&$buyerBoxes,&$authorizationAccepted,&$orgAvailable,&$invitationFails,
    &$draftFails,&$draftDenied,&$operationId,&$accepted,&$taskDone,&$outgoing,&$revokes,&$draftRemoved,&$draftRemovals,
    &$extraAttachment,&$draftIsLetter,$buyer,$sellerEdo,$task,$message,$entity,$xml): array {
    $requests[] = $url;
    $path = parse_url($url,PHP_URL_PATH);
    parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
    if ($path==='/connect/token') {
        need($method==='POST' && parse_url($url,PHP_URL_HOST)==='identity.kontur.ru','Official token host');
        parse_str($body,$values);
        need($values['grant_type']==='refresh_token' && $values['client_id']===Api::CLIENT,'Refresh flow');
        return $authorizationAccepted ? [200,['token_type'=>'Bearer','access_token'=>'fixture-bearer']] : [401,[]];
    }
    need(parse_url($url,PHP_URL_HOST)==='diadoc-api.kontur.ru' && in_array('Authorization: Bearer fixture-bearer',$headers,true),'Official API and bearer');
    if ($path==='/GetMyOrganizations') {
        need($query===['autoRegister'=>'false'],'Lookup must not register');
        return [200,['Organizations'=>$orgAvailable?[['Inn'=>'390613939405','Boxes'=>[['BoxIdGuid'=>Api::SELLER_BOX]],'FnsParticipantId'=>$sellerEdo]]:[]]];
    }
    if ($path==='/GetOrganization') {
        need($query===['fnsParticipantId'=>Api::BUYER_EDO],'Exact PLANEX participant');
        return [200,['Inn'=>'5406854242','Kpp'=>'540601001','IsActive'=>true,'FnsParticipantId'=>Api::BUYER_EDO,'Boxes'=>$buyerBoxes]];
    }
    if ($path==='/V3/GetCounteragent') {
        need($method==='GET' && $query===['myBoxId'=>Api::SELLER_BOX,'counteragentBoxId'=>$buyer],'Read exact relation');
        if ($accepted) return [200,['CurrentStatus'=>'IsMyCounteragent']];
        return $outgoing ? [200,['CurrentStatus'=>'IsInvitedByMe','LastEventTimestampTicks'=>638585445988979088]] : [404,[]];
    }
    if ($path==='/V3/AcquireCounteragent') {
        need($method==='POST' && $query===['myBoxId'=>Api::SELLER_BOX] && json_decode($body,true)===['BoxId'=>$buyer],'Only approved addressee, without attachments');
        $invitationCount++;
        if ($invitationFails) throw new RuntimeException('DIADOC_LOCAL_NETWORK');
        return [200,['TaskId'=>$task]];
    }
    if ($path==='/V3/AcquireCounteragentResult') {
        need($query===['myBoxId'=>Api::SELLER_BOX,'taskId'=>$task],'Reconcile by receipt without sending another invitation');
        return $taskDone ? [200,['BoxId'=>$buyer]] : [204,null];
    }
    if ($path==='/V2/BreakWithCounteragent') {
        need($method==='POST' && $outgoing && !$accepted && $query===['myBoxId'=>Api::SELLER_BOX,'counteragentBoxId'=>$buyer],
            'Only current outgoing invitation can be revoked');
        $revokes++;
        $outgoing = false;
        return [200,null];
    }
    if ($path==='/V3/PostMessage') {
        $payload = json_decode($body,true);
        $attachment = $payload['DocumentAttachments'][0];
        need($method==='POST' && $payload['IsDraft']===true && $payload['FromBoxId']===Api::SELLER_BOX && $payload['ToBoxId']===$buyer,'Draft only');
        need($attachment['TypeNamedId']==='UniversalTransferDocument' && $attachment['Version']==='utd970_05_03_01'
            && $attachment['Function']==='СЧФДОП' && $attachment['SignedContent']===['Content'=>base64_encode($xml)],'Exact unsigned XML');
        need(isset($query['operationId']) && ($operationId===null || $operationId===$query['operationId']),'Stable provider idempotency key');
        $operationId = $query['operationId'];
        $draftPosts++;
        if ($draftDenied) return [403,['message'=>'fixture private payload'],'DiadocApi.Forbidden',"Draft creation is forbidden.\r\nCheck box permissions."];
        if ($draftFails) throw new RuntimeException('DIADOC_LOCAL_NETWORK');
        return [200,['IsDraft'=>true,'FromBoxId'=>Api::SELLER_BOX,'ToBoxId'=>$buyer,'MessageId'=>$message,'Entities'=>[
            ['EntityType'=>'Attachment','DocumentInfo'=>['TypeNamedId'=>'UniversalTransferDocument'],'EntityId'=>$entity]
        ]]];
    }
    if ($path==='/V6/GetMessage') {
        need($method==='GET' && $query===['boxId'=>Api::SELLER_BOX,'messageId'=>$message],'Read exact draft');
        if ($draftRemoved) return [404,null];
        $attachments = [['EntityType'=>'Attachment','EntityId'=>$entity]];
        if ($extraAttachment) $attachments[] = ['EntityType'=>'Attachment','EntityId'=>$task];
        return [200,['IsDraft'=>!$draftIsLetter,'DraftIsRecycled'=>false,'FromBoxId'=>Api::SELLER_BOX,'ToBoxId'=>$buyer,
            'MessageId'=>$message,'Entities'=>$attachments]];
    }
    if ($path==='/RecycleDraft') {
        need($method==='POST' && $query===['boxId'=>Api::SELLER_BOX,'draftId'=>$message] && !$extraAttachment && !$draftIsLetter,
            'Recycle only the selected draft from this run');
        $draftRemovals++;
        $draftRemoved = true;
        return [200,null];
    }
    throw new RuntimeException('Unexpected endpoint '.$path);
};
$api = Api::local($transport,$journal,$profile);
try {
    rejects(fn()=> $api->apply('draft','<wrong/>'),'DIADOC_LOCAL_XML');
    rejects(fn()=> $api->apply('draft',str_replace('5406854242','0000000000',$xml)),'DIADOC_LOCAL_XML');
    need($requests===[],'Reject foreign document before provider calls');
    $authorizationAccepted=false;
    rejects(fn()=> $api->apply('status'),'DIADOC_LOCAL_AUTH');
    $authorizationAccepted=true;
    $orgAvailable=false;
    rejects(fn()=> $api->apply('invite'),'DIADOC_LOCAL_SELLER');
    $orgAvailable=true;
    $buyerBoxes[] = ['BoxIdGuid'=>$task];
    rejects(fn()=> $api->apply('invite'),'DIADOC_LOCAL_BUYER');
    array_pop($buyerBoxes);
    $accepted=true;
    need($api->apply('invite')['status']==='Обмен уже настроен' && $invitationCount===0,'Established relation never triggers POST');
    $accepted=false;
    need($api->apply('status')['status']==='Обмен ещё не настроен' && $invitationCount===0,'Status only reads');
    need($api->apply('invite')['task']===$task && $invitationCount===1,'Accepted invitation task');
    need($api->apply('invite')['status']==='Диадок обрабатывает приглашение' && $invitationCount===1,'Do not repeat pending POST');
    $taskDone=true;
    need($api->apply('status')['status']==='Диадок подтвердил приглашение','Read confirmed task');
    $outgoing = true;
    need($api->apply('status')['can_revoke']===true,'Expose revoke after observing own outgoing request');
    $accepted = true;
    rejects(fn()=> $api->apply('revoke',selection:$task),'DIADOC_LOCAL_INVITE_STALE');
    need($revokes===0,'Keep established relation');
    $accepted = false;
    rejects(fn()=> $api->apply('revoke',selection:$entity),'DIADOC_LOCAL_INVITE_STALE');
    need($api->apply('revoke',selection:$task)['status']==='Приглашение отозвано' && $revokes===1,'Revoke and reconcile');
    rejects(fn()=> $api->apply('revoke',selection:$task),'DIADOC_LOCAL_INVITE_STALE');
    $draftDenied=true;
    rejects(fn()=> $api->apply('draft',$xml),'DIADOC_LOCAL_HTTP_403');
    $receipts = $api->receipts();
    $denied = $receipts['drafts'][$receipts['last_draft']];
    need($denied['http_status']===403 && $denied['provider_code']==='DiadocApi.Forbidden'
        && $denied['provider_detail']==='Draft creation is forbidden. Check box permissions.'
        && $denied['status']==='Учётной записи не хватает прав в ящике Диадока.'
        && !isset($denied['sha256']) && !str_contains(file_get_contents($journal),'fixture private payload'),
        'A definitive rejection stores the exact safe codes and the explanation without the raw response');
    $draftDenied=false;
    rejects(fn()=> $api->apply('draft',$xml),'DIADOC_LOCAL_NETWORK');
    $draftFails=false;
    $successful = $api->apply('draft',$xml);
    need($successful['message']===$message && $draftPosts===3
        && !isset($successful['http_status']) && !isset($successful['provider_code']) && !isset($successful['provider_detail']),
        'Retry keeps the operation key and clears the prior refusal');
    need($api->apply('draft',$xml)['entity']===$entity && $draftPosts===3,'Cached successful draft prevents a second POST');
    $sensitive = new \Modules\Integrations\YakovlevDiadocHttpError(400,'DiadocApi.BadRequest','Bearer fixture-not-for-logs');
    need($sensitive->providerDetail===null,'Do not store credentials echoed by the provider');
    rejects(fn()=> $api->apply('draft',$xml."\n"),'DIADOC_LOCAL_DRAFT_CHANGED');
    rejects(fn()=> $api->apply('remove-draft',selection:$task),'DIADOC_LOCAL_DRAFT_STALE');
    $extraAttachment = true;
    rejects(fn()=> $api->apply('remove-draft',selection:$message),'DIADOC_LOCAL_DRAFT_STALE');
    $extraAttachment = false;
    $draftIsLetter = true;
    rejects(fn()=> $api->apply('remove-draft',selection:$message),'DIADOC_LOCAL_DRAFT_STALE');
    $draftIsLetter = false;
    need($api->apply('remove-draft',selection:$message)['removed'] && $draftRemovals===1,'Remove after read and confirm absence');
    need($api->apply('remove-draft',selection:$message)['removed'] && $draftRemovals===1,'Repeated removal never sends again');
    $priorOperation = $operationId;
    $operationId = null;
    $api->apply('draft',$xml);
    need($operationId!==$priorOperation && $draftPosts===4,'A new draft after confirmed removal uses a fresh operation key');

    unlink($journal);
    $invitationFails=true;
    rejects(fn()=> $api->apply('invite'),'DIADOC_LOCAL_NETWORK');
    need(str_contains($api->apply('invite')['status'],'Повторная отправка заблокирована') && $invitationCount===2,'Lost invitation response never resends');
    putenv('APP_STAND=ui');
    need(Api::local($transport,$journal,$profile)===null,'No working-site admission');
} finally {
    putenv('APP_STAND');
    if (is_file($journal)) unlink($journal);
    if (is_file($journal.'.lock')) unlink($journal.'.lock');
}
echo "Yakovlev Diadoc invitation and draft OK\n";
