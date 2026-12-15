<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth, DB, PagePolicy};
use Modules\Integrations\OnecOperationsView;
use RuntimeException;

final class ContractPacketNext
{
    public const URL='/rental/contract-packet-next';
    public const PARTY_URL='/rental/contract-packet-party';
    public const OPTIONS=[
        'party'=>'Внести контрагента в 1С',
        'invoices'=>'Выставить первые счета',
        'edo'=>'Подготовить пакет для Диадока',
    ];

    public static function options(bool $personal): array
    {
        return $personal ? array_diff_key(self::OPTIONS,['edo'=>true]) : self::OPTIONS;
    }

    public static function selected(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter(array_keys(self::OPTIONS),static fn(string $key): bool=>in_array($key,$value,true)))
            : [];
    }

    public static function route(int $id,array $selected=[]): string
    {
        return self::URL.'?'.http_build_query(['id'=>$id,'packet_next'=>$selected]);
    }

    public static function available(array $contract): bool
    {
        $actor=Auth::user();
        if (!$actor || $actor['role']!=='accountant' || !Auth::can('finance.write')
            || PagePolicy::level('rental.approvals',$actor)<2 || $contract['status']!=='active') return false;
        $query=DB::pdo()->prepare("SELECT 1 FROM rental_packet_confirmations
            WHERE record_kind='contract' AND record_id=? AND record_version=? AND actor_id=? AND auth_version=?");
        $query->execute([$contract['id'],$contract['version'],$actor['id'],$actor['auth_version']]);
        return (bool)$query->fetchColumn();
    }

    private static function confirmedContract(): array
    {
        $contract=Access::contract((int)($_GET['id']??0),2);
        if (!self::available($contract)) throw new RuntimeException('Действия по пакету доступны бухгалтеру по действующему договору.',403);
        $packet=NativePacket::current(DB::pdo(),'contract',(int)$contract['id'],Auth::user(),'prepare');
        if (($packet['state']??'')!=='confirmed') throw new RuntimeException('Действия доступны после подтверждения актуального пакета.',409);
        return [$contract,$packet];
    }

    public static function page(): string
    {
        [$contract,$packet]=self::confirmedContract();
        $id=(int)$contract['id'];
        $party=$packet['party'];
        $personal=PersonalDocumentHandoff::forParty(DB::pdo(),(int)$party['id']);
        $options=self::options($personal);
        $steps=array_intersect(self::selected($_GET['packet_next']??[]),array_keys($options));
        if (!$steps) $steps=array_keys($options);
        $body=RentalUI::pairs([['Договор',$contract['number']],['Контрагент',$party['name']]]);
        foreach ($steps as $step) {
            $content=match ($step) {
                'party'=>'<a class="btn btn-secondary" href="'.self::PARTY_URL.'?id='.$id.'">Открыть проверку в 1С</a>',
                'invoices'=>RentalUI::button('Открыть первые счета',InitialInvoiceCard::route($id)),
                'edo'=>self::edo($contract,$party),
            };
            $body.=RentalUI::reviewSection(self::OPTIONS[$step],$content);
        }
        return RentalUI::reviewModal('Договор подтверждён',$body,'','contracts-active');
    }

    private static function edo(array $contract,array $party): string
    {
        $channel=PartyDeliveryChannel::read(DB::pdo(),(int)$party['id'])['mode'];
        $body='';
        if (!$contract['signed'] && in_array($channel,['edo','both'],true)) {
            $body=RentalUI::button('Открыть пакет ЭДО','/rental/action-form?'.http_build_query([
                'id'=>$contract['id'],'action'=>'contract.send',
            ]));
        } elseif (!$contract['signed']) {
            $body='<p class="registry-ui-modal-text">Для подготовки пакета выберите ЭДО в карточке контрагента.</p>'
                .RentalUI::button('Карточка контрагента','/rental/party?id='.(int)$party['id']);
        }
        return $body.'<p class="registry-ui-modal-help">Если обмен с арендатором ещё не настроен, приглашение можно отправить в Диадоке.</p>'
            .'<a class="btn btn-secondary" href="https://diadoc.kontur.ru/" target="_blank" rel="noopener">Открыть Диадок</a>';
    }

    public static function party(): string
    {
        [$contract,$packet]=self::confirmedContract();
        return OnecOperationsView::partySubject($contract,$packet['party']);
    }
}
