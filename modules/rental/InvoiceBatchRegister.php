<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{DB,View};
use Modules\Integrations\Config;
use RuntimeException;

final class InvoiceBatchRegister
{
    public const PERIOD = JanuaryRentBilling::PERIOD;
    private const TABS = [
        'all'=>'Все', 'issued'=>'Уже выставлены', 'review'=>'Требуют сверки', 'ready'=>'Расчёт готов',
    ];

    public static function route(string $schedule = '', string $tab = 'all'): string
    {
        return InvoiceBatchCard::ROUTE.'?'.http_build_query(array_filter([
            'period'=>self::PERIOD, 'schedule'=>$schedule, 'tab'=>$tab==='all'?'':$tab,
        ]));
    }

    public static function page(): string
    {
        RegularInvoice::requireAccess(2);
        $db=DB::pdo();
        $period=self::PERIOD;
        $schedule=InvoicePeriods::month($_GET['schedule']??null);
        $tab=$_GET['tab']??'all';
        if (!is_string($tab) || !isset(self::TABS[$tab])) $tab='all';
        $return=self::route($schedule,$tab);
        $menu=$schedule?DocumentSchedulePage::MENU_KEY:'invoice-list';
        $report=MonthlyRentReconciliationPage::ROUTE.'?'.http_build_query(['first'=>$period,'last'=>$period]);
        $contracts=InvoiceBatch::contracts($db);
        $history=InvoiceBatch::archiveHistory($db,$contracts);
        $archive=InvoiceBatch::archivedInvoices($db,$contracts,$period,$history);
        $plans=[];
        foreach ((new MonthlyRentReconciliation($db,Config::store()))->capture([$period],reviewOnly:true)['months'][$period] as $entry) {
            $plans+=$entry['planned'];
        }
        $partyNames=$db->query('SELECT id,name FROM parties')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $counts=array_fill_keys(array_keys(self::TABS),0);
        $planned=0; $plannedTotal='0.00'; $issued=0; $issuedTotal='0.00'; $releaseCount=0; $rows=[];
        $release=new RentInvoiceRelease($db);
        $jobs=RentInvoiceRelease::jobs($db);
        $detail=(int)($_GET['contract']??0);
        foreach ($contracts as $contract) {
            $id=(int)$contract['id'];
            $number=(string)$contract['number'];
            $contractHistory=$history[$id]??[];
            $imports=$archive[$id]??[];
            $posted=array_filter($imports,static fn(array $invoice):bool=>isset($invoice['periods'][self::PERIOD]));
            $job=$jobs[$id]??null;
            $inReport=array_key_exists($number,$plans) || $posted || $job;
            if (!$inReport && $contract['status']!=='reconciling') continue;
            $row=InvoiceBatch::row($db,$contract,$period,$imports,$contractHistory);
            $quoteAmount=InvoiceBatch::januaryRelease($row) ? $row['documents'][0]['quote']['amount'] : null;
            if (!$inReport && $quoteAmount===null) continue;
            if ($job && !empty($job['invoice_id']) && !$posted) {
                $posted=[$job['key']=>['id'=>$job['invoice_id'],'number'=>$job['onec']['number'],
                    'issued'=>$job['quote']['issued'],'periods'=>[self::PERIOD=>$job['quote']['amount']]]];
            }
            $plan=$plans[$number]??$quoteAmount??($job['quote']['amount']??null);
            $status=$posted?'issued':(isset($row['token'])?'ready':'review');
            $releaseQuestion=$status==='ready' && !$job ? $release->question($row) : null;
            $canRelease=$status==='ready' && !$job && $releaseQuestion===null;
            if ($canRelease) $releaseCount++;
            $counts['all']++;
            $counts[$status]++;
            if ($plan!==null) {
                $planned++;
                $plannedTotal=bcadd($plannedTotal,$plan,2);
            }
            $documents=[]; $contractTotal='0.00'; $unlinked=false;
            foreach ($posted as $invoice) {
                $issued++;
                $amount=$invoice['periods'][$period];
                $issuedTotal=bcadd($issuedTotal,$amount,2);
                $contractTotal=bcadd($contractTotal,$amount,2);
                if (!$invoice['id']) $unlinked=true;
                $documents[]=View::e('Выставлен счёт '.$invoice['number'].' от '.Documents::dateText($invoice['issued']));
            }
            $unconfirmed=$row['unconfirmed_history']??null;
            $question=match (true) {
                $job!==null=>trim(RentInvoiceRelease::status($job).' '.($job['question'] ?? '')),
                $status==='issued'=>$plan!==null && bccomp($contractTotal,$plan,2)!==0?'Сверьте сумму и покрытие счёта.'
                    :($unlinked?'Свяжите счёт 1С с карточкой ERP и проверьте срок оплаты.':''),
                $status==='ready'=>$releaseQuestion ?? '',
                $plan===null=>'Нужны подтверждённые сроки и цены аренды.',
                $unconfirmed!==null=>'ERP не подтвердила, за какие месяцы выставлены прежние счета.',
                default=>$row['question']??'Сверьте покрытие аренды за январь.',
            };
            if ($detail!==$id && ($detail || !in_array($tab,['all',$status],true))) continue;
            $rooms=array_column(Occupancy::objects($db,$id,true),'name');
            $roomsText=implode(', ',$rooms)?:'—';
            $name=$partyNames[$contract['party_id']]??'—';
            $days=self::rentalDays($contract);
            $statusText=match(true) {
                $status==='issued'=>'Проведён в 1С',
                $job!==null=>'Выпуск счёта',
                $status==='ready'=>'Расчёт готов',
                $plan!==null && $unconfirmed!==null=>'Создание счёта остановлено',
                default=>'Нужна сверка',
            };
            $state='<strong>'.View::e($statusText).'</strong>'.($question!==''?'<div class="registry-ui-reason">'.View::e($question).'</div>':'');
            $invoices=implode('<br>',$documents);
            if ($invoices==='') {
                $unknownMonth=array_filter($contractHistory,static fn(array $invoice): bool=>$invoice['periods']===null);
                $invoices=$unknownMonth?'В архиве 1С есть счета с неизвестным месяцем аренды':'В архиве 1С счёт за январь не найден';
            }
            if ($detail) {
                $facts=[['Арендатор',$name],['Помещения',$roomsText],['Дни аренды',$days],['Расчёт за январь',Controller::money($plan)]];
                $quote=$row['documents'][0]['quote']??[];
                if ($status==='ready' && isset($quote['due'])) {
                    $facts[]=['Если выставить '.Documents::dateText($quote['issued']),
                        'Оплатить до '.Documents::dateText($quote['due'])];
                }
                array_push($facts,...self::previousInvoiceFacts($contractHistory));
                if ($unconfirmed) $facts[]=['Счета с неизвестными интервалами в ERP',implode(', ',$unconfirmed)];
                $body=RentalUI::pairs($facts)
                    .'<div class="panel-section">'.$state.'<div>'.$invoices.'</div></div>';
                $continue=$job && !in_array($job['state'],['draft','sent'],true) ? InvoiceBatchCard::resumeRelease($id) : '';
                return RentalUI::reviewModal('Договор № '.$number,$body,
                    self::link('/rental/contract?id='.$id,'Договор').self::link($report,'Помесячная сверка').$continue,
                    $menu,returnUrl:$return,fullWidth:true);
            }
            $action=$canRelease ? self::link($return.'&issue=1&target='.$id,'Выпуск счёта',modal:true,green:true)
                : self::link($return.'&contract='.$id,'Подробнее',modal:true);
            $rows[]=['<strong>'.View::e($roomsText).'</strong>',View::e($name)
                .'<div class="registry-ui-reason">Договор № '.View::e($number).'</div>',View::e($days),
                '<strong>'.Controller::money($plan).'</strong>',$invoices,$state,
                $action,'_attrs'=>'data-contract-id="'.$id.'"'];
        }
        if ($detail) throw new RuntimeException('Расчёт по договору не найден.',404);

        $heading='Счета за аренду';
        $back=$schedule?DocumentSchedulePage::route($schedule):'/rental/invoice-list';
        $tabs=[];
        foreach (self::TABS as $key=>$label) $tabs[$key]=[$label,$counts[$key]];
        $context=array_filter(compact('period','schedule'));
        $toolbar=self::link($report,'Помесячная сверка');
        if ($counts['ready']) {
            $toolbar=self::link($return.'&issue=1',$releaseCount ? 'Выпуск счетов' : 'Проверить расчёт',modal:true,green:$releaseCount>0).$toolbar;
        }
        $summary='<span>Рассчитано <strong>'.$planned.'</strong> на <strong>'.Controller::money($plannedTotal).'</strong></span>'
            .'<span>Проведено в 1С <strong>'.$issued.'</strong> на <strong>'.Controller::money($issuedTotal).'</strong></span>'
            .'<span>Расчёт готов <strong>'.$counts['ready'].'</strong></span>';
        $table=Controller::table(['Помещение','Арендатор','Дни аренды','Расчёт за январь','Выставлено в 1С','Состояние','Действия'],
            $rows,array_fill(0,7,'text'),columnWidths:['code','text','code','text','text','long','account'],
            inferRowLinks:false,horizontalScroll:true);
        $body=View::heading($heading,'За январь 2027',actions:self::link($back,$schedule?'Вернуться к графику':'К счетам и оплатам'))
            .RentalUI::notice().Controller::tabs($tabs,$tab,context:$context,parameter:'tab')
            .'<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'.$toolbar.'</div></div>'
            .'<section class="table-card registry-ui-card registry-ui-card--full-width">'
            .'<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'.$summary.'</div></div>'
            .$table.'</section>';
        return View::page($heading,$body,$menu);
    }

    private static function previousInvoiceFacts(array $history): array
    {
        $facts=[];
        $previous=null;
        $unknown=[];
        foreach ($history as $invoice) {
            if ($invoice['periods']===null) {
                $unknown[]=$invoice['number'];
                continue;
            }
            foreach ($invoice['periods'] as $month=>$amount) {
                if ($month>=self::PERIOD || ($previous!==null && $month<$previous['month'])) continue;
                $previous=['month'=>$month,'number'=>$invoice['number'],'amount'=>$amount];
            }
        }
        if ($previous!==null) $facts[]=['Последнее начисление в 1С',
            $previous['number'].' · '.MonthlyRentReconciliationPage::monthLabel($previous['month']).' · '.Controller::money($previous['amount'])];
        if ($unknown) $facts[]=['Счета 1С с неизвестным месяцем аренды',implode(', ',$unknown)];
        return $facts;
    }

    private static function rentalDays(array $contract): string
    {
        [$first,$last]=InvoicePeriods::bounds(self::PERIOD);
        if (!$contract['start_date']) return '—';
        $start=max($first,$contract['start_date'],$contract['servicing_effective_date']??$first);
        $end=min($last,$contract['end_date']?:$last);
        if ($start>$end) return '—';
        if ($start===$first && $end===$last) return 'Весь месяц';
        if ($start===$end) return Documents::dateText($start);
        return Documents::dateText($start).' – '.Documents::dateText($end);
    }

    private static function link(string $url,string $label,bool $modal=false,bool $green=false): string
    {
        $url=View::e($url);
        return '<a class="btn '.($green?'btn-success-solid':'btn-secondary').'" href="'.$url.'"'
            .($modal?' data-rental-open="'.$url.'"':'').'>'.View::e($label).'</a>';
    }
}
