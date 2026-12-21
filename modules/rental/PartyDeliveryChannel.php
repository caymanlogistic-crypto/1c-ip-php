<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Audit, DB};
use PDO;
use RuntimeException;

final class PartyDeliveryChannel
{
    public const SAVE = 'party.delivery-channel';
    public const OPTIONS = ['email'=>'Электронная почта', 'edo'=>'ЭДО', 'both'=>'ЭДО и электронная почта'];

    public static function read(PDO $db, int $partyId): array
    {
        return DirectoryDetails::read($db,'party_delivery',$partyId) + ['mode'=>'email','revision'=>0];
    }

    public static function save(PDO $db, array $actor, array $input): array
    {
        Service::roles(DirectoryRules::partySaveRoles((int)$input['id']));
        Access::pages(['parties'],2);
        $id=(int)$input['id'];
        $party=Service::get($db,'parties',$id);
        if ($party['blocked'] || WorkspaceReset::hidden($party)) throw new RuntimeException('Настройки контрагента недоступны.',403);
        FileOrder::lock($db);
        $current=self::read($db,$id);
        if ((string)($input['version'] ?? '')!==(string)$current['revision']) {
            throw new RuntimeException('Настройка изменилась. Откройте карточку заново.',409);
        }
        $mode=$input['delivery_channel'] ?? null;
        if (!is_string($mode) || !isset(self::OPTIONS[$mode])) throw new RuntimeException('Выберите канал доставки.',422);
        if ($mode===$current['mode']) return ['id'=>$id,'message'=>'Канал доставки сохранён.'];
        if ($mode!=='email') self::edoRecipient($party);
        $query=$db->prepare("SELECT i.id FROM rental_delivery_intents i
            LEFT JOIN rental_documents d ON i.entity_type='document' AND d.id=i.entity_id
            JOIN contracts c ON c.id=IF(i.entity_type IN ('contract','termination'),i.entity_id,d.contract_id)
            WHERE c.party_id=? AND i.operation IN ('contract-packet','addendum-packet','rental-edo-draft')
            AND i.status IN ('claimed','unknown') LIMIT 1 FOR UPDATE");
        $query->execute([$id]);
        if ($query->fetchColumn()) throw new RuntimeException('Сначала уточните результат текущей доставки.',409);
        $next=['mode'=>$mode,'revision'=>(int)$current['revision']+1];
        DirectoryDetails::store($db,'party_delivery',$id,$next);
        Audit::record(self::SAVE,'party',$id,$current,$next);
        return ['id'=>$id,'message'=>'Канал доставки сохранён.'];
    }

    public static function edoRecipient(array $party): array
    {
        $inn=trim((string)$party['inn']);
        $kpp=trim((string)$party['kpp']);
        $id=trim((string)$party['edo_id']);
        if (!preg_match('/\A(?:\d{10}|\d{12})\z/D',$inn)
            || ($kpp==='' ? strlen($inn)!==12 : !preg_match('/\A\d{9}\z/D',$kpp))
            || trim((string)$party['edo'])===''
            || !preg_match('/\A[A-Za-z0-9-]{15,85}\z/D',$id)) {
            throw new RuntimeException('Проверьте ИНН, КПП, оператора и идентификатор ЭДО в карточке контрагента.',422);
        }
        return ['inn'=>$inn,'kpp'=>$kpp,'edo_id'=>$id];
    }

    public static function form(array $party): string
    {
        $settings=self::read(DB::pdo(),(int)$party['id']);
        $select=DirectoryUi::select('delivery_channel','Канал для договоров и ДС',self::OPTIONS,$settings['mode'],true);
        $help='<p class="registry-ui-modal-help">При выборе ЭДО пакет сохраняется в черновиках Диадока. Отправьте его из Диадока после проверки.</p>';
        [$body,$button]=DirectoryUi::form(self::SAVE,['id'=>$party['id'],'version'=>$settings['revision']],$select.$help);
        return RentalUI::reviewModal('Доставка документов',$body,$button,'parties',closeLabel:'Вернуться');
    }
}
