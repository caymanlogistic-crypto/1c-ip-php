<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\YakovlevRentalDraft;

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
} finally {
    foreach ($files as $file) unlink($file['path']);
}
echo "PASS: exact EDO box, approved attachment hashes, draft/dispatch distinction and signature request\n";
