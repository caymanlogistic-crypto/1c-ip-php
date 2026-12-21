<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth, DB, Http, View};
use RuntimeException;

final class PacketSendCard
{
    public static function render(string $kind, array $record): string
    {
        Service::roles(['accountant']);
        Auth::requirePermission('finance.write');
        $activeContract=PacketEdoDelivery::activeUnsignedContract($kind,$record);
        if ($record['status'] !== 'approved' && !$activeContract) throw new RuntimeException('Пакет ещё не подтверждён бухгалтером.', 409);

        $db = DB::pdo();
        $id = (int)$record['id'];
        $title = $kind === 'document' ? 'Отправка допсоглашения' : 'Отправка договора';
        $latest = Delivery::presentation($db, $kind, $id, includeSelection:true);
        if (in_array($latest['status'] ?? null, ['claimed', 'unknown'], true)) {
            return RentalUI::reviewModal($title, RentalUI::alert('Проверьте текущую отправку',
                $latest['message'], 'warning'), '', 'approvals', closeLabel:'Вернуться');
        }

        $packet = NativePacket::current($db, $kind, $id, Auth::user(), 'prepare');
        if (($packet['state'] ?? '') !== 'confirmed') throw new RuntimeException('Подтвердите актуальный пакет.', 409);
        $file = $packet['context']['file'];
        $mode = PartyDeliveryChannel::read($db,(int)$packet['party']['id'])['mode'];
        if ($activeContract && $mode==='email') throw new RuntimeException('Выберите ЭДО в карточке контрагента.',409);
        $edo = $mode==='email' ? null : PacketEdoDelivery::forPacket($db,$kind,$record);
        $edoStatus = $edo['status'] ?? '';
        $draftReady = in_array($edoStatus,['draft','accepted'],true);
        $checkReady = PacketEdoDelivery::canCheck($edo);
        $frozen = $draftReady || in_array($edoStatus,['claimed','unknown'],true);
        $edoSelection = $frozen ? PacketEdoDelivery::payload($edo)['invoice_ids'] : null;
        $label = $kind === 'document'
            ? 'ДС № '.$record['number'].' к договору № '.$packet['contract']['number']
            : 'Договор № '.$record['number'];
        $filename = pathinfo($file['filename'], PATHINFO_FILENAME).'.pdf';
        $main = '<span class="registry-ui-modal-summary">'.View::e($label).'</span>'
            .'<div class="registry-ui-modal-text"><a href="/rental/download?id='.View::e($file['id']).'" download>'
            .View::e($filename).'</a></div>';
        if (strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION)) !== 'pdf') {
            $main = '<span class="registry-ui-modal-summary">'.View::e($label).'</span>'
                .'<div class="registry-ui-modal-text">'.View::e($filename).' · <a href="/rental/download?id='
                .View::e($file['id']).'" download>Скачать согласованный Word</a></div>';
        }
        $main = RentalUI::reviewSection('Документ', $main);

        $rows = [];
        foreach ($activeContract?[]:$packet['invoices'] as $invoice) {
            $invoiceLabel = 'Счёт № '.$invoice['number'];
            $selected = $edoSelection ?? $latest['invoice_ids'] ?? null;
            $checked = $selected===null || in_array((int)$invoice['id'],$selected,true);
            $invoiceValue = (int)$invoice['id'];
            $rows[] = [
                '<label class="registry-ui-checkbox"><input type="checkbox" name="send_invoice_ids[]" value="'
                .$invoiceValue.'"'.($checked ? ' checked' : '').($frozen ? ' disabled' : '').'><span>'.View::e($invoiceLabel)
                .' · '.View::e($invoice['kind']).'</span></label>'
                .($frozen && $checked ? PremisesActsCard::hidden('send_invoice_ids[]',$invoiceValue) : ''),
                Controller::money($invoice['amount']),
            ];
        }
        $invoices = $rows
            ? '<p class="registry-ui-modal-help">В пакет войдут отмеченные счета. Остальные можно отправить отдельно из раздела «Счета и оплаты».</p>'
                .'<div class="registry-ui-review-terms">'.Controller::table(['Счёт', 'Сумма'], $rows,
                    ['text', 'money'], columnWidths:['text', 'money'], inferRowLinks:false, horizontalScroll:true).'</div>'
            : ($activeContract
                ? '<p class="registry-ui-modal-text">В этом черновике будет договор. Счета отправляются отдельно из раздела «Счета и оплаты».</p>'
                : '<p class="registry-ui-modal-text">Счетов в пакете нет.</p>');
        $notice = PacketEdoDelivery::notice($edo);
        if ($notice==='' && $mode==='both' && !$activeContract) {
            $notice='Сначала сохраните черновик в Диадоке. Затем отправьте тот же пакет по электронной почте.';
        }
        $body = '<form id="packet-send" method="post" action="/rental/action" data-form-error-notification>'
            .PremisesActsCard::hidden('_csrf', Http::csrf())
            .PremisesActsCard::hidden('id', $id)
            .PremisesActsCard::hidden('version', (int)$record['version'])
            .PremisesActsCard::hidden('command_key', bin2hex(random_bytes(16)))
            .PremisesActsCard::hidden('send_packet_sha', $packet['b_packet']['sha256'])
            .'<div class="registry-ui-form-sections registry-ui-form-sections--compact">'
            .RentalUI::pairs([['Арендатор',$packet['party']['name']],['Канал доставки',PartyDeliveryChannel::OPTIONS[$mode]]])
            .($notice!==''?RentalUI::alert('Диадок',$notice,in_array($edoStatus,['claimed','unknown','failed'],true)?'warning':'info'):'')
            .$main.RentalUI::reviewSection('Счета', $invoices).'</div></form>';
        $emailLabel=$rows?'Отправить пакет':($kind==='document'?'Отправить ДС':'Отправить договор');
        $footer = match($activeContract?'edo':$mode) {
            'email'=>self::action($kind.'.send',$emailLabel),
            'edo'=>$checkReady ? self::action($kind.'.edo-status','Проверить отправку в ЭДО')
                :($frozen?'':self::action($kind.'.edo-draft','Сохранить в черновиках Диадока')),
            'both'=>$draftReady
                ? self::action($kind.'.edo-status','Проверить отправку в ЭДО',false).self::action($kind.'.send','Отправить по почте')
                :($checkReady?self::action($kind.'.edo-status','Проверить отправку в ЭДО')
                    :($frozen?'':self::action($kind.'.edo-draft','Сохранить в черновиках Диадока'))),
        };
        $leading = $kind === 'contract' && !$activeContract ? RentalUI::button('Документы переданы клиенту',
            '/rental/action-form?id='.$id.'&action=contract.handed') : '';
        return RentalUI::reviewModal($title, $body, $footer, 'approvals', closeLabel:'Вернуться', leadingActions:$leading);
    }

    private static function action(string $action,string $label,bool $primary=true): string
    {
        return '<button class="btn '.($primary?'btn-primary':'btn-secondary').'" type="submit" form="packet-send" name="action" value="'
            .View::e($action).'">'.View::e($label).'</button>';
    }
}
