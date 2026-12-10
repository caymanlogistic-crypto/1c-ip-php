<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{DB, View};
use DateTimeImmutable;
use DateTimeZone;

final class VariableExpenseReportPage
{
    private const TITLE='Переменные расходы · часть 1';
    private const PROVIDERS=['pik'=>'ПИК Комфорт','mosvodokanal'=>'Мосводоканал'];

    public static function route(string $month): string
    {
        return VariableExpensesPage::route($month).'&report=1';
    }

    public static function page(string $month,array $registry): string
    {
        $period=new DateTimeImmutable($month.'-01');
        $links='';
        foreach ([-1,1] as $shift) {
            $neighbor=$period->modify(sprintf('%+d month',$shift))->format('Y-m');
            $links.=self::link(MonthlyRentReconciliationPage::monthLabel($neighbor),self::route($neighbor));
        }
        $links.=self::link('К расчёту',VariableExpensesPage::route($month));
        $body=View::heading(self::TITLE,'Отчёт за '.mb_strtolower(MonthlyRentReconciliationPage::monthLabel($month)),actions:$links);
        if (!$registry['summary']['expected']) {
            return View::page(self::TITLE,$body.RentalUI::alert('Источник за этот месяц пока не подключён',
                'Сейчас отчёт доступен за ноябрь 2026 года.'),DocumentSchedulePage::MENU_KEY);
        }
        $today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
        $db=DB::pdo();
        $report=VariableExpenseReport::read($db,$registry,VariableExpenseIssue::current($db),$today);
        $body.=self::suppliers($report['providers']).self::totals($report).self::tenants($report['rows']);
        return View::page(self::TITLE,$body,DocumentSchedulePage::MENU_KEY);
    }

    private static function suppliers(array $providers): string
    {
        $rows=[];
        $sum=array_fill_keys(['received','expected','missing','payable_missing'],0)
            +array_fill_keys(['charged','adjustment','net','payable'],'0.00');
        foreach ($providers as $provider=>$value) {
            $rows[]=self::supplierRow(self::PROVIDERS[$provider],$value);
            foreach ($sum as $key=>$total) {
                $sum[$key]=is_int($total)?$total+$value[$key]:bcadd($total,$value[$key],2);
            }
        }
        $rows[]=self::supplierRow('Всего',$sum);
        $rows[count($rows)-1][0]='<strong>Всего</strong>';
        return self::section('Поставщики',Controller::table(['Поставщик','Квитанции','Начислено','Корректировки',
            'С учётом корректировок','К оплате по квитанциям'],$rows,
            ['text','text','money','money','money','money'],columnWidths:['text','short','money','code','account','account'],
            inferRowLinks:false,horizontalScroll:true));
    }

    private static function supplierRow(string $name,array $value): array
    {
        return [View::e($name),$value['received'].' из '.$value['expected'],
            self::money($value['charged'],$value['missing'],$value['expected']),
            self::money($value['adjustment'],$value['missing'],$value['expected']),
            self::money($value['net'],$value['missing'],$value['expected']),
            self::money($value['payable'],$value['payable_missing'],$value['expected'])];
    }

    private static function totals(array $report): string
    {
        $labels=['reimbursable'=>'По квитанциям к возмещению','posted'=>'Сумма проведённых счетов 1С',
            'to_bill'=>'Ещё выставить по готовому расчёту','paid'=>'Подтверждённые оплаты','balance'=>'Остаток к оплате по счетам'];
        $rows=[];
        foreach ($labels as $key=>$label) {
            $unknown=$report['incomplete'][$key];
            $rows[]=[$label,self::money($report['totals'][$key],$unknown,$report['known'][$key]+$unknown,markup:false)
                .($unknown?' · требуется сверка':'')];
        }
        array_splice($rows,1,0,[['За наш счёт по расчёту',self::money($report['noncompensated'],markup:false)
            .($report['noncompensated']===null?' · неполные квитанции или расчёт по аренде':'')]]);
        $bank=$report['coverage'][0] ?? null;
        $details=$bank?'Выписка 1С по '.Documents::dateText($bank['last_date']).' · загружена '
            .date('d.m.Y H:i',strtotime($bank['finished_at'])):'Выписка 1С ещё не загружена';
        return self::section('Итоги по арендаторам','<div class="panel-section">'.RentalUI::pairs($rows).'</div>',
            '<div class="table-toolbar registry-ui-toolbar"><div class="registry-ui-reason">'.View::e($details).'</div></div>');
    }

    private static function tenants(array $entries): string
    {
        $rows=[];
        foreach ($entries as $entry) {
            $contract=$entry['contract'];
            $invoice=$entry['invoice'];
            $invoiceText=$invoice['number']===null?'':View::e($invoice['number']).' · '.Documents::dateText($invoice['date']);
            $status=match($invoice['state']) {
                'posted'=>'Проведён в 1С',
                'review'=>'Счёт требует сверки',
                'cancelled'=>'Выпуск отменён',
                default=>$entry['to_bill']==='0.00'?'Счёт не требуется':'Счёт не выставлен',
            };
            $roomLines=[];
            foreach ($entry['rooms'] as $name=>$room) {
                $dates=empty($room['days'])?'':VariableExpensesPage::rentedDays($room['days']);
                $roomLines[]=View::e((string)$name.($dates?' · '.$dates:''));
            }
            $difference=$entry['difference']!==null
                ? '<div class="registry-ui-reason">Разница с расчётом '.self::money($entry['difference']).'</div>':'';
            $rows[]=[
                '<strong>'.View::e($contract['tenant']).'</strong><div class="registry-ui-reason">Договор № '
                    .View::e($contract['number']).'</div>',
                implode('<br>',$roomLines),
                self::money($entry['reimbursable']),
                ($invoiceText!==''?'<strong>'.$invoiceText.'</strong><br>':'')
                    .($invoice['amount']!==null?self::money($invoice['amount']).'<br>':'')
                    .'<div class="registry-ui-reason">'.$status
                    .($invoice['delivery']!==null?' · '.View::e($invoice['delivery']):'').'</div>'.$difference,
                self::money($entry['to_bill']),
                self::money($entry['paid']),
                self::money($entry['balance']).($entry['payment_state']!==null
                    ? '<div class="registry-ui-reason">'.View::e($entry['payment_state']).'</div>':''),
            ];
        }
        return self::section('Договоры и оплаты',Controller::table(
            ['Арендатор','Помещения и дни','К возмещению','Счёт и передача','Ещё выставить','Оплачено','Осталось оплатить'],$rows,
            ['text','text','money','text','money','money','money'],
            columnWidths:['text','text','money','long','money','money','long'],
            inferRowLinks:false,horizontalScroll:true));
    }

    private static function section(string $title,string $table,string $details=''): string
    {
        return '<section class="table-card registry-ui-card registry-ui-card--full-width">'
            .'<div class="table-toolbar registry-ui-toolbar"><h2 class="section-title">'.View::e($title).'</h2></div>'
            .$details.$table.'</section>';
    }

    private static function money(?string $amount,int $missing=0,int $count=0,bool $markup=true): string
    {
        if ($amount===null || ($missing && $missing>=$count && $amount==='0.00')) return '—';
        return Controller::money($amount).($missing?($markup?'<div class="registry-ui-reason">частично</div>':' (частично)'):'');
    }

    private static function link(string $label,string $url): string
    {
        return '<a class="btn btn-secondary" href="'.View::e($url).'">'.View::e($label).'</a>';
    }
}
