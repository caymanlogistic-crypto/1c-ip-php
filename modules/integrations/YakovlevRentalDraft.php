<?php
declare(strict_types=1);
namespace Modules\Integrations;

use RuntimeException;

final class YakovlevRentalDraft
{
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

    public static function attachments(array $files): array
    {
        if (!$files || count($files)>10) throw new RuntimeException('В черновик можно приложить до десяти файлов.',422);
        $result=[];
        $bytes=0;
        $names=[];
        foreach ($files as $index=>$file) {
            $name=$file['filename'];
            $contents=file_get_contents($file['path']);
            if (!is_string($contents) || !str_starts_with($contents,'%PDF-')
                || !hash_equals($file['sha256'],hash('sha256',$contents))
                || !preg_match('/\A[^\/\\\\\x00-\x1f]+\.pdf\z/uiD',$name) || isset($names[$name])) {
                throw new RuntimeException('Проверьте PDF и имена вложений перед сохранением черновика.',409);
            }
            $names[$name]=true;
            $bytes+=strlen($contents);
            if ($bytes>10*1024*1024) throw new RuntimeException('Размер файлов в черновике превышает 10 МБ.',422);
            $result[]=['TypeNamedId'=>'Nonformalized','NeedRecipientSignature'=>$file['need_recipient_signature'] ?? ($index===0),
                'SignedContent'=>['Content'=>base64_encode($contents)], 'Metadata'=>[['Key'=>'FileName','Value'=>$name]]];
        }
        return $result;
    }

    public static function message(array $message, string $sender, string $recipient, array $files, bool $draft): string
    {
        $id=self::box($message['MessageId'] ?? null);
        if ($id===null || ($message['IsDraft'] ?? null)!==$draft || !empty($message['IsDeleted'])
            || !empty($message['DraftIsRecycled']) || self::box($message['FromBoxId'] ?? null)!==$sender
            || self::box($message['ToBoxId'] ?? null)!==$recipient) {
            throw new RuntimeException('Диадок вернул другой документ или ящик. Проверьте пакет в Диадоке.',409);
        }
        $expected=[];
        foreach ($files as $index=>$file) $expected[$file['filename']]=[$file['sha256'],$file['need_recipient_signature'] ?? ($index===0)];
        foreach ($message['Entities'] ?? [] as $entity) {
            if (($entity['EntityType'] ?? null)!=='Attachment') continue;
            $name=$entity['FileName'] ?? '';
            $body=base64_decode((string)($entity['Content']['Data'] ?? ''),true);
            if (!is_string($body) || !isset($expected[$name])
                || $expected[$name]!==[hash('sha256',$body),!empty($entity['NeedRecipientSignature'])]) {
                throw new RuntimeException('Состав вложений в Диадоке отличается от согласованного пакета.',409);
            }
            unset($expected[$name]);
        }
        if ($expected) throw new RuntimeException('В Диадоке найдены не все файлы пакета.',409);
        return $id;
    }
}
