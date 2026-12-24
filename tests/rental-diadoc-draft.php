<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{YakovlevDiadocApi, YakovlevRentalDraft};

function check(bool $valid,string $message):void
{
    if (!$valid) throw new RuntimeException($message);
}

function rejected(Closure $operation):void
{
    try { $operation(); }
    catch (RuntimeException $error) { check(in_array($error->getCode(),[409,422],true),$error->getMessage()); return; }
    throw new RuntimeException('Expected draft verification to reject the supplied details.');
}

$seller='00000000-0000-0000-0000-000000000001';
$buyer='00000000-0000-0000-0000-000000000002';
$other='00000000-0000-0000-0000-000000000003';
$draft='00000000-0000-0000-0000-000000000007';
$identity=['inn'=>'7701234560','kpp'=>'770101001','edo_id'=>str_replace('-','',$buyer)];
$organization=['Inn'=>$identity['inn'],'Kpp'=>$identity['kpp'],'IsActive'=>true,'IsTest'=>false];
$linked=['CurrentStatus'=>'IsMyCounteragent','Organization'=>$organization+['Boxes'=>[['BoxIdGuid'=>$buyer],['BoxIdGuid'=>$other]]]];
$unlinked=array_replace($linked,['CurrentStatus'=>'InvitesMe']);
check(YakovlevRentalDraft::recipient([$unlinked,$linked],$identity,$seller)===$buyer,'Only the active linked and configured box is accepted.');
rejected(fn()=>YakovlevRentalDraft::recipient([$unlinked],$identity,$seller));
rejected(fn()=>YakovlevRentalDraft::recipient([$linked],array_replace($identity,['kpp'=>'770102002']),$seller));

$files=[];
try {
    foreach (['Согласованное ДС.pdf','Счёт №1.pdf'] as $name) {
        $path=tempnam(sys_get_temp_dir(),'rental-edo-');
        file_put_contents($path,"%PDF-1.4\n% synthetic ".$name);
        $files[]=['filename'=>$name,'path'=>$path,'sha256'=>hash_file('sha256',$path)];
    }
    $attachments=YakovlevRentalDraft::attachments($files);
    check(count($attachments)===2 && $attachments[0]['NeedRecipientSignature'] && !$attachments[1]['NeedRecipientSignature'],
        'The agreement asks for the recipient signature and the attached invoice does not.');
    check(!array_key_exists('Signature',$attachments[0]['SignedContent']),'Prepared attachments have no signature.');
    $entities=array_map(static fn(array $file):array=>['EntityType'=>'Attachment','FileName'=>$file['Metadata'][0]['Value'],
        'Content'=>['Data'=>$file['SignedContent']['Content']],'NeedRecipientSignature'=>$file['NeedRecipientSignature']],$attachments);
    $message=['MessageId'=>$draft,'FromBoxId'=>$seller,'ToBoxId'=>$buyer,'IsDraft'=>true,'Entities'=>array_reverse($entities)];
    check(YakovlevRentalDraft::message($message,$seller,$buyer,$files,true)===$draft,'The reread verifies the frozen contents even if the provider reorders the files.');
    rejected(fn()=>YakovlevRentalDraft::message($message,$seller,$buyer,$files,false));
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($message,['ToBoxId'=>$other]),$seller,$buyer,$files,true));
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($message,['Entities'=>[$entities[0]]]),$seller,$buyer,$files,true));
    $changed=$entities;
    $changed[0]['Content']['Data']=base64_encode('%PDF-1.4 changed');
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($message,['Entities'=>$changed]),$seller,$buyer,$files,true));
    $out='00000000-0000-0000-0000-000000000008';
    $main='00000000-0000-0000-0000-000000000009';
    $entities[0]['EntityId']=$main;
    $entities[0]['FileName']='Дополнительное соглашение №4.pdf';
    $outgoing=array_replace($message,['MessageId'=>$out,'Entities'=>$entities,'IsDraft'=>false]);
    check(YakovlevRentalDraft::message($outgoing,$seller,$buyer,$files,false)===$out
        && YakovlevRentalDraft::signatureEntity($outgoing,$files)===$main,'A renamed outgoing file matches the approved bytes and exact attachment.');
    $technical=['EntityType'=>'Attachment','ParentEntityId'=>$main,'NeedRecipientSignature'=>false];
    $comment=$technical+['AttachmentType'=>'AttachmentComment','Content'=>['Data'=>base64_encode('Комментарий')]];
    $confirmation=$technical+['AttachmentType'=>'InvoiceConfirmation','FileName'=>'operator-confirmation.xml','Content'=>['Size'=>5208]];
    $outgoingWithService=array_replace($outgoing,['Entities'=>[$confirmation,...$entities,$comment]]);
    check(YakovlevRentalDraft::message($outgoingWithService,$seller,$buyer,$files,false)===$out
        && YakovlevRentalDraft::signatureEntity($outgoingWithService,$files)===$main,
        'Service attachments from Diadoc do not hide the unchanged signed document package.');
    $resolutionRequest=$technical+['AttachmentType'=>'ResolutionRequest','Content'=>['Size'=>64]];
    $outgoingWithApproval=array_replace($outgoing,['Entities'=>[$resolutionRequest,$confirmation,...$entities]]);
    check(YakovlevRentalDraft::message($outgoingWithApproval,$seller,$buyer,$files,false)===$out
        && YakovlevRentalDraft::signatureEntity($outgoingWithApproval,$files)===$main,
        'An internal approval request on the approved PDF does not count as a second document.');
    $rejectionId='00000000-0000-0000-0000-000000000010';
    $rejection=$technical+['EntityId'=>$rejectionId,'AttachmentType'=>'XmlSignatureRejection'];
    $rejectionReceipt=array_replace($confirmation,['ParentEntityId'=>$rejectionId]);
    $universal=$technical+['AttachmentType'=>'UniversalMessage'];
    $withRejection=array_replace($outgoing,['Entities'=>[$rejectionReceipt,$universal,...$entities,$rejection]]);
    check(YakovlevRentalDraft::message($withRejection,$seller,$buyer,$files,false)===$out
        && YakovlevRentalDraft::signatureEntity($withRejection,$files)===$main,
        'A refusal and its operator confirmation stay attached to the verified original PDF.');
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($withRejection,
        ['Entities'=>[$rejectionReceipt,...$entities,array_replace($rejection,['ParentEntityId'=>$other])]]),$seller,$buyer,$files,false));
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($withRejection,
        ['Entities'=>[$rejectionReceipt,...$entities,array_replace($rejection,['ParentEntityId'=>$rejectionId])]]),$seller,$buyer,$files,false));
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($withRejection,
        ['Entities'=>[$rejectionReceipt,...$changed,$rejection]]),$seller,$buyer,$files,false));
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($message,
        ['Entities'=>[...$entities,$rejection]]),$seller,$buyer,$files,true));
    $wrongParent=array_replace($confirmation,['ParentEntityId'=>$other]);
    $extraFile=$technical+['AttachmentType'=>'Nonformalized','FileName'=>'extra.pdf','Content'=>['Data'=>base64_encode('%PDF-1.4 extra')]];
    $changedSignature=array_replace($entities[0],['NeedRecipientSignature'=>false]);
    foreach ([[$wrongParent,...$entities],[$extraFile,...$entities],[$confirmation,$changedSignature,$entities[1]]] as $attachments) {
        rejected(fn()=>YakovlevRentalDraft::message(array_replace($outgoing,['Entities'=>$attachments]),$seller,$buyer,$files,false));
    }
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($message,['Entities'=>$entities]),$seller,$buyer,$files,true));
    rejected(fn()=>YakovlevRentalDraft::message(array_replace($outgoing,['Entities'=>$changed]),$seller,$buyer,$files,false));
    $document=['MessageId'=>$out,'EntityId'=>$main,'CounteragentBoxId'=>$buyer,'DocumentDirection'=>'Outbound',
        'SendTimestampTicks'=>'12345','TypeNamedId'=>'Nonformalized','SenderSignatureStatus'=>'SenderSignatureCheckedAndValid'];
    foreach ([
        ['WaitingForRecipientSignature','sent'],['WithRecipientSignature','signed'],
        ['RecipientSignatureRequestRejected','rejected'],['WithRecipientPartiallySignature','review'],
    ] as [$response,$status]) {
        check(YakovlevRentalDraft::outgoingStatus($document+['RecipientResponseStatus'=>$response],$out,$main,$buyer)===$status,
            'Recipient response maps to its own state.');
    }
    $signed=$document+['RecipientResponseStatus'=>'WithRecipientSignature'];
    check(YakovlevRentalDraft::outgoingStatus($signed+['RevocationStatus'=>'RevocationAccepted'],$out,$main,$buyer)==='revoked',
        'Revocation takes precedence over an earlier signature.');
    check(YakovlevRentalDraft::outgoingStatus($signed+['AmendmentRequestMetadata'=>['AmendmentFlags'=>'Requested']],$out,$main,$buyer)==='review',
        'A request to correct the document is not a clean signature.');
    rejected(fn()=>YakovlevRentalDraft::outgoingStatus(array_replace($signed,['CounteragentBoxId'=>$other]),$out,$main,$buyer));
    $agreement=array_replace($signed,['TypeNamedId'=>'SupplementaryAgreement']);
    check(YakovlevRentalDraft::outgoingStatus($agreement,$out,$main,$buyer)==='signed',
        'A matched outgoing addendum can use the dedicated Diadoc document type.');
    rejected(fn()=>YakovlevRentalDraft::outgoingStatus($agreement,$out,$main,$other));
    $contract=array_replace($signed,['TypeNamedId'=>'Contract','RecipientResponseStatus'=>'RecipientSignatureRequestRejected']);
    check(YakovlevRentalDraft::outgoingStatus($contract,$out,$main,$buyer,'contract')==='rejected',
        'A matched outgoing contract retains the refusal when sent with the dedicated Diadoc type.');
    rejected(fn()=>YakovlevRentalDraft::outgoingStatus($contract,$out,$main,$buyer));
    rejected(fn()=>YakovlevRentalDraft::outgoingStatus($agreement,$out,$main,$buyer,'contract'));

    $transformed=array_replace($message,['IsDeleted'=>true,'DraftIsRecycled'=>true,'DraftIsTransformedToMessageIdList'=>[$out]]);
    $revocationId='00000000-0000-0000-0000-000000000011';
    $revocation=$technical+['EntityId'=>$revocationId,'AttachmentType'=>'RevocationRequest'];
    $roaming=$technical+['AttachmentType'=>'RoamingNotification'];
    $revocationRoaming=array_replace($roaming,['ParentEntityId'=>$revocationId]);
    $operatorConfirmation=$technical+['AttachmentType'=>'RoamingConfirmation'];
    $deleted=array_replace($outgoing,['IsDeleted'=>true,
        'Entities'=>[$operatorConfirmation,$revocationRoaming,...$entities,$roaming,$revocation]]);
    $revoked=$agreement+['IsDeleted'=>true,'RevocationStatus'=>'RevocationAccepted'];
    $receipt=['draft_id'=>$draft,'sender'=>$seller,'recipient'=>$buyer];
    $requests=[];
    $reader=static function(array $message,array $document)use($transformed,$seller,$draft,$out,$main,&$requests):YakovlevDiadocApi {
        $exchange=static function(string $method,string $url)use($transformed,$message,$document,$seller,$draft,$out,$main,&$requests):array {
            parse_str(parse_url($url,PHP_URL_QUERY),$query);
            check($method==='GET' && $query['boxId']===$seller,'Status rereads must use the exact sender box over GET.');
            $path=parse_url($url,PHP_URL_PATH);
            $requests[]=[$path,$query['messageId']];
            if ($path==='/V6/GetMessage' && $query['messageId']===$draft) return [200,$transformed];
            if ($path==='/V6/GetMessage' && $query['messageId']===$out) return [200,$message];
            if ($path==='/V3/GetDocument' && $query['messageId']===$out && $query['entityId']===$main) return [200,$document];
            throw new RuntimeException('Unexpected Diadoc status request.');
        };
        $class=new ReflectionClass(YakovlevDiadocApi::class);
        $api=$class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($api,[],APP_ROOT.'/private/integrations/yakovlev-rental-drafts.json',$exchange,true);
        $class->getProperty('closingSeller')->setValue($api,['box'=>$seller]);
        $class->getProperty('accessToken')->setValue($api,'training');
        return $api;
    };
    check($reader($deleted,$revoked)->rentalDraftStatus($receipt,$files,'document')
        ===['outgoing_id'=>$out,'entity_id'=>$main,'status'=>'revoked'],
        'The scheduled reader verifies a deleted, revoked supplementary agreement with roaming evidence.');
    check($requests===[['/V6/GetMessage',$draft],['/V6/GetMessage',$out],['/V3/GetDocument',$out]],
        'The scheduled reader follows the exact outgoing attachment from the recorded draft.');
    $requested=array_replace($revoked,['RevocationStatus'=>'RevocationIsRequestedByMe']);
    rejected(fn()=>$reader($deleted,$requested)->rentalDraftStatus($receipt,$files,'document'));
    rejected(fn()=>$reader($deleted,array_replace($revoked,['CounteragentBoxId'=>$other]))->rentalDraftStatus($receipt,$files,'document'));
    $detached=array_replace($deleted,['Entities'=>[
        $operatorConfirmation,$revocationRoaming,...$entities,$roaming,array_replace($revocation,['ParentEntityId'=>$other])]]);
    rejected(fn()=>$reader($detached,$revoked)->rentalDraftStatus($receipt,$files,'document'));
    rejected(fn()=>$reader($deleted,$revoked)->rentalDraftStatus($receipt,$files,'contract'));
    rejected(fn()=>$reader($deleted,$revoked)->rentalDraftStatus($receipt,$files));
    rejected(fn()=>YakovlevRentalDraft::message($transformed,$seller,$buyer,$files,true,true));
} finally {
    foreach ($files as $file) unlink($file['path']);
}
echo "PASS: exact EDO box, approved attachment hashes, draft/dispatch distinction and signature request\n";
