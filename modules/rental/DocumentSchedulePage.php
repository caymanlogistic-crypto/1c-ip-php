<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth, DB, Http, PagePolicy, View};
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class DocumentSchedulePage
{
    public const MENU_KEY = 'document-schedule';
    public const ROUTE = '/rental/'.self::MENU_KEY;
    private const TITLE = 'График выставления';
    private const ENTRIES = [
        'upd' => ['Выставление УПД за аренду', null],
        'variable-1' => ['Переменные расходы · часть 1', 5],
        'variable-2' => ['Переменные расходы · часть 2', 15],
        'rent' => ['Счета за аренду', 20],
    ];

    public static function page(?DateTimeImmutable $today=null): string
    {
        RegularInvoice::requireAccess(1);
        $today ??= new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
        $month = UpdRegister::month($_GET['month'] ?? self::defaultMonth($today));
        $type = $_GET['type'] ?? '';
        if ($type === '' && ($_GET['upd_status'] ?? null)==='1') {
            header('Cache-Control: no-store');
            Http::json(self::updStatus($month));
        }
        if ($type === '') return self::listing($month,$today);
        if (!is_string($type) || !isset(self::ENTRIES[$type]) || $type === 'upd') {
            throw new RuntimeException('Выпуск не найден.',404);
        }
        $scope=VariableExpenseScope::tryFrom($type);
        if ($scope) return VariableExpensesPage::page($month,$scope);
        return self::detail($month,$type);
    }

    public static function route(string $month,string $type = ''): string
    {
        return self::ROUTE.'?'.http_build_query(array_filter(['month'=>$month,'type'=>$type]));
    }

    private static function listing(string $month,DateTimeImmutable $today): string
    {
        $rows = [];
        $nextMonth = self::nextMonth($month);
        $entries = self::ENTRIES;
        $reviewFrom = new DateTimeImmutable($nextMonth.'-25', $today->getTimezone());
        if ($today >= $reviewFrom) {
            $entries['rent-upd'] = self::ENTRIES['upd'];
        }
        foreach ($entries as $type => [$title,$day]) {
            $period = self::documentPeriod($month,$type);
            [$reviewDate,$issueDate] = self::dates($day === null ? $period : $nextMonth,$day);
            if ($type === 'rent-upd') $reviewDate = $reviewFrom->format('d.m.Y');
            $document = '<strong class="registry-ui-primary">'.View::e($title).'</strong>'
                .'<div class="registry-ui-reason">За '.View::e(mb_strtolower(MonthlyRentReconciliationPage::monthLabel($period))).'</div>';
            if ($day === null) {
                $summary = self::updStatus($period);
                $status = '<div role="status" data-upd-schedule-status="'.View::e(self::route($period).'&upd_status=1').'"'
                    .' data-upd-schedule-watch="'.($summary['watch'] ? '1' : '0').'">'.$summary['html'].'</div>';
                $url = UpdCard::route($period,schedule:$type==='rent-upd' ? $month : '');
                $action = '<a class="btn btn-primary" href="'.View::e($url).'">Сверить УПД</a>';
            } elseif (($scope=VariableExpenseScope::tryFrom($type)) && $period === VariableExpenses::MONTH) {
                $status = VariableExpensesPage::scheduleStatus(VariableExpenses::registry(DB::pdo(),$period,$scope)['summary']);
                $action = '<a class="btn btn-primary" href="'.View::e(VariableExpensesPage::route($period,scope:$scope)).'"'
                    .' aria-label="Сверить расходы">Сверить расх.</a>';
            } elseif ($type==='rent' && $period===InvoiceBatchRegister::PERIOD && self::canOpenInvoiceBatch()) {
                $status='Расчёт доступен';
                $action='<a class="btn btn-primary" href="'.View::e(InvoiceBatchRegister::route($month)).'">Сверить счета</a>';
            } else {
                $status = $reviewDate === '—' || $issueDate === '—' ? 'Уточнить рабочий календарь' : 'Расчёт не выполнен';
                $action = '<button class="btn btn-secondary" type="button" disabled aria-label="'
                    .View::e('Подробности: '.$title).'" aria-description="'.View::e($status).'">Подробности</button>';
                $status = View::e($status);
            }
            $rows[] = [$document, View::e($reviewDate), View::e($issueDate), $status, $action];
        }

        $table = Controller::table(['Документы','Проверка','Плановый выпуск','Состояние','Действия'],$rows,
            ['text','text','text','text','text'],inferRowLinks:false,profile:'rental-issue-schedule');
        $cycle = MonthlyRentReconciliationPage::monthLabel($month).' — '
            .MonthlyRentReconciliationPage::monthLabel($nextMonth);
        $previousMonth = (new DateTimeImmutable($month.'-01'))->modify('-1 month')->format('Y-m');
        $months = '';
        foreach ([$previousMonth,$nextMonth] as $neighbor) {
            $months .= '<a class="btn btn-secondary" href="'.View::e(self::route($neighbor)).'">'
                .View::e(MonthlyRentReconciliationPage::monthLabel($neighbor)).'</a>';
        }
        $body = View::heading(self::TITLE,$cycle,actions:$months)
            .'<section class="table-card registry-ui-card registry-ui-card--full-width">'.$table.'</section>';
        return View::page(self::TITLE,$body,self::MENU_KEY,['upd-schedule-status.js?v=2']);
    }

    private static function defaultMonth(DateTimeImmutable $today): string
    {
        $month = $today->format('Y-m');
        $issue = PaymentDayCalendar::lastWorkdayOfMonth($month,forSchedule:true)['date'] ?? null;
        return $issue!==null && $today->format('Y-m-d') >= $issue
            ? $month : $today->modify('first day of previous month')->format('Y-m');
    }

    private static function updStatus(string $month): array
    {
        $counts = UpdClosing::scheduleCounts(DB::pdo(),$month);
        $watch = $counts['pending']>0 || ($counts['ready']>0 && UpdClosing::date($month)!==null);
        $finished = $counts['remaining']===0;
        if ($finished && !$counts['issued']) {
            return ['watch'=>$watch,'html'=>'За этот месяц нет счетов, по которым нужно оформить УПД.'];
        }
        $html = $finished
            ? '<strong class="registry-ui-success registry-ui-schedule-complete">Выпуск УПД за месяц завершён</strong>' : '';
        $html .= '<div>УПД оформлено <strong>'.$counts['issued'].'</strong></div>';
        if ($counts['issued']) {
            $html .= '<div>Сохранено в черновиках Диадока <strong>'.$counts['drafts'].'</strong></div>'
                .'<div>Оформлено только в 1С <strong>'.$counts['onec_only'].'</strong></div>';
            if ($counts['sent']) $html .= '<div>Отправлено через Диадок <strong>'.$counts['sent'].'</strong></div>';
            if ($counts['signed']) $html .= '<div>Подписано контрагентами <strong>'.$counts['signed'].'</strong></div>';
            if ($counts['no_exchange']) {
                $html .= '<div class="registry-ui-error">В ЭДО не отправлено. Нет активного обмена с '
                    .View::e(implode(', ',$counts['no_exchange'])).'.</div>';
            }
            if ($counts['edo_unknown']) $html .= '<div>Нет данных об ЭДО по УПД из 1С <strong>'.$counts['edo_unknown'].'</strong></div>';
        }
        if ($finished) {
            $html .= '<div>Больше выпускать УПД за этот месяц не нужно.</div>';
            if ($counts['drafts']) $html .= '<div>Черновики можно подписать и отправить в Диадоке.</div>';
            return compact('html','watch');
        }
        $html .= '<div>Готово к выпуску ещё <strong>'.$counts['ready'].'</strong></div>'
            .'<div>Счетов с расхождениями <strong>'.$counts['discrepancies'].'</strong></div>';
        foreach (['pending'=>'В очереди или в работе','failed'=>'Выпуск нужно проверить','samples'=>'Оформлено в пробе на пять компаний'] as $key=>$label) {
            if ($counts[$key]) $html .= '<div>'.View::e($label).' <strong>'.$counts[$key].'</strong></div>';
        }
        if ($counts['discrepancies']) {
            $html .= '<div class="registry-ui-reason">Примите решение по расхождениям и запустите массовый выпуск'
                .($counts['issued'] ? ' ещё раз' : '').'.</div>';
        }
        return compact('html','watch');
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
                $body .= $period===InvoiceBatchRegister::PERIOD
                    ? '<a class="btn btn-secondary" href="'.View::e(InvoiceBatchRegister::route($month)).'">Открыть расчёт счетов</a>'
                    : RentalUI::button('Открыть расчёт счетов',InvoiceBatchCard::ROUTE.'?'.http_build_query(['period'=>$period]));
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
        return match ($type) {
            'rent' => self::nextMonth(self::nextMonth($month)),
            'rent-upd' => self::nextMonth($month),
            default => $month,
        };
    }

    private static function dates(string $month,?int $day): array
    {
        $dates = PaymentDayCalendar::scheduleDates($month,$day);
        $format = static fn(?string $date): string => $date === null ? '—'
            : (new DateTimeImmutable($date))->format('d.m.Y');
        return [$format($dates['review']),$format($dates['issue'])];
    }

    private static function canOpenInvoiceBatch(): bool
    {
        $user = Auth::user();
        return PagePolicy::level('rental.invoice-list',$user)>=2 || PagePolicy::level('rental.invoices',$user)>=2;
    }
}
