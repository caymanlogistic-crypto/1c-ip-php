<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config, PrivateStore, Support, YakovlevImport};
use PDO;
use RuntimeException;

final class VariableExpenseReport
{
    private const ZERO = '0.00';

    public static function read(PDO $db,array $registry,array $batch,string $today): array
    {
        $store=Config::store();
        $rows=$targets=$duplicates=[];
        $totals=array_fill_keys(['reimbursable','to_bill','posted','paid','balance'],self::ZERO);
        $known=array_fill_keys(array_keys($totals),0);
        $incomplete=array_fill_keys(['suppliers','reimbursable','to_bill','posted','paid','balance'],0);
        $providers=self::supplierTotals($registry['rooms']);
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

        $coverage=self::bankCoverage($db);
        $review=$settled=[];
        $targets=array_diff_key($targets,$duplicates);
        if ($targets) {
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

    private static function supplierTotals(array $rooms): array
    {
        $totals=[];
        foreach ($rooms as $room) foreach ($room['sources'] as $provider=>$source) {
            $totals[$provider]??=['received'=>0,'expected'=>0,'missing'=>0,'payable_missing'=>0,
                'charged'=>self::ZERO,'adjustment'=>self::ZERO,'net'=>self::ZERO,'payable'=>self::ZERO];
            $row=&$totals[$provider];
            $row['expected']++;
            $row['received']+=(int)$source['received'];
            if ($source['amount']===null) $row['missing']++;
            else {
                $adjustment=$source['adjustment'] ?? self::ZERO;
                $row['charged']=bcadd($row['charged'],$source['amount'],2);
                $row['adjustment']=bcadd($row['adjustment'],$adjustment,2);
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
        $result=array_replace($result,['state'=>'posted','amount'=>$originalAmount]);
        if ($party && $currency) $result+=['reference'=>$reference,'party_ref'=>$party,'currency_ref'=>$currency,
            'raw_sha256'=>$original['raw_sha256'],'status'=>$original['status']];
        return $result;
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
        foreach ($coverage as $run) {
            if ($run['first_date'] && $run['first_date']<=$issued && $run['last_date']>=$today) return $run['finished_at'];
        }
        return null;
    }

}
