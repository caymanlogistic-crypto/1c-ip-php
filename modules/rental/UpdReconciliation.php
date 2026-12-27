<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;
use RuntimeException;

final class UpdReconciliation
{
    public static function amounts(PDO $db,array $invoice,array $row,string $month,array &$cache): array
    {
        $rent=($row['kind'] ?? null)==='rent' || in_array($invoice['kind'],['Аренда','Первый период'],true);
        if (!$rent) {
            return ['charge'=>isset($row['service_charge']) ? $row['amount'] : null,
                'invoice_month'=>null,'mismatch'=>false,'note'=>null];
        }

        $contractId=(int)$invoice['contract_id'];
        $cache['contract_assignments'] ??= InvoiceContractAssignment::index($db);
        $contract=$cache[$month][$contractId] ??= self::contractMonth($db,$contractId,$month,$cache['contract_assignments']);
        $charge=$contract['charge'];
        $invoiceMonth=$contract['invoices'][(int)$invoice['id']] ?? self::monthAmount($invoice,$month);
        if ($invoiceMonth!==null && ($contract['supplement']['invoice_id'] ?? null)===(int)$invoice['id']) {
            $chargeDetails=$contract['supplement'];
            $invoiceMonth=RentSupplement::charge($invoiceMonth,$chargeDetails);
        }
        $result=['charge'=>$charge,'invoice_month'=>$invoiceMonth,'mismatch'=>false,'note'=>null];
        if (isset($chargeDetails)) $result['supplement']=$chargeDetails;
        if ($charge===null) {
            $result['note']=$contract['question'] ?? 'Нет подтверждённого расчёта аренды за месяц.';
        } elseif ($invoiceMonth===null) {
            $result['note']='Нет подтверждённой суммы строк счёта за месяц.';
        } elseif ($contract['total']===null) {
            $result['note']='Нужны подтверждённые суммы всех действующих счетов по договору за этот месяц.';
        } elseif (bccomp($charge,$contract['total'],2)!==0) {
            $result['mismatch']=true;
            $result['note']='Расчёт по договору расходится с суммой действующих счетов за месяц.';
        }
        return $result;
    }

    private static function contractMonth(PDO $db,int $contractId,string $month,array $assignments): array
    {
        $charge=null;
        $question=null;
        try {
            $charge=MonthlyRentReconciliation::contractAmount($db,Access::contract($contractId),$month,$supplement,$assignments);
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            $question=$error->getMessage();
        }
        $statement=$db->prepare("SELECT i.* FROM invoices i WHERE i.contract_id=? AND i.status='active'
            AND i.kind IN ('Аренда','Первый период') AND ".InvoicePeriods::rentalPredicate().' ORDER BY i.id');
        $statement->execute([$contractId,...InvoicePeriods::rentalParameters($month)]);
        $invoices=[];
        foreach ($statement as $invoice) $invoices[(int)$invoice['id']]=self::monthAmount($invoice,$month);
        $total=$invoices && !in_array(null,$invoices,true)
            ? array_reduce($invoices,static fn(string $sum,string $amount): string=>bcadd($sum,$amount,2),'0.00')
            : null;
        if ($total!==null && isset($supplement) && isset($invoices[$supplement['invoice_id']])) {
            $total=bcadd($total,$supplement['amount'],2);
        }
        return compact('charge','question','invoices','total')+['supplement'=>$supplement ?? null];
    }

    private static function monthAmount(array $invoice,string $month): ?string
    {
        $lines=array_filter(InvoiceReport::evidence($invoice)['lines'] ?? [],
            static fn(array $line): bool=>$line['period']===$month);
        return $lines ? array_reduce($lines,static fn(string $sum,array $line): string=>bcadd($sum,$line['gross'],2),'0.00') : null;
    }

    public static function payments(PDO $db,array $invoice): array
    {
        $statement=$db->prepare('SELECT p.id,p.version,p.party_id,p.payment_date,p.amount AS received,a.amount AS allocated,
            (SELECT SUM(other.amount) FROM payment_allocations other WHERE other.payment_id=p.id) AS total_allocated
            FROM payment_allocations a JOIN payments p ON p.id=a.payment_id WHERE a.invoice_id=? ORDER BY p.id');
        $statement->execute([$invoice['id']]);
        $entries=$statement->fetchAll();
        return self::verifyPayments($invoice,$entries);
    }

    private static function verifyPayments(array $invoice,array $entries): array
    {
        $allocated='0.00';
        $invalid=false;
        foreach ($entries as $entry) {
            $allocated=bcadd($allocated,$entry['allocated'],2);
            if ((int)$entry['party_id']!==(int)$invoice['party_id'] || !$entry['payment_date']
                || bccomp($entry['allocated'],'0',2)<=0 || bccomp($entry['total_allocated'],$entry['received'],2)>0) {
                $invalid=true;
            }
        }
        $paid=UpdEvidence::money($invoice['paid']);
        $amount=UpdEvidence::money($invoice['amount']);
        $result=['allocated_paid'=>$allocated,'payment_allocations'=>$entries];
        if ($invalid || $paid===null || $amount===null || bccomp($allocated,$paid,2)!==0 || bccomp($allocated,$amount,2)>0) {
            $result['payment_question']='Сверьте зачтённую оплату со счётом и распределением банковских поступлений.';
        }
        return $result;
    }
}
