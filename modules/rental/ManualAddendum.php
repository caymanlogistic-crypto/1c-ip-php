<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\Config;
use PDO;
use RuntimeException;

final class ManualAddendum
{
    public const SAVE = 'document.manual-addendum';
    private const MODE = 'manual-existing-addendum';

    public static function isManual(array $document): bool
    {
        return (Importer::decodeExact($document['source_json'])['entryMode'] ?? '')===self::MODE;
    }

    public static function source(array $document,string $reason): array
    {
        $source = Importer::decodeExact($document['source_json']);
        $source['entryMode'] = self::MODE;
        if ($reason!=='') $source['manual_review'] = $reason;
        else unset($source['manual_review']);
        return $source;
    }

    public static function stage(array $document): string
    {
        if (!self::isManual($document)) return Controller::status($document['status']);
        return match ($document['status']) {
            'applied'=>'Внесено вручную',
            'draft'=>'Ручная сверка',
            default=>Controller::status($document['status']),
        };
    }

    public static function reason(array $document): string
    {
        return (string)(Importer::decodeExact($document['source_json'])['manual_review'] ?? '');
    }

    public static function appliedSql(string $alias): string
    {
        return "($alias.status='signed' OR ($alias.status='applied' AND
            JSON_UNQUOTE(JSON_EXTRACT($alias.source_json,'$.entryMode'))='".self::MODE."')) AND $alias.applied=1";
    }

    public static function review(PDO $db,array $contract,string $effective,string $number,array $terms): string
    {
        if ($effective>date('Y-m-d')) return 'Новые условия ещё не вступили в силу.';
        if ($terms['start']>$effective || $terms['end']<date('Y-m-d')) {
            return 'Срок по новым условиям не охватывает дату вступления или уже закончился. Проверьте даты.';
        }
        if ($effective<$contract['start_date']) return 'Дата новых условий раньше начала текущего срока. Проверьте последовательность допсоглашений.';
        if (!empty($terms['part_rows']) || \App\BillingParts::terms($db,'contract',(int)$contract['id'])) {
            return 'Договор содержит расчётные части. Проверьте их отдельно перед обновлением условий.';
        }

        $query = $db->prepare("SELECT number,effective_date FROM rental_documents WHERE contract_id=? AND applied=1");
        $query->execute([$contract['id']]);
        foreach ($query as $row) {
            if (AddendumNumber::token($row['number'])===AddendumNumber::token($number)) {
                throw new RuntimeException('ДС с этим номером уже внесено в договор.',409);
            }
            if ($row['effective_date']>=$effective) {
                return 'По договору уже внесены условия на эту дату или позже. Проверьте историю перед обновлением.';
            }
        }
        $query = $db->prepare('SELECT 1 FROM contract_terms WHERE contract_id=? AND effective_date>? LIMIT 1');
        $query->execute([$contract['id'],$effective]);
        if ($query->fetchColumn()) return 'В договоре уже есть более поздние условия. Проверьте историю перед обновлением.';

        $lastDay = max($contract['end_date'] ?? $terms['end'],$terms['end']);
        try {
            $invoice = self::issuedInvoice($db,$contract,$effective,$lastDay);
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            return 'Проверка архивных счетов недоступна. Перед обновлением условий нужна ручная сверка.';
        }
        return $invoice===null ? '' : 'За затронутый период есть выставленный счёт №'.$invoice.'. Перед обновлением условий нужна ручная сверка.';
    }

    private static function issuedInvoice(PDO $db,array $contract,string $firstDay,string $lastDay): ?string
    {
        $firstMonth = substr($firstDay,0,7);
        $lastMonth = substr($lastDay,0,7);
        $query = $db->prepare("SELECT i.number,i.period,
            EXISTS(SELECT 1 FROM invoice_coverage ic WHERE ic.invoice_id=i.id) coverage_known,
            EXISTS(SELECT 1 FROM invoice_coverage ic WHERE ic.invoice_id=i.id
                AND ic.start_date<=? AND ic.end_date>=?) intersects
            FROM invoices i WHERE i.contract_id=? AND i.status<>'revoked'
                AND (i.issued IS NOT NULL OR i.sent=1) AND COALESCE(i.kind,'')<>'Обеспечительный платёж'
            ORDER BY i.issued DESC,i.id DESC");
        $query->execute([$lastDay,$firstDay,$contract['id']]);
        foreach ($query as $invoice) {
            $month = InvoicePeriods::month($invoice['period']);
            if ($invoice['intersects'] || (!$invoice['coverage_known'] && ($month==='' || ($month>=$firstMonth && $month<=$lastMonth)))) {
                return $invoice['number'];
            }
        }

        $bindings = $db->query("SELECT source_id,entity_id FROM rental_source_bindings WHERE entity_type='contract'
            AND collection='Catalog_ДоговорыКонтрагентов' AND relation_kind='rental_contract'")
            ->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);
        $party = $db->prepare('SELECT source_json party_source FROM parties WHERE id=?');
        $party->execute([$contract['party_id']]);
        $partyRef = InvoiceContractAssignment::partyRef($party->fetch() ?: [])
            ?? Importer::decodeExact($contract['source_json'])['sourceLegalMapping']['party1CRef_Key'] ?? null;
        $assignments = InvoiceContractAssignment::index($db);
        foreach ((new MonthlyInvoiceArchive($db,Config::store()))->rows() as $invoice) {
            if ($invoice['status']!=='Проведён' || $invoice['periods']===[]) continue;
            $assigned = InvoiceContractAssignment::contractId($invoice,$assignments[$invoice['id']] ?? null);
            $ids = $assigned ? [$assigned] : ($bindings[$invoice['contract_ref'] ?? ''] ?? []);
            if (!in_array((int)$contract['id'],array_map('intval',$ids),true)
                && ($ids || !$partyRef || $invoice['party_ref']!==$partyRef)) continue;
            if ($invoice['periods']===null) return $invoice['number'];
            foreach (array_keys($invoice['periods']) as $month) {
                if ($month>=$firstMonth && $month<=$lastMonth) return $invoice['number'];
            }
        }
        return null;
    }
}
