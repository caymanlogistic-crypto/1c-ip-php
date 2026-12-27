<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;
use RuntimeException;

/** One approved charge for a specific service month. It does not create a second occupancy interval. */
final class RentSupplement
{
    public static function approve(PDO $db,array $lease,array $document,array $input): array
    {
        UpdAmountDecision::requireAccess();
        if (PHP_SAPI!=='cli') throw new RuntimeException('Подтвердите доплату в учётной команде.',403);
        $month=UpdRegister::month($input['month'] ?? null);
        $assignments=InvoiceContractAssignment::index($db);
        $contractId=(int)$lease['id'];
        $invoiceId=(int)($input['base_invoice_id'] ?? 0);
        $invoice=Service::get($db,'invoices',$invoiceId);
        $originals=array_column((new MonthlyInvoiceArchive($db,\Modules\Integrations\Config::store()))->rows(),null,'id');
        $extra=$originals[$document['id']] ?? [];
        $base=$originals[$input['base_document_id'] ?? ''] ?? [];
        $bindings=InvoiceContractAssignment::contractBindings($db);
        [$first,$last]=InvoicePeriods::bounds($month);
        $from=$input['from'] ?? '';
        $amount=UpdEvidence::money($input['amount'] ?? null);
        $rent=UpdEvidence::money($input['base_amount'] ?? null);
        $agreement=$input['agreement'] ?? '';
        if (!$base || !$extra || $base['reference']===$extra['reference']
            || !is_string($agreement) || $agreement==='' || !str_contains($extra['name'],$agreement)
            || $invoice['status']!=='active' || (int)$invoice['contract_id']!==$contractId
            || $invoice['kind']!=='Аренда' || !MonthlyInvoiceArchive::matchesInvoice($base,$invoice)
            || $base['periods']!==[$month=>$rent] || $base['intervals']!==[$first.':'.$last]
            || $extra['periods']!==[$month=>$amount] || $extra['intervals']!==[$from.':'.$last]
            || $from<$first || $from>$last || !$amount || bccomp($amount,'0',2)<=0
            || !preg_match('/\bдоплата\b.*\bДС\s*№\s*\d+/iu',$extra['name'])
            || !$base['contract_ref'] || $base['contract_ref']!==$extra['contract_ref']
            || !$base['party_ref'] || $base['party_ref']!==$extra['party_ref']
            || !$base['currency_ref'] || $base['currency_ref']!==$extra['currency_ref']
            || array_map('intval',$bindings[$base['contract_ref']] ?? [])!==[$contractId]
            || array_column(InvoiceContractAssignment::invoiceMatches($db,$base['reference'],true),'id')!==[$invoiceId]) {
            throw new RuntimeException('Сверьте договор, основной счёт и период доплаты по ДС.',409);
        }
        foreach ([$base,$extra] as $bill) {
            if ($bill['status']!=='Проведён' || !$bill['explicit_rental']
                || bccomp($bill['amount'],$bill['periods'][$month],2)!==0
                || InvoiceContractAssignment::contractId($bill,$assignments[$bill['id']] ?? null)!==$contractId) {
                throw new RuntimeException('Подтвердите привязку обоих оригиналов аренды к договору.',409);
            }
        }
        $fact=['month'=>$month,'from'=>$from,'through'=>$last,'agreement'=>$agreement,'amount'=>$amount,
            'base_amount'=>$rent,'invoice_id'=>$invoiceId,'base_ref'=>$base['reference'],'base_hash'=>$base['raw_sha256'],
            'archive_hash'=>$extra['raw_sha256'],'reference'=>$extra['reference'],'number'=>$extra['number'],'issued'=>$extra['document_date']];
        $existing=self::find($assignments,$contractId,$month);
        if ($existing && Importer::canonicalJson($existing)!==Importer::canonicalJson($fact)) throw new RuntimeException('За этот месяц уже учтена другая доплата.',409);
        return $fact;
    }

    public static function find(array $assignments,int $contractId,string $month): ?array
    {
        $found=null;
        foreach ($assignments as $assignment) {
            $fact=$assignment['rent_supplement'] ?? null;
            if (!$fact || (int)$assignment['contract_id']!==$contractId || $fact['month']!==$month) continue;
            if ($found) throw new RuntimeException('Проверьте повторное начисление по ДС.',409);
            $found=$fact;
        }
        return $found;
    }

    public static function charge(string $base,?array $supplement): string
    {
        if (!$supplement) return $base;
        if ($base!==$supplement['base_amount']) {
            throw new RuntimeException('Условия основной аренды изменились. Сверьте доплату по ДС.',409);
        }
        return bcadd($base,$supplement['amount'],2);
    }
}
