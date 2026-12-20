<?php
declare(strict_types=1);

namespace Modules\Rental;

use DomainException;
use Modules\Integrations\{PrivateStore,Support,YakovlevReportEvidence};
use PDO;

/** Projections of current 1C originals and the 1C invoice payment register. */
final class OnecReports
{
    private const ZERO='0.00';
    private const AMOUNTS=['issued_amount','paid_amount','erp_without_bank_amount','waiting_amount','overdue_amount','review_amount','balance'];

    public function __construct(private PDO $db,private PrivateStore $store) {}

    private function source(string $today): array
    {
        $current=(new OnecReportInvoices($this->db,$this->store))->current($today);
        $evidence=YakovlevReportEvidence::latest($this->db,$this->store);
        $payments=$contracts=[];
        if ($evidence) {
            foreach ($evidence['contracts'] as $contract) $contracts[$contract['Ref_Key']]=$contract;
            foreach ($evidence['payments'] as $entry) {
                if (($entry['Active']??null)!==true || ($entry['СчетНаОплату_Type']??null)!=='StandardODATA.Document_СчетНаОплатуПокупателю') continue;
                $ref=$entry['СчетНаОплату'];
                $currency=$entry['Валюта_Key'];
                $amount=self::money($entry['Сумма']??null);
                $vat=self::money($entry['СуммаНДС']??null);
                $acc=$payments[$ref][$currency]??['amount'=>self::ZERO,'vat'=>self::ZERO];
                $payments[$ref][$currency]=[
                    'amount'=>self::add($acc['amount'],$amount),
                    'vat'=>self::add($acc['vat'],$vat),
                ];
            }
        }
        $missing=[];
        if (!$current['coverage'] || $current['uncovered_days']) {
            $missing[]='Нет полной подтверждённой выборки текущих счетов 1С за все архивные даты.';
        }
        if ($current['coverage'] && $current['coverage']['last_date']<$today) {
            $missing[]='Текущая выгрузка выставленных счетов 1С доступна по '.$current['coverage']['last_date'].'.';
        }
        if ($current['coverage'] && $current['coverage']['first_date']>'1900-01-01') {
            $missing[]='Покрытие исходных дат счетов 1С начинается '.$current['coverage']['first_date'].'.';
        }
        if (!$evidence) {
            $missing[]='Регистр оплаты счетов 1С ещё не загружен.';
        } elseif ($evidence['as_of']<$today) {
            $missing[]='Регистр оплаты счетов 1С доступен по '.$evidence['as_of'].'.';
        }
        $missing[]='В документах счета 1С нет подтверждённой индивидуальной даты оплаты. Просрочка и срок без этих данных не определяются.';
        return $current+[
            'customers'=>MonthlyInvoiceArchive::customers($this->db),
            'contracts'=>$contracts,'payments'=>$payments,'payment_as_of'=>$evidence['as_of']??null,
            'payment_coverage'=>$evidence?['first_date'=>'1900-01-01','last_date'=>$evidence['as_of'],'finished_at'=>$evidence['finished_at'],
                'source'=>'AccumulationRegister_ОплатаСчетов_RecordType']:null,
            'closing'=>$evidence['closing']??null,
            'closing_finished_at'=>$evidence['finished_at']??null,
            'missing'=>$missing,
        ];
    }

    /** Sum exact posted movements. A completed register query establishes a zero when a ref is absent. */
    private static function payment(array $source,array $doc): array
    {
        if (!$source['payment_as_of'] || $doc['document_date']>$source['payment_as_of']) return ['amount'=>null,'vat'=>null];
        $byCurrency=$source['payments'][$doc['reference']]??[];
        $currency=$doc['record']['ВалютаДокумента_Key']??null;
        if (!$currency || array_diff(array_keys($byCurrency),[$currency])) return ['amount'=>null,'vat'=>null];
        $payment=$byCurrency[$currency]??['amount'=>self::ZERO,'vat'=>self::ZERO];
        if ($payment['amount']===null || bccomp($payment['amount'],self::ZERO,2)<0
            || bccomp($payment['amount'],$doc['amount'],2)>0) return ['amount'=>null,'vat'=>null];
        if ($payment['vat']!==null && (bccomp($payment['vat'],self::ZERO,2)<0 || bccomp($payment['vat'],$payment['amount'],2)>0)) {
            $payment['vat']=null;
        }
        return $payment;
    }

    private static function names(array $source,array $doc): array
    {
        $record=$doc['record'];
        return [
            'tenant'=>$source['customers'][$record['Контрагент_Key']??'']??null,
            'contract_number'=>$source['contracts'][$record['ДоговорКонтрагента_Key']??'']['Номер']??null,
        ];
    }

    private static function add(?string $a,?string $b): ?string
    {
        return $a===null || $b===null ? null : bcadd($a,$b,2);
    }

    private static function money(mixed $value): ?string
    {
        try {
            $amount=Support::money($value);
            return $amount!==null && bccomp($amount,bcadd($amount,self::ZERO,2),8)===0 ? bcadd($amount,self::ZERO,2) : null;
        } catch (\InvalidArgumentException $error) {
            return null;
        }
    }

    private static function paymentState(string $amount,?string $paid): string
    {
        return match (true) {
            $paid===null=>'unknown',
            bccomp($amount,$paid,2)===0=>'paid',
            $paid===self::ZERO=>'unpaid',
            default=>'partial',
        };
    }

    private static function paidForMonth(array $payment,string $docAmount,string $rentMonth,int $monthCount): ?string
    {
        $paid=$payment['amount'];
        if ($paid===null || $paid===self::ZERO) return $paid;
        if (bccomp($paid,$docAmount,2)===0) return $rentMonth;
        return $monthCount===1 && bccomp($docAmount,$rentMonth,2)===0 ? $paid : null;
    }

    private static function netPayment(?string $net,string $gross,?string $paid,array $payment): ?string
    {
        if ($paid===self::ZERO) return self::ZERO;
        if ($net===null || $paid===null) return null;
        if (bccomp($paid,$gross,2)===0) return $net;
        if ($payment['vat']===null) return null;
        $amount=bcsub($paid,$payment['vat'],2);
        return bccomp($amount,self::ZERO,2)>=0 && bccomp($amount,$net,2)<=0
            && bccomp($payment['vat'],bcsub($gross,$net,2),2)<=0 ? $amount : null;
    }

    private static function amounts(?string $issued,?string $paid,string $state): array
    {
        $balance=$issued!==null && $paid!==null ? bcsub($issued,$paid,2) : null;
        $zero=$issued===null?null:self::ZERO;
        return ['issued_amount'=>$issued,'paid_amount'=>$paid,'erp_without_bank_amount'=>self::ZERO,
            'waiting_amount'=>in_array($state,['unpaid','partial'],true)?$balance:$zero,'overdue_amount'=>$zero,
            'review_amount'=>$state==='unknown'?$balance:$zero,'balance'=>$balance];
    }

    private static function status(string $state,string $closed='settled'): string
    {
        return match($state) {
            'paid'=>$closed,
            'unpaid','partial'=>'waiting',
            default=>'review',
        };
    }

    private static function incompleteSummary(array $summary): array
    {
        return array_replace($summary,array_fill_keys(array_keys($summary),null),[
            'erp_without_bank_amount'=>self::ZERO,
        ]);
    }

    private static function summary(array $rows): array
    {
        $sum=array_fill_keys(self::AMOUNTS,self::ZERO);
        foreach ($rows as $row) foreach (self::AMOUNTS as $field) $sum[$field]=self::add($sum[$field],$row[$field]);
        $difference=$sum['issued_amount'];
        foreach (array_slice(self::AMOUNTS,1,-1) as $field) {
            $difference=$difference===null || $sum[$field]===null ? null : bcsub($difference,$sum[$field],2);
        }
        return $sum+['difference'=>$difference];
    }

    public function rent(array $months,string $today,string $basis): array
    {
        $source=$this->source($today);
        $rows=$issues=$summaries=[];
        $unknownPeriod=0;
        foreach ($source['documents'] as $doc) {
            $record=$doc['record'];
            $lines=PhysicalRentScope::lines($record);
            if (!$lines) continue;
            $names=self::names($source,$doc);
            $total=self::money($doc['amount']);
            if ($total===null) continue;
            try {
                $periods=MonthlyRentReconciliation::sourceMonths($record,$total,$doc['document_date'],$lines);
            } catch (DomainException $error) {
                $unknownPeriod++;
                $issues[]=['service_months'=>[],'invoice_number'=>$doc['number'],'tenant'=>$names['tenant'],
                    'reason'=>'В оригинале 1С не определён месяц услуг или сумма строк аренды.','included'=>false];
                continue;
            }
            $netPeriods=[];
            try {
                $netPeriods=MonthlyRentReconciliation::sourceMonths($record,$total,$doc['document_date'],$lines,true);
            } catch (DomainException $error) {
                // VAT evidence may be incomplete while the gross invoice is confirmed.
            }
            $payment=self::payment($source,$doc);
            foreach (array_intersect_key($periods,array_fill_keys($months,true)) as $month=>$gross) {
                $paid=self::paidForMonth($payment,$total,$gross,count($periods));
                $net=$netPeriods[$month]??null;
                $netPaid=self::netPayment($net,$gross,$paid,$payment);
                $state=self::paymentState($gross,$paid);
                $grossAmounts=self::amounts($gross,$paid,$state);
                $netAmounts=self::amounts($net,$netPaid,$state);
                $row=[
                    'service_month'=>$month,'invoice_id'=>$doc['reference'],'invoice_number'=>$doc['number'],
                    'invoice_date'=>$doc['document_date'],'due_date'=>null,
                    'status'=>self::status($state),'payment_status'=>$state,
                    'issued_before_month'=>substr($doc['document_date'],0,7)<$month,
                ]+$names+($basis==='net'?$netAmounts:$grossAmounts);
                if ($basis==='net') $row['amounts_with_vat']=$grossAmounts;
                $rows[]=$row;
                if ($row['status']==='review' || $row['issued_amount']===null || $row['paid_amount']===null) {
                    $reason=match (true) {
                        $row['issued_amount']===null=>'В строках 1С не подтверждён НДС.',
                        $row['paid_amount']===null=>'Оплата за этот месяц услуг не определена по регистру 1С.',
                        default=>'В 1С не определён индивидуальный срок оплаты.',
                    };
                    $issues[]=['service_months'=>[$month],'tenant'=>$names['tenant'],'invoice_number'=>$doc['number'],'reason'=>$reason,'included'=>true];
                }
            }
        }
        usort($rows,static fn(array $a,array $b): int=>
            [$a['service_month'],$a['invoice_date'],$a['invoice_number'],$a['invoice_id']]<=>
            [$b['service_month'],$b['invoice_date'],$b['invoice_number'],$b['invoice_id']]);
        foreach ($months as $month) {
            $items=array_values(array_filter($rows,static fn(array $r):bool=>$r['service_month']===$month));
            $counts=array_count_values(array_column($items,'status'));
            $summary=self::summary($items)+[
                'service_month'=>$month,'issued_count'=>count($items),
                'issued_before_month_count'=>count(array_filter($items,static fn(array $r):bool=>$r['issued_before_month'])),
                'settled_count'=>$counts['settled']??0,'waiting_count'=>$counts['waiting']??0,'overdue_count'=>0,'review_count'=>$counts['review']??0,
            ];
            $summaries[]=!$source['coverage'] || $source['uncovered_days'] || $unknownPeriod
                ? array_replace(self::incompleteSummary($summary),['service_month'=>$month]) : $summary;
        }
        if ($unknownPeriod) $source['missing'][]='Не удалось определить месяц услуг по '.$unknownPeriod.' счетам 1С с начислением аренды.';
        $unknownPayment=count(array_filter($rows,static fn(array $r):bool=>$r['paid_amount']===null));
        if ($unknownPayment) $source['missing'][]='По '.$unknownPayment.' строкам аренды оплата в выбранной базе не определена по данным 1С.';
        $unknownVat=count(array_filter($rows,static fn(array $r):bool=>$r['issued_amount']===null));
        if ($unknownVat) $source['missing'][]='По '.$unknownVat.' строкам аренды не подтверждён НДС.';
        $total=self::summary($rows)+['distinct_invoice_count'=>count(array_unique(array_column($rows,'invoice_id')))];
        $complete=$source['coverage']!==null && !$source['uncovered_days'] && !$unknownPeriod;
        return [
            'source_basis'=>'onec','amount_basis'=>$basis,'currency'=>'RUB','as_of'=>$source['coverage']['last_date']??null,'months'=>$summaries,'rows'=>$rows,'issues'=>$issues,
            'totals'=>$complete?$total:self::incompleteSummary($total),'invoices_complete'=>$complete,
            'coverage'=>['invoices'=>$source['coverage'],'bank'=>null,'payments'=>$source['payment_coverage']],
            'payment_as_of'=>$source['payment_as_of'],'missing_sources'=>$source['missing'],
        ];
    }

    /** The native invoice writer records part 1 with an ERP marker and part 2 with an explicit number. */
    private static function variablePart(array $doc): ?array
    {
        $comment=trim((string)($doc['record']['Комментарий']??''));
        if (!preg_match('/^Переменные расходы(?:\s|$)/iu',$comment)) return null;
        if (!preg_match('/^Переменные расходы\s+(\d{4}-(?:0[1-9]|1[0-2]))(.*)$/iu',$comment,$match)) {
            return ['month'=>null,'part'=>null];
        }
        $marker='·\s*ERP\s+[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}';
        $suffix=trim($match[2]);
        $part=null;
        if (preg_match('/^·\s*часть\s*([12])(?:\s*'.$marker.')?$/iu',$suffix,$number)) $part=(int)$number[1];
        elseif (preg_match('/^'.$marker.'$/iu',$suffix)) $part=1;
        return ['month'=>$match[1],'part'=>$part];
    }

    public function expenseMonths(string $today,int $part): array
    {
        $source=(new OnecReportInvoices($this->db,$this->store))->current($today);
        $months=[];
        foreach ($source['documents'] as $doc) {
            $scope=self::variablePart($doc);
            if ($scope && $scope['month']!==null && ($scope['part']===$part || $scope['part']===null)) {
                $months[$scope['month']]=true;
            }
        }
        return array_keys($months);
    }

    private static function invoiceNet(array $record,string $gross): ?string
    {
        $includesVat=$record['СуммаВключаетНДС']??null;
        $lines=array_merge($record['Товары']??[],$record['Услуги']??[]);
        if (!is_bool($includesVat) || !$lines) return null;
        $sum=$tax=self::ZERO;
        foreach ($lines as $line) {
            $sum=self::add($sum,self::money($line['Сумма']??null));
            $tax=self::add($tax,self::money($line['СуммаНДС']??null));
        }
        if ($sum===null || $tax===null) return null;
        $whole=$includesVat?$sum:bcadd($sum,$tax,2);
        return bccomp($whole,$gross,2)===0 ? bcsub($gross,$tax,2) : null;
    }

    public function expenses(string $month,string $today,string $basis,int $part=1): array
    {
        return $this->expenseParts($month,$today,$basis,[$part])[$part];
    }

    /** Project the requested parts against the same invoice and payment evidence. */
    public function expenseParts(string $month,string $today,string $basis,array $parts): array
    {
        $source=$this->source($today);
        $closingCoverage=$source['closing']?[
            'first_date'=>$source['closing']['first_date'],'last_date'=>$source['closing']['last_date'],
            'finished_at'=>$source['closing_finished_at'],
        ]:null;
        $closingComplete=$closingCoverage && $source['coverage']
            && $closingCoverage['first_date']<=$source['coverage']['first_date']
            && $closingCoverage['last_date']>=$source['coverage']['last_date']
            && $closingCoverage['finished_at']>=$source['coverage']['finished_at'];
        $closing=new OnecClosingDocuments($source['closing'],$closingComplete?$source['coverage']['last_date']:null);
        $reports=[];
        foreach ($parts as $part) {
            $reports[$part]=self::expensePart($month,$basis,$part,$source,$closing,$closingCoverage,(bool)$closingComplete);
        }
        return $reports;
    }

    private static function expensePart(string $month,string $basis,int $part,array $source,
        OnecClosingDocuments $closing,?array $closingCoverage,bool $closingComplete): array
    {
        $rows=$amounts=$withVat=$taxes=$nets=[];
        $ambiguousPart=$unknownAmount=0;
        foreach ($source['documents'] as $doc) {
            $scope=self::variablePart($doc);
            if (!$scope || ($scope['month']!==null && $scope['month']!==$month)) continue;
            if ($scope['part']===null || $scope['month']===null) {
                $ambiguousPart++;
                continue;
            }
            if ($scope['part']!==$part) continue;
            $gross=self::money($doc['amount']);
            if ($gross===null) {
                $unknownAmount++;
                continue;
            }
            $net=self::invoiceNet($doc['record'],$gross);
            $payment=self::payment($source,$doc);
            $paid=$payment['amount'];
            $netPaid=self::netPayment($net,$gross,$paid,$payment);
            $state=self::paymentState($gross,$paid);
            $grossAmounts=self::amounts($gross,$paid,$state);
            $netAmounts=self::amounts($net,$netPaid,$state);
            $selected=$basis==='net'?$netAmounts:$grossAmounts;
            $vat=$net===null?null:bcsub($gross,$net,2);
            $rows[]=self::names($source,$doc)+[
                'rooms'=>[],'reimbursable'=>null,'to_bill'=>null,'difference'=>null,
                'invoice'=>['number'=>$doc['number'],'reference'=>$doc['reference'],'date'=>$doc['document_date'],'state'=>'posted','delivery'=>null,
                    'amount'=>$gross,'amount_before_vat'=>$net,'vat'=>$vat],
                'paid'=>$selected['paid_amount'],'balance'=>$selected['balance'],
                'collection_status'=>self::status($state,'paid'),'payment_status'=>$state,'overdue_from'=>null,
                'amounts_with_vat'=>['paid'=>$grossAmounts['paid_amount'],'balance'=>$grossAmounts['balance']],
                'closing_documents'=>$closing->forInvoice($doc),
            ];
            $amounts[]=$selected;
            $withVat[]=$grossAmounts;
            $taxes[]=$vat;
            $nets[]=$net;
        }
        usort($rows,static fn(array $a,array $b): int=>[$a['invoice']['date'],$a['invoice']['number']]<=>[$b['invoice']['date'],$b['invoice']['number']]);
        $total=self::summary($amounts);
        $grossTotal=self::summary($withVat);
        $unknown=['reimbursable','to_bill','current_charges','positive_adjustments','negative_adjustments',
            'noncompensated','allocated_charges','without_compensation'];
        $totals=array_fill_keys($unknown,null)+[
            'posted'=>$total['issued_amount'],'posted_before_vat'=>array_reduce($nets,self::add(...),self::ZERO),
            'posted_vat'=>array_reduce($taxes,self::add(...),self::ZERO),
            'paid'=>$total['paid_amount'],'balance'=>$total['balance'],
            'amounts_with_vat'=>['posted'=>$grossTotal['issued_amount'],'paid'=>$grossTotal['paid_amount'],'balance'=>$grossTotal['balance']],
        ];
        $missing=$source['missing'];
        $missing[]='В 1С не подтверждены первичные начисления поставщиков части '.$part.', перерасчёты и распределение расходов между помещениями.';
        if ($ambiguousPart) $missing[]='По '.$ambiguousPart.' проведённым счетам переменных расходов 1С не определены часть или месяц услуг.';
        if ($unknownAmount) $missing[]='По '.$unknownAmount.' счетам переменных расходов 1С не подтверждена точная сумма.';
        if (!$closingComplete) $missing[]='В 1С не подтверждена полная актуальная выборка закрывающих документов.';
        $unknownPayment=count(array_filter($rows,static fn(array $r):bool=>$r['paid']===null));
        if ($unknownPayment) $missing[]='По '.$unknownPayment.' счетам переменных расходов оплата в выбранной базе не определена по данным 1С.';
        $unknownVat=count(array_filter($rows,static fn(array $r):bool=>$r['invoice']['vat']===null));
        if ($unknownVat) $missing[]='По '.$unknownVat.' счетам переменных расходов не подтверждён НДС.';
        $review=array_filter($rows,static fn(array $r):bool=>$r['collection_status']==='review');
        $waitingCount=count(array_filter($rows,static fn(array $r):bool=>$r['collection_status']==='waiting'));
        $paidCount=count($rows)-count($review)-$waitingCount;
        $knownBalances=self::ZERO;
        $unknownBalance=0;
        foreach ($review as $row) {
            if ($row['balance']===null) $unknownBalance++;
            else $knownBalances=bcadd($knownBalances,$row['balance'],2);
        }
        $keys=['reimbursable','to_bill','posted','paid','balance'];
        $known=array_fill_keys($keys,0);
        $incomplete=array_fill_keys($keys,0)+['suppliers'=>1,'vat'=>0];
        $incomplete['reimbursable']=$incomplete['to_bill']=count($rows);
        foreach ($rows as $row) {
            foreach (['posted'=>$basis==='net'?$row['invoice']['amount_before_vat']:$row['invoice']['amount'],'paid'=>$row['paid'],'balance'=>$row['balance']] as $key=>$value) {
                if ($value===null) $incomplete[$key]++; else $known[$key]++;
            }
            if ($row['invoice']['vat']===null) $incomplete['vat']++;
        }
        $complete=$source['coverage']!==null && !$source['uncovered_days'] && !$ambiguousPart && !$unknownAmount;
        if (!$complete) {
            $totals=array_fill_keys(array_keys($totals),null);
            $totals['amounts_with_vat']=array_fill_keys(['posted','paid','balance'],null);
        }
        return [
            'source_basis'=>'onec','amount_basis'=>$basis,'as_of'=>$source['coverage']['last_date']??null,'currency'=>'RUB','rows'=>$rows,'totals'=>$totals,'suppliers'=>[],
            'invoices_complete'=>$complete,'ambiguous_part_count'=>$ambiguousPart,
            'closing_documents'=>OnecClosingDocuments::summary($rows,$complete && $closingComplete),
            'supplier_totals'=>array_fill_keys(['received','expected','missing','payable_missing','charged','adjustment','net','payable',
                'positive_adjustments','negative_adjustments'],null),
            'collections'=>[
                'paid'=>['invoice_count'=>$complete?$paidCount:null,'amount'=>$complete?$total['paid_amount']:null],
                'waiting'=>['invoice_count'=>$complete?$waitingCount:null,'amount'=>$complete?$total['waiting_amount']:null],
                'overdue'=>['invoice_count'=>$complete?0:null,'amount'=>$complete?self::ZERO:null],
                'review'=>['invoice_count'=>$complete?count($review):null,'known_balance'=>$complete?$knownBalances:null,'unknown_balance_count'=>$complete?$unknownBalance:null],
            ],
            'overdue_business_days'=>null,'payment_as_of'=>$source['payment_as_of'],'bank_coverage'=>null,
            'coverage'=>['invoices'=>$source['coverage'],'payments'=>$source['payment_coverage'],'closing_documents'=>$closingCoverage],
            'known'=>$known,'incomplete'=>$incomplete,'missing_sources'=>$missing,
        ];
    }

    public static function vacant(string $today): array
    {
        return [
            'source_basis'=>'onec','currency'=>'RUB','as_of'=>$today,'rows'=>[],'subtotals'=>[],
            'totals'=>array_fill_keys(['count','with_area','with_rent','area_m2','previous_monthly_rent'],null),
            'missing_sources'=>['В 1С не подтверждён полный реестр сдаваемых физических помещений с площадью, этажом и номером.',
                'В 1С не подтверждены занятость, периоды фактической аренды и ставки по каждому помещению.'],
        ];
    }
}
