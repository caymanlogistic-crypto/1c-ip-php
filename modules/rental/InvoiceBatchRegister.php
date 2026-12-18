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
        'all'=>'Все', 'issued'=>'Уже выставлены', 'review'=>'Требуют сверки', 'ready'=>'К выпуску',
    ];

    public static function route(string $schedule = '', string $tab = 'all'): string
    {
        return InvoiceBatchCard::ROUTE.'?'.http_build_query(array_filter([
            'period'=>self::PERIOD, 'schedule'=>$schedule, 'tab'=>$tab==='all'?'':$tab,
        ]));
    }

    public static function issueButton(string $return=''): string
    {
        return self::link(($return?:self::route()).'&issue=1','Выставить счета',modal:true,green:true);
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
        $contracts=InvoiceBatch::contracts($db,true);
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
        $batch=RentInvoiceRelease::batch($db);
        $busy=RentInvoiceRelease::busy($db);
        $detail=(int)($_GET['contract']??0);
        foreach ($contracts as $contract) {
            $id=(int)$contract['id'];
            $number=(string)$contract['number'];
            $contractHistory=$history[$id]??[];
            $imports=$archive[$id]??[];
            $posted=array_filter($imports,static fn(array $invoice):bool=>isset($invoice['periods'][self::PERIOD]));
            $job=$jobs[$id]??null;
            if (($job['state'] ?? '')==='rolled_back') $job=null;
            if (!$posted && !$job && JanuaryRentBilling::endedBeforeJanuary($contract)) continue;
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
            if ($status==='ready' && !$canRelease) $status='review';
            if ($canRelease) $releaseCount++;
            $counts['all']++;
            $counts[$status]++;
            if ($plan!==null) {
                $planned++;
                $plannedTotal=bcadd($plannedTotal,$plan,2);
            }
            $documents=[]; $contractTotal='0.00'; $unlinked=false; $external=false; $erp=false;
            foreach ($posted as $invoice) {
                $issued++;
                $amount=$invoice['periods'][$period];
                $issuedTotal=bcadd($issuedTotal,$amount,2);
                $contractTotal=bcadd($contractTotal,$amount,2);
                if (!$invoice['id']) $unlinked=true;
                $outside=InvoiceBatch::externalInvoice($invoice);
                $external=$external || $outside;
                $erp=$erp || !$outside;
                $documents[]=InvoiceBatch::issuedLabel($invoice);
            }
            $unconfirmed=$row['unconfirmed_history']??null;
            $operation=$job ? InvoiceBatchCard::januaryReleasePresentation($job,
                $busy && ($batch['targets'][$id]??null)===$job['key'],(string)($batch['key']??'')) : null;
            $question=match (true) {
                $job!==null=>$operation['text'],
                $status==='issued'=>$plan!==null && bccomp($contractTotal,$plan,2)!==0?'Сверьте сумму и покрытие счёта.'
                    :($unlinked?'Свяжите счёт 1С с карточкой ERP и проверьте срок оплаты.':''),
                $releaseQuestion!==null=>$releaseQuestion,
                $status==='ready'=>$releaseQuestion ?? '',
                $plan===null=>$row['question']??'В ERP отсутствуют сроки или ставки аренды.',
                $unconfirmed!==null=>$row['question'],
                default=>$row['question']??'Сверьте покрытие аренды за январь.',
            };
            if ($detail!==$id && ($detail || !in_array($tab,['all',$status],true))) continue;
            $coverage=$job['quote']['billing']['coverage']??$row['documents'][0]['quote']['billing']['coverage']??[];
            $rooms=JanuaryRentBilling::invoiceRooms($db,$id,$coverage);
            $roomsText=implode(', ',$rooms)?:'—';
            $name=$partyNames[$contract['party_id']]??'—';
            $days=self::rentalDays($contract,$coverage);
            $statusText=match(true) {
                $job!==null && !RentInvoiceRelease::complete($job)=>!empty($job['rollback'])?'Откат счёта':'Выпуск счёта',
                $status==='issued'=>'Проведён в 1С',
                $job!==null=>'Выпуск счёта',
                $status==='ready'=>'Готов к выпуску',
                $plan!==null && $unconfirmed!==null=>'Создание счёта остановлено',
                default=>'Нужна сверка',
            };
            $externalState=$status==='issued' && $external && !$erp && $job===null;
            if ($externalState) $statusText='Выставлен напрямую в 1С';
            $stateClass=$externalState?'registry-ui-system':($canRelease || ($job && RentInvoiceRelease::complete($job))
                ?'registry-ui-success':($operation['class']??''));
            $reasonClass=$externalState?'registry-ui-system':($operation['class']??'');
            if ($reasonClass==='registry-ui-reason') $reasonClass='';
            $state='<strong'.($stateClass!==''?' class="'.$stateClass.'"':'').'>'.View::e($statusText).'</strong>'
                .($question!==''?'<div class="registry-ui-reason'.($reasonClass!==''?' '.$reasonClass:'').'">'.View::e($question).'</div>':'');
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
                $continue=$job && !RentInvoiceRelease::complete($job) ? InvoiceBatchCard::resumeRelease($id) : '';
                return RentalUI::reviewModal('Договор № '.$number,$body,
                    self::link('/rental/contract?id='.$id,'Договор').self::link($report,'Помесячная сверка').$continue,
                    $menu,returnUrl:$return,fullWidth:true);
            }
            $rows[]=['<strong>'.View::e($roomsText).'</strong>',View::e($name)
                .'<div class="registry-ui-reason">Договор № '.View::e($number).'</div>',View::e($days),
                '<strong>'.Controller::money($plan).'</strong>',$invoices,$state,
                '_attrs'=>'data-contract-id="'.$id.'"'];
        }
        if ($detail) throw new RuntimeException('Расчёт по договору не найден.',404);

        $heading='Счета за аренду';
        $back=$schedule?DocumentSchedulePage::route($schedule):'/rental/invoice-list';
        $tabs=[];
        foreach (self::TABS as $key=>$label) $tabs[$key]=[$label,$counts[$key]];
        $context=array_filter(compact('period','schedule'));
        $toolbar=self::issueButton($return);
        $summary='<span>Рассчитано <strong>'.$planned.'</strong> на <strong>'.Controller::money($plannedTotal).'</strong></span>'
            .'<span>Проведено в 1С <strong>'.$issued.'</strong> на <strong>'.Controller::money($issuedTotal).'</strong></span>'
            .'<span>Готовы к выпуску <strong>'.$releaseCount.'</strong></span>';
        $table=Controller::table(['Помещение','Арендатор','Дни аренды','Расчёт за январь','Выставлено в 1С','Состояние'],
            $rows,array_fill(0,6,'text'),columnWidths:['code','text','code','text','text','long'],
            inferRowLinks:false,horizontalScroll:true);
        $body=View::heading($heading,'За январь 2027',actions:self::link($back,$schedule?'Вернуться к графику':'К счетам и оплатам'))
            .RentalUI::notice().Controller::tabs($tabs,$tab,context:$context,parameter:'tab')
            .'<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions" data-expense-issue-status="'
            .View::e(self::route().'&issue_status=1').'" data-watch="'.(RentInvoiceRelease::busy($db)?'1':'0').'">'.$toolbar.'</div></div>'
            .'<section class="table-card registry-ui-card registry-ui-card--full-width">'
            .'<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'.$summary.'</div></div>'
            .$table.'</section>';
        return View::page($heading,$body,$menu,['variable-expense-issue.js?v=3']);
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

    private static function rentalDays(array $contract,array $coverage=[]): string
    {
        [$first,$last]=InvoicePeriods::bounds(self::PERIOD);
        if (!$contract['start_date']) return '—';
        $start=max($first,$contract['start_date'],$contract['servicing_effective_date']??$first);
        $end=min($last,$contract['end_date']?:$last);
        if ($coverage && count(array_unique(array_column($coverage,'start_date')))===1
            && count(array_unique(array_column($coverage,'end_date')))===1) {
            $start=$coverage[0]['start_date'];
            $end=$coverage[0]['end_date'];
        }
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
