<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth, PagePolicy, View};
use DateTimeImmutable;
use RuntimeException;

final class DocumentSchedulePage
{
    public const MENU_KEY = 'document-schedule';
    public const ROUTE = '/rental/'.self::MENU_KEY;
    private const TITLE = 'График выставления';
    private const ENTRIES = [
        'upd' => ['Выставление УПД за аренду', null, 'Доступна сверка УПД'],
        'variable-1' => ['Переменные расходы · часть 1', 5, 'Данные не настроены'],
        'variable-2' => ['Переменные расходы · часть 2', 15, 'Данные не настроены'],
        'rent' => ['Счета за аренду', 20, 'Доступен расчёт счетов'],
    ];

    public static function page(): string
    {
        RegularInvoice::requireAccess(1);
        $month = UpdRegister::month($_GET['month'] ?? date('Y-m'));
        $type = $_GET['type'] ?? '';
        if ($type === '') return self::listing($month);
        if (!is_string($type) || !isset(self::ENTRIES[$type]) || $type === 'upd') {
            throw new RuntimeException('Выпуск не найден.',404);
        }
        return self::detail($month,$type);
    }

    public static function route(string $month,string $type = ''): string
    {
        return self::ROUTE.'?'.http_build_query(array_filter(['month'=>$month,'type'=>$type]));
    }

    private static function listing(string $month): string
    {
        $rows = [];
        $nextMonth = self::nextMonth($month);
        foreach (self::ENTRIES as $type => [$title,$day,$status]) {
            $period = self::documentPeriod($month,$type);
            [$reviewDate,$issueDate] = self::dates($day === null ? $month : $nextMonth,$day);
            $url = $type === 'upd' ? UpdCard::route($period) : self::route($month,$type);
            if ($type === 'rent' && !self::canOpenInvoiceBatch()) $status = 'Доступна сверка счетов';
            $action = $type === 'upd' ? 'Сверить УПД' : 'Подробности';
            $button = $type === 'upd' ? 'btn-primary' : 'btn-secondary';
            $document = '<strong class="registry-ui-primary">'.View::e($title).'</strong>'
                .'<div class="registry-ui-reason">За '.View::e(mb_strtolower(MonthlyRentReconciliationPage::monthLabel($period))).'</div>';
            $link = '<a class="btn '.$button.'" href="'.View::e($url).'" aria-label="'.View::e($action.': '.$title).'">'
                .View::e($action).'</a>';
            if ($issueDate === '—') $status = 'Уточнить рабочий календарь';
            $rows[] = [$document, View::e($reviewDate), View::e($issueDate), View::e($status), $link];
        }

        $toolbar = '<form method="get" action="'.self::ROUTE.'" class="table-toolbar registry-ui-toolbar">'
            .'<div class="inline-actions"><label for="schedule-month">Месяц УПД</label>'
            .'<input class="toolbar-select" type="month" name="month" id="schedule-month" value="'.View::e($month).'" required>'
            .'<button class="btn btn-secondary" type="submit">Показать график</button></div></form>';
        $table = Controller::table(['Документы','Проверка','Плановый выпуск','Состояние','Действия'],$rows,
            ['text','text','text','text','text'],inferRowLinks:false,profile:'rental-issue-schedule');
        $cycle = MonthlyRentReconciliationPage::monthLabel($month).' — '
            .MonthlyRentReconciliationPage::monthLabel($nextMonth);
        $body = View::heading(self::TITLE,$cycle)
            .'<section class="table-card registry-ui-card registry-ui-card--full-width">'.$toolbar.$table.'</section>';
        return View::page(self::TITLE,$body,self::MENU_KEY);
    }

    private static function detail(string $month,string $type): string
    {
        [$title,$day] = self::ENTRIES[$type];
        $period = self::documentPeriod($month,$type);
        [$reviewDate,$issueDate] = self::dates(self::nextMonth($month),$day);
        $body = View::heading($title,'За '.mb_strtolower(MonthlyRentReconciliationPage::monthLabel($period)))
            .'<section class="table-card registry-ui-card"><div class="table-toolbar registry-ui-toolbar">'
            .'<div class="inline-actions"><a class="btn btn-secondary" href="'.View::e(self::route($month)).'">К графику</a>';
        if ($type === 'rent') {
            $reconciliation = MonthlyRentReconciliationPage::ROUTE.'?'.http_build_query(['first'=>$period,'last'=>$period]);
            if (self::canOpenInvoiceBatch()) {
                $body .= RentalUI::button('Открыть расчёт счетов',InvoiceBatchCard::ROUTE.'?'.http_build_query(['period'=>$period]));
            }
            $body .= '<a class="btn btn-secondary" href="'.View::e($reconciliation).'">Помесячная сверка</a>';
        }
        $body .= '</div></div><section class="panel-section">'
            .RentalUI::pairs([['Дата проверки',$reviewDate],['Плановая дата выставления',$issueDate]]);
        if ($type !== 'rent') {
            $body .= RentalUI::alert('Данные не настроены','Для этой части пока не задан источник начислений.','warning');
        }
        return View::page($title,$body.'</section></section>',self::MENU_KEY);
    }

    private static function nextMonth(string $month): string
    {
        return (new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m');
    }

    private static function documentPeriod(string $month,string $type): string
    {
        return $type === 'rent' ? self::nextMonth(self::nextMonth($month)) : $month;
    }

    private static function dates(string $month,?int $day): array
    {
        $issueDate = $day === null ? PaymentDayCalendar::lastWorkdayOfMonth($month,forSchedule:true)['date'] ?? null
            : sprintf('%s-%02d',$month,$day);
        if ($issueDate === null) return ['—','—'];
        $date = new DateTimeImmutable($issueDate);
        return [$date->modify('-1 day')->format('d.m.Y'),$date->format('d.m.Y')];
    }

    private static function canOpenInvoiceBatch(): bool
    {
        $user = Auth::user();
        return PagePolicy::level('rental.invoice-list',$user)>=2 || PagePolicy::level('rental.invoices',$user)>=2;
    }
}
