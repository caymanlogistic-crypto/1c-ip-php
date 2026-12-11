<?php
declare(strict_types=1);
namespace Modules\Rental;

use Closure;
use Modules\Integrations\YakovlevDiadocApi;
use PDO;
use RuntimeException;
use Throwable;

final class AddendumEdoStatus
{
    private const LABELS=[
        'sent'=>'Отправлено в Диадоке · ожидает подписи',
        'signed'=>'Подписано в Диадоке',
        'rejected'=>'В Диадоке отказано в подписи',
        'revoked'=>'Аннулировано в Диадоке',
        'review'=>'Требуется сверка в Диадоке',
    ];

    public static function forDocument(PDO $db,array $document): ?array
    {
        if (!in_array($document['status'],['approved','sent'],true)) return null;
        $intent=PacketEdoDelivery::latest($db,'document',(int)$document['id']);
        if (!$intent || !self::matchesVersion($intent,$document)) return null;
        $receipt=Importer::decodeExact($intent['receipt_json']??'{}');
        $observation=$receipt['observation']??[];
        $state=$observation['status']??null;
        if (!isset(self::LABELS[$state])) return null;
        try {
            self::verifiedPayload($db,$intent,$document);
        } catch (RuntimeException) {
            return null;
        }
        return ['status'=>$state,'label'=>self::LABELS[$state],'checked_at'=>$observation['checked_at']];
    }

    private static function matchesVersion(array $intent,array $document): bool
    {
        return (int)$document['version']===(int)$intent['entity_version']+($document['status']==='sent'?1:0);
    }

    public static function observed(array $receipt,array $result): array
    {
        $previousId=$receipt['outgoing_id']??$receipt['observation']['outgoing_id']??null;
        if ($previousId!==null && $previousId!==$result['outgoing_id']) {
            throw new RuntimeException('Исходящий пакет в Диадоке изменился. Нужна ручная сверка.',409);
        }
        if (isset($receipt['observation']['entity_id'],$result['entity_id'])
            && $receipt['observation']['entity_id']!==$result['entity_id']) {
            throw new RuntimeException('Подписываемый файл в Диадоке изменился. Нужна ручная сверка.',409);
        }
        $receipt['observation']=$result+['checked_at'=>date(DATE_ATOM)];
        return $receipt;
    }

    private static function verifiedPayload(PDO $db,array $intent,array $document): array
    {
        $payload=PacketEdoDelivery::payload($intent);
        if (!hash_equals($intent['baseline_hash'],hash('sha256',Importer::canonicalJson($payload)))) {
            throw new RuntimeException('Подтверждённый пакет изменился.');
        }
        $contract=Service::get($db,'contracts',(int)$document['contract_id']);
        $party=Service::get($db,'parties',(int)$contract['party_id']);
        if (Importer::canonicalJson(PartyDeliveryChannel::edoRecipient($party))!==Importer::canonicalJson($payload['recipient'])) {
            throw new RuntimeException('Получатель ЭДО изменился.');
        }
        return $payload;
    }

    public static function sync(PDO $db,?Closure $reader=null): array
    {
        if ($reader!==null && (PHP_SAPI!=='cli' || getenv('APP_STAND'))) throw new RuntimeException('DIADOC_LOCAL_ACTION',403);
        $query=$db->prepare("SELECT i.* FROM rental_delivery_intents i
            JOIN rental_documents d ON d.id=i.entity_id
            WHERE i.entity_type='document' AND i.provider='diadoc' AND i.operation=?
                AND i.status IN ('draft','accepted','claimed','unknown')
                AND d.status IN ('approved','sent')
                AND d.version=i.entity_version+IF(d.status='sent',1,0)
                AND JSON_UNQUOTE(JSON_EXTRACT(i.receipt_json,'$.draft_id'))<>''
                AND ".WorkspaceReset::visibleSql('d')."
            ORDER BY COALESCE(JSON_UNQUOTE(JSON_EXTRACT(i.receipt_json,'$.status_checked_at')),'') ASC,
                i.created_at ASC,i.id ASC LIMIT 20");
        $query->execute([PacketEdoDelivery::OPERATION]);
        $intents=$query->fetchAll(PDO::FETCH_ASSOC);
        $counts=['checked'=>0,'verified'=>0,'failed'=>0];
        if (!$intents) return $counts;
        $read=$reader??YakovlevDiadocApi::rentalStatusReader(...);
        return $read(static function(Closure $status) use ($db,$intents,$counts): array {
            foreach ($intents as $intent) {
                $latest=PacketEdoDelivery::latest($db,'document',(int)$intent['entity_id']);
                if (($latest['id']??null)!==$intent['id']) continue;
                $receipt=Importer::decodeExact($intent['receipt_json']);
                $counts['checked']++;
                try {
                    $document=Service::get($db,'rental_documents',(int)$intent['entity_id']);
                    $payload=self::verifiedPayload($db,$intent,$document);
                    $result=$status($receipt,$payload['attachments']);
                    if ($result!==null) {
                        $receipt=self::observed($receipt,$result);
                        $counts['verified']++;
                    }
                } catch (Throwable) {
                    $counts['failed']++;
                }
                $receipt['status_checked_at']=date(DATE_ATOM);
                self::save($db,$intent,$receipt);
            }
            return $counts;
        });
    }

    private static function save(PDO $db,array $intent,array $receipt): void
    {
        // A manual check or a new document version can finish while the provider is being read.
        $query=$db->prepare("UPDATE rental_delivery_intents i JOIN rental_documents d ON d.id=i.entity_id
            SET i.receipt_json=? WHERE i.id=? AND i.baseline_hash=? AND i.status=? AND i.receipt_json=CAST(? AS JSON)
            AND d.status IN ('approved','sent') AND d.version=i.entity_version+IF(d.status='sent',1,0)");
        $query->execute([Importer::json($receipt),$intent['id'],$intent['baseline_hash'],$intent['status'],$intent['receipt_json']]);
    }
}
