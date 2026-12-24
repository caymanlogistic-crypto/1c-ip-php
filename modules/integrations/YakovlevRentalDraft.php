<?php
declare(strict_types=1);
namespace Modules\Integrations;

use RuntimeException;

final class YakovlevRentalDraft
{
    private const SERVICE_ATTACHMENTS = [
        'AttachmentComment',
        'InvoiceConfirmation',
        'InvoiceReceipt',
        'ResolutionRequest',
    ];
    private const OUTGOING_SERVICE_ATTACHMENTS = [
        'XmlSignatureRejection',
        'SignatureRequestRejection',
        'RevocationRequest',
        'Receipt',
        'UniversalMessage',
    ];
    private const ROAMING_SERVICE_ATTACHMENTS = ['RoamingNotification','RoamingConfirmation'];

    public static function box(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $id=str_replace('-','',strtolower(preg_replace('/@diadoc\.ru$/i','',$value)));
        return preg_match('/\A[0-9a-f]{32}\z/D',$id)
            ?vsprintf('%s-%s-%s-%s-%s',[substr($id,0,8),substr($id,8,4),substr($id,12,4),substr($id,16,4),substr($id,20)])
            :null;
    }

    public static function recipient(iterable $rows, array $identity, string $sender): string
    {
        $matches=[];
        foreach ($rows as $row) {
            $organization=$row['Organization'] ?? [];
            if (($row['CurrentStatus'] ?? null)!=='IsMyCounteragent'
                || empty($organization['IsActive']) || !empty($organization['IsTest'])
                || ($organization['Inn'] ?? null)!==$identity['inn']
                || (string)($organization['Kpp'] ?? '')!==$identity['kpp']) continue;
            foreach ($organization['Boxes'] ?? [] as $box) {
                if (!empty($box['IsDisabled'])) continue;
                $id=self::box($box['BoxIdGuid'] ?? $box['BoxId'] ?? null);
                if ($id===null || $id===$sender) continue;
                if (strcasecmp((string)($organization['FnsParticipantId'] ?? ''),$identity['edo_id'])===0
                    || self::box($identity['edo_id'])===$id) $matches[$id]=true;
            }
        }
        if (count($matches)!==1) {
            throw new RuntimeException('Диадок не подтвердил один действующий ящик по ИНН, КПП и ID ЭДО из карточки.',409);
        }
        return array_key_first($matches);
    }

    public static function attachments(array $files,bool $allowWord=false): array
    {
        if (!$files || count($files)>10) throw new RuntimeException('В черновик можно приложить до десяти файлов.',422);
        $result=[];
        $bytes=0;
        $names=[];
        foreach ($files as $index=>$file) {
            $name=$file['filename'];
            $contents=file_get_contents($file['path']);
            $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            $word=$allowWord && $extension==='docx';
            if (!is_string($contents) || (!$word && ($extension!=='pdf' || !str_starts_with($contents,'%PDF-')))
                || !hash_equals($file['sha256'],hash('sha256',$contents))
                || !preg_match('/\A[^\/\\\\\x00-\x1f]+\.(?:pdf|docx)\z/uiD',$name) || isset($names[$name])) {
                throw new RuntimeException($allowWord?'Проверьте формат и имена вложений перед сохранением черновика.'
                    :'Проверьте PDF и имена вложений перед сохранением черновика.',409);
            }
            if ($word) \Modules\Rental\Documents::validateFile($file['path'],'docx');
            $names[$name]=true;
            $bytes+=strlen($contents);
            if ($bytes>10*1024*1024) throw new RuntimeException('Размер файлов в черновике превышает 10 МБ.',422);
            $result[]=['TypeNamedId'=>'Nonformalized','NeedRecipientSignature'=>$file['need_recipient_signature'] ?? ($index===0),
                'SignedContent'=>['Content'=>base64_encode($contents)], 'Metadata'=>[['Key'=>'FileName','Value'=>$name]]];
        }
        return $result;
    }

    public static function message(array $message, string $sender, string $recipient, array $files, bool $draft,
        bool $checkDeletedAgreement = false): string
    {
        $id=self::box($message['MessageId'] ?? null);
        if ($id===null || ($message['IsDraft'] ?? null)!==$draft
            || (!empty($message['IsDeleted']) && ($draft || !$checkDeletedAgreement))
            || !empty($message['DraftIsRecycled']) || self::box($message['FromBoxId'] ?? null)!==$sender
            || self::box($message['ToBoxId'] ?? null)!==$recipient) {
            throw new RuntimeException('Диадок вернул другой документ или ящик. Проверьте пакет в Диадоке.',409);
        }
        $expected=[];
        foreach ($files as $index=>$file) {
            $key=$draft?$file['filename']:$file['sha256'];
            $expected[$key][]=[$file['sha256'],$file['need_recipient_signature'] ?? ($index===0)];
        }
        $matchedIds=[];
        $serviceParents=[];
        $serviceIds=[];
        $serviceTypes=$draft?self::SERVICE_ATTACHMENTS:[...self::SERVICE_ATTACHMENTS,...self::OUTGOING_SERVICE_ATTACHMENTS];
        if (!$draft && $checkDeletedAgreement) $serviceTypes=[...$serviceTypes,...self::ROAMING_SERVICE_ATTACHMENTS];
        foreach ($message['Entities'] ?? [] as $entity) {
            if (($entity['EntityType'] ?? null)!=='Attachment') continue;
            if (in_array($entity['AttachmentType']??null,$serviceTypes,true)
                && empty($entity['DocumentInfo']) && empty($entity['NeedRecipientSignature'])) {
                $parent=self::box($entity['ParentEntityId']??null);
                $serviceParents[]=$parent;
                $serviceId=self::box($entity['EntityId']??null);
                if (!$draft && $serviceId!==null) $serviceIds[$serviceId]=$parent;
                continue;
            }
            $body=base64_decode((string)($entity['Content']['Data'] ?? ''),true);
            $hash=is_string($body)?hash('sha256',$body):'';
            $key=$draft?($entity['FileName'] ?? ''):$hash;
            $index=array_search([$hash,!empty($entity['NeedRecipientSignature'])],$expected[$key]??[],true);
            if ($index===false) {
                throw new RuntimeException('Состав вложений в Диадоке отличается от согласованного пакета.',409);
            }
            unset($expected[$key][$index]);
            if (!$expected[$key]) unset($expected[$key]);
            $entityId=self::box($entity['EntityId']??null);
            if ($entityId!==null) $matchedIds[$entityId]=true;
        }
        if ($expected) throw new RuntimeException('В Диадоке найдены не все файлы пакета.',409);
        foreach ($serviceParents as $parent) {
            if (!self::belongsToPackage($parent,$matchedIds,$serviceIds)) {
                throw new RuntimeException('Состав вложений в Диадоке отличается от согласованного пакета.',409);
            }
        }
        return $id;
    }

    private static function belongsToPackage(?string $parent,array $matchedIds,array $serviceIds): bool
    {
        $seen=[];
        while ($parent!==null && !isset($seen[$parent])) {
            if (isset($matchedIds[$parent])) return true;
            $seen[$parent]=true;
            $parent=$serviceIds[$parent]??null;
        }
        return false;
    }

    public static function signatureEntity(array $message,array $files): string
    {
        $matches=[];
        foreach ($message['Entities']??[] as $entity) {
            if (($entity['EntityType']??null)!=='Attachment' || empty($entity['NeedRecipientSignature'])) continue;
            $content=base64_decode((string)($entity['Content']['Data']??''),true);
            $id=self::box($entity['EntityId']??null);
            if ($id!==null && is_string($content) && hash_equals($files[0]['sha256'],hash('sha256',$content))) {
                $matches[]=$id;
            }
        }
        if (count($matches)!==1) throw new RuntimeException('Диадок не подтвердил файл соглашения для проверки подписи.',409);
        return $matches[0];
    }

    public static function outgoingStatus(array $document,string $messageId,string $entityId,string $recipient,
        string $kind='document',bool $messageDeleted=false): string
    {
        $revoked=($document['RevocationStatus']??null)==='RevocationAccepted';
        if (self::box($document['MessageId']??null)!==$messageId || self::box($document['EntityId']??null)!==$entityId
            || self::box($document['CounteragentBoxId']??null)!==$recipient
            || ($document['DocumentDirection']??null)!=='Outbound' || empty($document['SendTimestampTicks'])
            || !in_array($document['TypeNamedId']??null,['Nonformalized',$kind==='contract'?'Contract':'SupplementaryAgreement'],true)
            || (($messageDeleted || !empty($document['IsDeleted'])) && !($kind==='document' && $revoked))) {
            throw new RuntimeException('Диадок не подтвердил исходящее соглашение в указанном ящике.',409);
        }
        if ($revoked) return 'revoked';
        foreach (['AmendmentRequestMetadata','RecipientResponseAmendmentRequestMetadata'] as $name) {
            if (!in_array($document[$name]['AmendmentFlags']??'None',['None',0],true)) return 'review';
        }
        if (!in_array($document['RevocationStatus']??'RevocationStatusNone',
            ['RevocationStatusNone','RevocationRejected'],true)) return 'review';
        return match ($document['RecipientResponseStatus']??null) {
            'WithRecipientSignature'=>($document['SenderSignatureStatus']??null)==='SenderSignatureCheckedAndValid'?'signed':'review',
            'RecipientSignatureRequestRejected'=>'rejected',
            'InvalidRecipientSignature','WithRecipientPartiallySignature'=>'review',
            'WaitingForRecipientSignature'=>'sent',
            default=>'review',
        };
    }
}
