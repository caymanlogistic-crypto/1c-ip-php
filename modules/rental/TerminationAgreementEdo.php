<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config,YakovlevDiadocApi};
use PDO;
use RuntimeException;

final class TerminationAgreementEdo
{
    public const DRAFT='termination.edo-draft';
    public const CHECK='termination.edo-status';
    public const ACTIONS=[self::DRAFT,self::CHECK];

    public static function archive(PDO $db,string $sha): ?array
    {
        $query=$db->prepare("SELECT DISTINCT d.id,d.raw_path,d.raw_sha256,d.status
            FROM external_documents d JOIN external_files f ON f.document_id=d.id
            WHERE d.provider='diadoc' AND d.account_id=? AND f.provenance='original' AND f.sha256=?");
        $query->execute([YakovlevDiadocApi::SELLER_BOX,$sha]);
        $found=[];
        foreach ($query as $item) {
            try {
                $raw=Importer::decodeExact(Config::store()->read($item['raw_path'],$item['raw_sha256']));
            } catch (RuntimeException|\JsonException) {
                return ['status'=>'review'];
            }
            $raw=$raw['fields']['record']??$raw;
            if (($raw['direction']??null)!=='Outbound' || ($raw['transport']??null)!=='diadoc_api') continue;
            $found[]=['id'=>$item['id'],'status'=>match($item['status']) {
                'Ожидается подпись контрагента'=>'sent',
                default=>'review',
            }];
        }
        return match(count($found)) {
            0=>null,1=>$found[0],default=>['status'=>'review'],
        };
    }

    public static function position(PDO $db,array $contract,array $review): array
    {
        $intent=PacketEdoDelivery::latest($db,'termination',(int)$contract['id']);
        $archive=self::archive($db,(string)$review['sha256']);
        if ($intent) {
            $payload=PacketEdoDelivery::payload($intent);
            if (($payload['file_id']??null)!==$review['file_id']
                && in_array($intent['status'],['draft','accepted','claimed','unknown'],true)) {
                return self::outgoingPosition('review');
            }
            if ($intent['status']==='accepted') {
                $receipt=Importer::decodeExact($intent['receipt_json']);
                return self::outgoingPosition($receipt['observation']['status']??'review')
                    +['check'=>PacketEdoDelivery::canCheck($intent),'archive_id'=>$archive['id']??null];
            }
            if (!$archive && in_array($intent['status'],['claimed','unknown','draft'],true)) {
                return ['state'=>'edo_draft','stage'=>$intent['status']==='draft'
                    ? 'Черновик в Диадоке' : 'Результат сохранения черновика требует сверки',
                    'owner'=>'accountant','check'=>PacketEdoDelivery::canCheck($intent)];
            }
        }
        if ($archive) return self::outgoingPosition($archive['status'])+['archive_id'=>$archive['id']??null];
        $partyId=(int)$contract['party_id'];
        if (PersonalDocumentHandoff::forParty($db,$partyId)) {
            return ['state'=>'signing','stage'=>'Передать на подпись лично','owner'=>'manager'];
        }
        $mode=PartyDeliveryChannel::read($db,$partyId)['mode'];
        return ['state'=>'ready_to_send','stage'=>'Готово к отправке','owner'=>'accountant','draft'=>$mode!=='email',
            'accountant_return'=>($intent['status'] ?? null)!=='prepared'];
    }

    private static function outgoingPosition(string $status): array
    {
        return match($status) {
            'sent'=>['state'=>'awaiting_signature','stage'=>'Ожидает подписи арендатора','owner'=>null],
            'signed'=>['state'=>'signed_in_edo','stage'=>'Подписано в Диадоке · приложить подписанный файл','owner'=>'manager'],
            default=>['state'=>'edo_review','stage'=>'Сверить исходящее соглашение в Диадоке','owner'=>'accountant'],
        };
    }

    public static function payload(PDO $db,array $contract): array
    {
        $data=FinalSettlement::read($db,(int)$contract['id']);
        $review=$data['agreement_review']??[];
        if ($contract['status']!=='reconciling' || empty($contract['finish_date'])
            || ($data['agreement']['state']??'unresolved')!=='unresolved' || ($review['state']??null)!=='signing') {
            throw new RuntimeException('Соглашение ещё не согласовано или работа с ним уже завершена.',409);
        }
        $file=FinalSettlement::draftFile($db,$contract);
        if (!$file || $file['id']!==$review['file_id'] || !hash_equals($file['sha256'],$review['sha256'])) {
            throw new RuntimeException('Откройте актуальный согласованный проект соглашения.',409);
        }
        Evidence::integrity($file);
        $path=APP_ROOT.'/.local/documents/'.basename($file['path']);
        $extension=strtolower(pathinfo($file['filename'],PATHINFO_EXTENSION));
        if (!in_array($extension,['docx','pdf'],true)) {
            throw new RuntimeException('Для Диадока нужен согласованный DOCX или PDF.',422);
        }
        Documents::validateFile($path,$extension);
        $partyId=(int)$contract['party_id'];
        $channel=PartyDeliveryChannel::read($db,$partyId);
        if ($channel['mode']==='email' || PersonalDocumentHandoff::forParty($db,$partyId)) {
            throw new RuntimeException('В карточке контрагента выбран другой способ передачи документов.',409);
        }
        return [
            'file_id'=>$file['id'],'finish_date'=>$contract['finish_date'],'channel'=>$channel,
            'recipient'=>PartyDeliveryChannel::edoRecipient(Service::get($db,'parties',$partyId)),
            'attachments'=>[['filename'=>$file['filename'],'sha256'=>$file['sha256'],'path'=>$path]],
        ];
    }
}
