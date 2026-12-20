<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\DB;
use Modules\Integrations\{Config, PrivateStore, Support, YakovlevImport};
use PDO;
use RuntimeException;

final class VariableExpenseReport
{
    private const ZERO = '0.00';
    public const OVERDUE_WORKDAYS = 3;

    public static function authorize(array $actor): void
    {
        RegularInvoice::requireAccessFor($actor,1);
    }

    public static function forMonth(PDO $db,string $month,string $today,?array $registry=null,VariableExpenseScope $scope=VariableExpenseScope::First): array
    {
        $coverage = self::bankCoverage($db);
        $lastDate = $coverage[0]['last_date'] ?? null;
        $paymentAsOf = $lastDate !== null ? min($today,$lastDate) : null;
        return self::read($db,$registry ?? VariableExpenses::registry($db,$month,$scope),
            VariableExpenseIssue::current($db,$scope),$paymentAsOf ?? $today,$coverage) + ['payment_as_of'=>$paymentAsOf];
    }

    public static function closingQuestion(PDO $db,int $id): ?string
    {
        foreach (VariableExpenseScope::cases() as $scope) {
            $saved=VariableExpenses::billingFact($db,$id,$scope);
            $batch=VariableExpenseIssue::current($db,$scope);
            $job=$batch['jobs'][$id] ?? [];
            $openAmount=bccomp(UpdEvidence::money($saved['amount'] ?? null) ?? self::ZERO,self::ZERO,2)>0;
            if (!$openAmount && empty($saved['invoice_number']) && (!$job || ($job['state'] ?? '')==='rolled_back')) continue;
            $report=self::forMonth($db,VariableExpenses::MONTH,date('Y-m-d'),scope:$scope);
            $entry=$report['rows'][$id] ?? [];
            $invoice=$entry['invoice'] ?? [];
            if (($entry['balance'] ?? null)===self::ZERO && ($invoice['state'] ?? '')==='posted') continue;
            $number=$invoice['number'] ?? $saved['invoice_number'] ?? '';
            return $number===''
                ? 'По договору открыт расчёт переменных расходов. Проверьте его в реестре.'
                : 'Сверьте остаток по счёту за переменные расходы № '.$number.'.';
        }
        return null;
    }

    public static function partTwoParameters(\DateTimeImmutable $now): array
    {
        $months=[];
        try {
            $months=(new OnecReports(DB::pdo(),Config::store()))->expenseMonths($now->format('Y-m-d'),2);
        } catch (RuntimeException|\InvalidArgumentException $error) {
            // Keep the catalog available; the report itself will disclose unavailable source evidence.
        }
        $months=array_values(array_unique([VariableExpenses::MONTH,...$months]));
        sort($months);
        return ['month'=>['default'=>end($months),'values'=>$months],
            'source_basis'=>['default'=>'onec','values'=>['onec','erp']],
            'amount_basis'=>['default'=>'net','values'=>['gross','net']]];
    }

    public static function generatePartTwo(string $today,array $parameters,array $actor): array
    {
        if (($parameters['source_basis']??'onec')==='erp') {
            return VariableExpenseAnalytics::generatePart($today,$parameters,VariableExpenseScope::Second);
        }
        return (new OnecReports(DB::pdo(),Config::store()))->expenses($parameters['month'],$today,$parameters['amount_basis'],2);
    }

    public static function generate(string $today,array $parameters,array $actor): array
    {
        if (($parameters['source_basis']??'legacy')==='erp') {
            return VariableExpenseAnalytics::generatePart($today,$parameters,VariableExpenseScope::First);
        }
        if (($parameters['source_basis'] ?? 'legacy') === 'onec') {
            return (new OnecReports(DB::pdo(),Config::store()))->expenses($parameters['month'],$today,$parameters['amount_basis'] ?? 'gross');
        }
        if (($parameters['amount_basis'] ?? 'gross') !== 'gross') {
            throw new RuntimeException('Выберите источник 1С для отчёта без НДС.',422);
        }
        $report = self::forMonth(DB::pdo(),$parameters['month'],$today);
        $totals = $report['totals'];
        foreach ($totals as $key=>&$amount) {
            if ($report['incomplete'][$key] && !$report['known'][$key]) $amount = null;
        }
        unset($amount);
        $supplierTotals = self::supplierSummary($report['providers']);
        $totals['current_charges'] = $supplierTotals['charged'];
        $totals['positive_adjustments'] = $supplierTotals['positive_adjustments'];
        $totals['negative_adjustments'] = $supplierTotals['negative_adjustments'];
        $totals['noncompensated'] = $report['noncompensated'];
        $totals['allocated_charges'] = $totals['reimbursable'] !== null && $totals['noncompensated'] !== null
            ? bcadd($totals['reimbursable'],$totals['noncompensated'],2) : null;

        $rows = [];
        $overdueDates = [];
        $postedBeforeVat = $postedVat = self::ZERO;
        $missingVat = 0;
        $collections = [
            'paid'=>['invoice_count'=>0,'amount'=>$totals['paid']],
            'waiting'=>['invoice_count'=>0,'amount'=>self::ZERO],
            'overdue'=>['invoice_count'=>0,'amount'=>self::ZERO],
            'review'=>['invoice_count'=>0,'known_balance'=>self::ZERO,'unknown_balance_count'=>0],
        ];
        foreach ($report['rows'] as $entry) {
            $invoice = $entry['invoice'];
            $overdueFrom = null;
            $collectionStatus = null;
            $beforeVat = null;
            if ($invoice['state'] === 'posted') {
                $vat = $invoice['vat'] ?? null;
                if ($vat === null) {
                    $missingVat++;
                } else {
                    $beforeVat = bcsub($invoice['amount'],$vat,2);
                    $postedVat = bcadd($postedVat,$vat,2);
                    $postedBeforeVat = bcadd($postedBeforeVat,$beforeVat,2);
                }

                if (!array_key_exists($invoice['date'],$overdueDates)) {
                    $overdueDates[$invoice['date']] = PaymentDayCalendar::reportingAfter($invoice['date'],self::OVERDUE_WORKDAYS);
                }
                $overdueFrom = $overdueDates[$invoice['date']];
                $balance = $entry['balance'];
                $collectionStatus = match (true) {
                    $balance === null => 'review',
                    $balance === self::ZERO => 'paid',
                    $overdueFrom === null => 'review',
                    $report['payment_as_of'] >= $overdueFrom => 'overdue',
                    default => 'waiting',
                };
                $collections[$collectionStatus]['invoice_count']++;
                if ($collectionStatus === 'review') {
                    if ($balance === null) $collections['review']['unknown_balance_count']++;
                    else $collections['review']['known_balance'] = bcadd($collections['review']['known_balance'],$balance,2);
                } elseif ($collectionStatus !== 'paid') {
                    $collections[$collectionStatus]['amount'] = bcadd($collections[$collectionStatus]['amount'],$balance,2);
                }
            }
            $rows[] = [
                'contract_number'=>$entry['contract']['number'],
                'tenant'=>$entry['contract']['tenant'],
                'rooms'=>array_map(static fn(string $name,array $room): array =>
                    ['name'=>$name,'rented_days'=>array_values($room['days'] ?? [])],
                    array_keys($entry['rooms']),array_values($entry['rooms'])),
                'reimbursable'=>$entry['reimbursable'],
                'invoice'=>[
                    'number'=>$invoice['number'],'date'=>$invoice['date'],'state'=>$invoice['state'],
                    'delivery'=>$invoice['delivery'],'amount'=>$invoice['amount'],'vat'=>$invoice['vat'] ?? null,
                    'amount_before_vat'=>$beforeVat,
                ],
                'to_bill'=>$entry['to_bill'],'paid'=>$entry['paid'],'balance'=>$entry['balance'],
                'difference'=>$entry['difference'],'collection_status'=>$collectionStatus,'overdue_from'=>$overdueFrom,
            ];
        }
        $totals['posted_before_vat'] = $missingVat || $report['incomplete']['posted'] ? null : $postedBeforeVat;
        $totals['posted_vat'] = $missingVat || $report['incomplete']['posted'] ? null : $postedVat;
        $totals['without_compensation'] = $totals['allocated_charges'] !== null && $totals['posted_before_vat'] !== null
            ? bcsub($totals['allocated_charges'],$totals['posted_before_vat'],2) : null;
        return ['as_of'=>$today,'currency'=>'RUB','rows'=>$rows,'totals'=>$totals,'suppliers'=>$report['providers'],
            'supplier_totals'=>$supplierTotals,
            'collections'=>$collections,'overdue_business_days'=>self::OVERDUE_WORKDAYS,'payment_as_of'=>$report['payment_as_of'],'bank_coverage'=>$report['coverage'][0] ?? null,
            'known'=>$report['known'],'incomplete'=>$report['incomplete']+['vat'=>$missingVat]];
    }

    public static function read(PDO $db,array $registry,array $batch,string $today,?array $coverage=null,bool $readBank=true): array
    {
        $store=Config::store();
        $rows=$targets=$duplicates=[];
        $totals=array_fill_keys(['reimbursable','to_bill','posted','paid','balance'],self::ZERO);
        $known=array_fill_keys(array_keys($totals),0);
        $incomplete=array_fill_keys(['suppliers','reimbursable','to_bill','posted','paid','balance'],0);
        $providers=self::supplierTotals(isset($registry['supplierSources']) ? [['sources'=>$registry['supplierSources']]] : $registry['rooms']);
        foreach ($providers as $provider) $incomplete['suppliers']+=$provider['missing'];

        foreach ($registry['groups'] as $id=>$group) {
            $job=$batch['jobs'][$id] ?? [];
            $invoice=self::invoice($db,$store,$group['saved'],$job,!empty($batch['rollback']));
            $reimbursable=$group['compensation_total'] ?? null;
            $toBill=VariableExpenses::confirmedAmount($group);
            $difference=null;
            if ($invoice['state']==='posted') {
                $hasInvoiceCalculation=isset($group['invoice_total']) || isset($group['preview_total'])
                    || VariableExpenses::currentConfirmation($group);
                if ($hasInvoiceCalculation && $toBill!==null && $toBill!==$invoice['amount']) {
                    $difference=bcsub($toBill,$invoice['amount'],2);
                }
                $toBill=self::ZERO;
            } elseif ($invoice['state']==='review') {
                // A contradictory or still-processing invoice must be checked before issuing again.
                $toBill=null;
            }
            if ($invoice['state']==='review') $incomplete['posted']++;
            if (isset($invoice['reference'])) {
                $ref=$invoice['reference'];
                if (isset($targets[$ref])) $duplicates[$ref]=true;
                $targets[$ref]=$invoice;
            }
            $rows[$id]=['contract'=>$group['contract'],'rooms'=>$group['rooms'],'reimbursable'=>$reimbursable,
                'invoice'=>$invoice,'to_bill'=>$toBill,'difference'=>$difference,'paid'=>null,'balance'=>null,'payment_state'=>null];
        }

        $coverage??=$readBank?self::bankCoverage($db):[];
        $review=$settled=[];
        $targets=array_diff_key($targets,$duplicates);
        if ($readBank && $targets) {
            $since=min(array_column($targets,'date'));
            $settled=(new MonthlyBankEvidence($db,$store))->settled($targets,$targets,$today,since:$since,review:$review);
        }
        foreach ($rows as &$row) {
            $invoice=$row['invoice'];
            $ref=$invoice['reference'] ?? '';
            if (isset($duplicates[$ref])) {
                $row['invoice']['state']='review';
                $row['invoice']['amount']=null;
                $row['to_bill']=null;
                $incomplete['posted']++;
            } elseif ($invoice['state']==='posted') {
                $covered=self::coveredThrough($coverage,$invoice['date'],$today);
                $row['paid']=$settled[$ref] ?? null;
                if (isset($review[$ref])) {
                    $row['payment_state']='Проверить поступление или возврат';
                } elseif ($ref==='' || $covered===null) {
                    $row['payment_state']=$ref===''?'Счёт пока не связан с банковским архивом':'Выписка за нужные даты ещё неполная';
                } else {
                    $row['paid']??=self::ZERO;
                    $row['balance']=bcsub($invoice['amount'],$row['paid'],2);
                    $row['payment_state']=match(true) {
                        $row['balance']===self::ZERO=>'Оплачен',
                        $row['paid']===self::ZERO=>'Поступлений в выписке нет',
                        default=>'Оплачен частично',
                    };
                }
                foreach (['paid','balance'] as $key) {
                    if ($row[$key]===null || ($key==='paid' && isset($review[$ref]))) $incomplete[$key]++;
                    if ($row[$key]!==null) {
                        $totals[$key]=bcadd($totals[$key],$row[$key],2);
                        $known[$key]++;
                    }
                }
                $totals['posted']=bcadd($totals['posted'],$invoice['amount'],2);
                $known['posted']++;
            }
            foreach (['reimbursable','to_bill'] as $key) {
                if ($row[$key]===null) $incomplete[$key]++;
                else {
                    $totals[$key]=bcadd($totals[$key],$row[$key],2);
                    $known[$key]++;
                }
            }
        }
        unset($row);
        // A conflict without a resolved group still leaves unallocated costs in the period.
        foreach ($registry['rooms'] as $room) {
            if ($room['occupancy']==='check') $incomplete['reimbursable']++;
        }
        $noncompensated=$incomplete['suppliers'] || $incomplete['reimbursable']
            ? null : $registry['summary']['noncompensated_total'];
        return compact('rows','providers','totals','known','incomplete','noncompensated','coverage');
    }

    public static function supplierSummary(array $providers): array
    {
        $totals = self::emptySupplierTotal();
        foreach ($providers as $provider) {
            foreach ($totals as $key=>$total) {
                $totals[$key] = is_int($total) ? $total+$provider[$key] : bcadd($total,$provider[$key],2);
            }
        }
        return $totals;
    }

    private static function emptySupplierTotal(): array
    {
        return array_fill_keys(['received','expected','missing','payable_missing'],0)
            + array_fill_keys(['charged','adjustment','net','payable','positive_adjustments','negative_adjustments'],self::ZERO);
    }

    public static function supplierTotals(array $rooms): array
    {
        $totals=[];
        foreach ($rooms as $room) foreach ($room['sources'] as $provider=>$source) {
            $provider=$source['provider'] ?? $provider;
            $totals[$provider]??=self::emptySupplierTotal();
            $row=&$totals[$provider];
            $row['expected']++;
            $row['received']+=(int)$source['received'];
            if ($source['amount']===null) $row['missing']++;
            else {
                $adjustment=$source['adjustment'] ?? self::ZERO;
                $row['charged']=bcadd($row['charged'],$source['amount'],2);
                $row['adjustment']=bcadd($row['adjustment'],$adjustment,2);
                $sign=bccomp($adjustment,self::ZERO,2);
                if ($sign!==0) {
                    $key=$sign>0 ? 'positive_adjustments' : 'negative_adjustments';
                    $row[$key]=bcadd($row[$key],$adjustment,2);
                }
                $row['net']=bcadd($row['net'],bcadd($source['amount'],$adjustment,2),2);
            }
            if ($source['payable']===null) $row['payable_missing']++;
            else $row['payable']=bcadd($row['payable'],$source['payable'],2);
            unset($row);
        }
        return $totals;
    }

    private static function invoice(PDO $db,PrivateStore $store,array $saved,array $job,bool $rollback): array
    {
        $receipt=$job['invoice'] ?? [];
        $state=$job['state'] ?? '';
        $liveJob=$state!=='rolled_back' && !empty($receipt['number']);
        $number=$liveJob?$receipt['number']:($saved['invoice_number'] ?? null);
        $date=$liveJob?$receipt['date']:($saved['invoice_date'] ?? null);
        $amount=$liveJob?UpdEvidence::money($job['amount'] ?? null):null;
        $delivery='Передача не подтверждена';
        if ($number!==null && $number===($saved['invoice_number'] ?? null) && $date===($saved['invoice_date'] ?? null)
            && ($saved['edo'] ?? '')==='sent' && !empty($saved['edo_reference'])) {
            $delivery='Отправлен через ЭДО';
        } elseif ($liveJob) {
            $delivery=match($job['edo'] ?? '') {
                'draft'=>'Черновик Диадока создан',
                'manual_pdf'=>'PDF для передачи вручную',
                'no_exchange'=>'Нет активного ЭДО',
                default=>$delivery,
            };
        }
        if ($number===null) {
            return ['state'=>match($state) {
                'rolled_back'=>'cancelled',
                'failed','queued','running'=>'review',
                default=>'none',
            },'number'=>null,'date'=>null,'amount'=>null,'delivery'=>null];
        }
        $result=compact('number','date','delivery')+['state'=>'review','amount'=>null];
        if (($liveJob && $rollback && $state!=='complete')
            || ($liveJob && isset($saved['invoice_number']) && ($saved['invoice_number']!==$number || $saved['invoice_date']!==$date))) {
            return $result;
        }
        $ref=$liveJob?($job['key'] ?? null):null;
        $query=$db->prepare("SELECT id,source_id,number,document_date,amount,status,raw_path,raw_sha256 FROM external_documents
            WHERE provider=? AND account_id='invoices' AND "
            .($ref===null?'number=? AND document_date=?':'source_id=?'));
        $query->execute($ref===null?[YakovlevImport::PROVIDER,$number,$date]:[YakovlevImport::PROVIDER,'invoices:'.$ref]);
        $rows=$query->fetchAll();
        if (!$rows && $liveJob && $amount!==null) {
            // The release journal records a posted readback before creating any draft.
            return array_replace($result,['state'=>'posted','amount'=>$amount]);
        }
        if (count($rows)!==1) return $result;
        $original=$rows[0];
        $originalAmount=UpdEvidence::money($original['amount']);
        if ($original['status']!=='Проведён' || $original['number']!==$number || $original['document_date']!==$date
            || $originalAmount===null || ($amount!==null && $amount!==$originalAmount)) return $result;
        try {
            $record=Support::decode($store->read($original['raw_path'],$original['raw_sha256']))['fields']['record'];
        } catch (RuntimeException|\JsonException) {
            return $liveJob?array_replace($result,['state'=>'posted','amount'=>$originalAmount]):$result;
        }
        $reference=$record['Ref_Key'] ?? null;
        $party=$record['Контрагент_Key'] ?? $record['Контрагент'] ?? null;
        $currency=$record['ВалютаДокумента_Key'] ?? null;
        if (!$reference || $original['source_id']!=='invoices:'.$reference
            || ($record['Организация_Key'] ?? null)!==YakovlevImport::ORGANIZATION
            || ($record['Posted'] ?? null)!==true || ($record['DeletionMark'] ?? null)!==false
            || ($record['Number'] ?? null)!==$number || UpdEvidence::money((string)($record['СуммаДокумента'] ?? ''))!==$originalAmount
            || ($liveJob && (($job['data']['counterparty']['key'] ?? $party)!==$party
                || ($job['data']['currency']['key'] ?? $currency)!==$currency
                || ($job['data']['contract']['key'] ?? $record['ДоговорКонтрагента_Key'] ?? null)!==($record['ДоговорКонтрагента_Key'] ?? null)))) {
            return $result;
        }
        $result=array_replace($result,['state'=>'posted','amount'=>$originalAmount,'vat'=>self::invoiceVat($record,$originalAmount)]);
        if ($party && $currency) $result+=['reference'=>$reference,'party_ref'=>$party,'currency_ref'=>$currency,
            'raw_sha256'=>$original['raw_sha256'],'status'=>$original['status']];
        return $result;
    }

    private static function invoiceVat(array $record,string $amount): ?string
    {
        if (empty($record['Товары']) || !is_array($record['Товары']) || ($record['СуммаВключаетНДС'] ?? null) !== false) {
            return null;
        }
        $net = $vat = self::ZERO;
        foreach ($record['Товары'] as $line) {
            $lineNet = UpdEvidence::money((string)($line['Сумма'] ?? ''));
            $lineVat = UpdEvidence::money((string)($line['СуммаНДС'] ?? ''));
            if ($lineNet === null || $lineVat === null) return null;
            $net = bcadd($net,$lineNet,2);
            $vat = bcadd($vat,$lineVat,2);
        }
        return bcadd($net,$vat,2) === $amount ? $vat : null;
    }

    private static function bankCoverage(PDO $db): array
    {
        $query=$db->prepare("SELECT JSON_UNQUOTE(JSON_EXTRACT(coverage_json,'$.scope.from')) first_date,
                JSON_UNQUOTE(JSON_EXTRACT(coverage_json,'$.scope.to')) last_date,finished_at
            FROM integration_runs WHERE provider=? AND operation='yakovlev-load' AND status='success'
                AND JSON_UNQUOTE(JSON_EXTRACT(coverage_json,'$.scope.kind'))='yakovlev-bank'
            ORDER BY finished_at DESC");
        $query->execute([YakovlevImport::PROVIDER]);
        return $query->fetchAll();
    }

    private static function coveredThrough(array $coverage,string $issued,string $today): ?string
    {
        if ($issued > $today) return null;
        foreach ($coverage as $run) {
            if ($run['first_date'] && $run['first_date']<=$issued && $run['last_date']>=$today) return $run['finished_at'];
        }
        return null;
    }

}
