<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth, DB, Http, View};
use RuntimeException;

final class AddendumCorrectionCard
{
    public static function banner(array $document, array $case): string
    {
        $explanation = !empty($document['applied'])
            ? 'Действующие условия сохраняются до нового подписанного соглашения.'
            : 'По этой редакции новые условия не применяются.';
        if (isset($case['approved_date'])) {
            return RentalUI::alert('Исправленная дата подтверждена',
                'Для нового проекта ДС юрист согласовал дату '.Documents::dateText($case['approved_date']).'. '.$explanation)
                .RentalUI::pairs([['Причина исправления', $case['reason']]]);
        }
        return RentalUI::alert('Юрист проверяет дату допсоглашения', $explanation, 'warning')
            .RentalUI::pairs([['Причина исправления', $case['reason']]]);
    }

    public static function action(array $document, string $action): string
    {
        $case = AddendumCorrection::read(DB::pdo(), (int)$document['id']);
        if (!AddendumCorrection::can($action, Auth::user())) throw new RuntimeException('Действие недоступно для этой роли.',403);
        if (!AddendumCorrection::available($action, $document, $case)) throw new RuntimeException('Обновите карточку допсоглашения.',409);
        $form = 'addendum-correction';
        $body = '<form class="registry-ui-form-section" id="'.$form.'" method="post" action="/rental/action">'
            .PremisesActsCard::hidden('_csrf', Http::csrf())
            .PremisesActsCard::hidden('id', (int)$document['id'])
            .PremisesActsCard::hidden('version', (int)$document['version'])
            .PremisesActsCard::hidden('command_key', bin2hex(random_bytes(16)))
            .PremisesActsCard::hidden('action', $action);
        if ($action === AddendumCorrection::REQUEST) {
            $title = 'Передать юристу на исправление';
            $button = 'Передать юристу';
            $body .= '<p class="registry-ui-modal-text">Юрист получит задачу проверить дату. Файлы и история в программе сохранятся. Подписанный документ останется в Диадоке. Аннулирование оформляется там отдельно.</p>'
                .'<label class="field"><span class="field-label">Что нужно исправить</span>'
                .'<textarea class="field-input" name="reason" rows="3" maxlength="1000" required></textarea></label>'
                .'<label class="registry-ui-checkbox"><input type="checkbox" name="already_in_edo" value="1" required>'
                .'<span>Эта редакция уже передана через Диадок</span></label>';
        } else {
            $title = 'Подтвердить исправленную дату';
            $button = 'Подтвердить дату';
            $body .= '<p class="registry-ui-modal-text">'.View::e($case['reason']).'</p>'
                .RentalUI::pairs([['Дата ДС в карточке', Documents::dateText($case['date_in_erp'])]])
                .PremisesActsCard::hidden('correction_key', $case['key'])
                .Controller::input('corrected_document_date', 'Дата для исправленной редакции', '', 'date', true)
                .'<p class="registry-ui-modal-text">Программа сохранит дату для исправленной редакции в карточке. Отправка и аннулирование в Диадоке оформляются отдельно.</p>';
        }
        return RentalUI::modal($title, $body.'</form>',
            '<button type="submit" form="'.$form.'" class="btn btn-primary">'.View::e($button).'</button>',
            'approvals', closeLabel:'Вернуться', confirmation:true);
    }
}
