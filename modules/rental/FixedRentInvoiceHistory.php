<?php
declare(strict_types=1);

namespace Modules\Rental;

use DomainException;
use Modules\Integrations\YakovlevImport;
use PDO;
use RuntimeException;

final class FixedRentInvoiceHistory
{
    /**
     * Older ERP cards can lack a 1C reference. Require a unique exact original and
     * dates that agree with the stored coverage, without inferring dates from a rate.
     */
    public static function matchesStoredCoverage(PDO $db,int $contractId,array $archive,?string $period=null): bool
    {
        $invoices=$db->prepare("SELECT * FROM invoices WHERE contract_id=? AND status<>'revoked' AND kind<>'Обеспечительный платёж'"
            .($db->inTransaction() ? ' FOR UPDATE' : ''));
        $invoices->execute([$contractId]);
        $rows=$invoices->fetchAll();
        if (!$rows) return false;
        $coverage=$db->prepare('SELECT start_date,end_date FROM invoice_coverage WHERE invoice_id=?');
        $used=[];
        foreach ($rows as $invoice) {
            $original=self::storedOriginal($invoice,$archive);
            $coverage->execute([$invoice['id']]);
            $intervals=[];
            foreach ($coverage as $row) $intervals[$row['start_date'].':'.$row['end_date']]=true;
            if ($original===null) {
                if ($period!==JanuaryRentBilling::PERIOD || !self::historicalSourceOutsidePeriod($invoice,$period,array_keys($intervals))) return false;
                $reference=Importer::decodeExact($invoice['source_json'])['sourceInvoiceRef'];
                if (isset($used[$reference]) || isset($archive[$reference])) return false;
                $used[$reference]=true;
                continue;
            }
            if (isset($used[$original['reference']])) return false;
            $expected=array_fill_keys($original['intervals'],true);
            if (!$expected || array_diff_key($intervals,$expected) || array_diff_key($expected,$intervals)) {
                // A verified, entirely historical original can supply missing legacy coverage.
                // An existing contradictory interval or a bill for the selected month remains a hold.
                if ($period!==JanuaryRentBilling::PERIOD || $intervals || !self::outsidePeriod($original,$period)) return false;
            }
            $used[$original['reference']]=true;
        }
        return true;
    }

    public static function storedOriginal(array $invoice,array $archive): ?array
    {
        $source=Importer::decodeExact($invoice['source_json']);
        $reference=$source['Ref_Key']??$source['sourceInvoiceRef']??null;
        $archiveId=$source['yakovlev_archive']['document_id']??null;
        $matches=array_filter($archive,static fn(array $original): bool=>
            $original['periods'] && array_key_exists($invoice['period'],$original['periods'])
            && MonthlyInvoiceArchive::matchesInvoice($original,$invoice)
            && ($reference===null || $reference===$original['reference'])
            && ($archiveId===null || $archiveId===$original['id']));
        return count($matches)===1 ? reset($matches) : null;
    }

    public static function outsidePeriod(array $original,string $period): bool
    {
        if (!$original['periods'] || !$original['intervals'] || isset($original['periods'][$period])) return false;
        [$first,$last]=InvoicePeriods::bounds($period);
        foreach ($original['intervals'] as $interval) {
            [$from,$to]=explode(':',$interval,2);
            if ($from<=$last && $to>=$first) return false;
        }
        return true;
    }

    /** A verified migration retained the original 1C line descriptions even when object coverage was unknown. */
    public static function historicalSourceOutsidePeriod(array $invoice,string $period,array $intervals=[]): bool
    {
        $source=Importer::decodeExact($invoice['source_json']);
        $proof=$source['verifiedSourceScope']??[];
        $original=$proof['authorInvoice']??[];
        $reference=$source['sourceInvoiceRef']??null;
        if (!is_string($reference) || !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D',$reference)
            || ($proof['sourceInvoiceRef']??null)!==$reference || empty($proof['sourceLineFacts']) || empty($proof['targetScopeMethod'])
            || (int)($original['id']??0)!==(int)$invoice['id'] || (int)($original['contract']??0)!==(int)$invoice['contract_id']
            || ($original['number']??null)!==$invoice['number']
            || ($original['issued']??null)!==$invoice['issued'] || !is_string($original['amount']??null)
            || bccomp($original['amount'],$invoice['amount'],2)!==0 || $invoice['period']>=$period) return false;
        $sourcePeriods=[];
        $sourceIntervals=[];
        try {
            foreach ($proof['sourceLineFacts'] as $line) {
                $text=(string)($line['description']??'');
                if (!PhysicalRentScope::describesObject($text)) return false;
                [$month,$from,$to]=YakovlevInvoiceCoverage::period($text,$invoice['issued']);
                if ($month>=$period) return false;
                $sourcePeriods[$month]=true;
                $sourceIntervals[$from.':'.$to]=true;
            }
        } catch (DomainException) {
            return false;
        }
        return isset($sourcePeriods[$invoice['period']]) && (!$intervals || !array_diff($intervals,array_keys($sourceIntervals)))
            && self::outsidePeriod(['periods'=>$sourcePeriods,'intervals'=>array_keys($sourceIntervals)],$period);
    }

    public static function assertArchiveAvailable(array $archive,array $months): void
    {
        $selected=array_fill_keys($months,true);
        foreach ($archive as $invoice) {
            if ($invoice['periods']===null)
                throw new RuntimeException('В 1С не определён месяц аренды по счёту '.$invoice['number'].'.',409);
            if (array_intersect_key($invoice['periods'],$selected))
                throw new RuntimeException('В 1С уже есть счёт '.$invoice['number'].' за выбранный период.',409);
        }
    }

    /** Read 1C again at confirmation, including invoices which have not reached the archive. */
    public static function assertCurrent(PDO $db,array $contract,array $months,?string $ownKey=null): void
    {
        self::assertCurrentBatch($db,[['contract'=>$contract,'months'=>$months]],$ownKey);
    }

    public static function assertCurrentBatch(PDO $db,array $plan,?string $ownKey=null): void
    {
        $release=new RentInvoiceRelease($db);
        foreach ($plan as $row) {
            FirstRentInOnec::assertNoPending($db,(int)$row['contract']['id'],$row['months'],$ownKey);
            if (!in_array(JanuaryRentBilling::PERIOD,$row['months'],true)) continue;
            $job=$release->job((int)$row['contract']['id']);
            if ($job && $job['state']!=='rolled_back' && $job['key']!==$ownKey) {
                throw new RuntimeException('По договору уже есть операция выпуска январского счёта.',409);
            }
        }
        if (getenv('APP_STAND')!=='ui') return;
        $bindings=InvoiceContractAssignment::contractBindings($db);
        $party=$db->prepare('SELECT source_json FROM parties WHERE id=?');
        $selected=[];
        foreach ($plan as $row) {
            $contract=$row['contract'];
            if (!PhysicalRentScope::contract($contract)) continue;
            $id=(int)$contract['id'];
            $refs=array_filter($bindings,static fn(array $ids): bool=>in_array($id,array_map('intval',$ids),true));
            if (!$refs && empty(Importer::decodeExact($contract['source_json'])['imported'])) continue;
            $party->execute([$contract['party_id']]);
            $partyRef=InvoiceContractAssignment::partyRef(['party_source'=>$party->fetchColumn() ?: '{}']);
            if (!$partyRef || !$refs)
                throw new RuntimeException('Не подтверждена связь договора № '.$contract['number'].' или арендатора с 1С.',409);
            foreach ($refs as $ref=>$ids) {
                if (count($ids)!==1) throw new RuntimeException('Один договор 1С связан с несколькими карточками ERP.',409);
                $selected[$ref]=['party'=>$partyRef,'months'=>$row['months'],'number'=>$contract['number']];
            }
        }
        foreach (array_chunk($selected,20,true) as $chunk) {
            try {
                $records=YakovlevImport::contractInvoices(array_keys($chunk));
            } catch (RuntimeException|\InvalidArgumentException $error) {
                throw new RuntimeException('Не удалось проверить счета в 1С. Повторите сверку позже.',409,$error);
            }
            $byContract=[];
            foreach ($records as $record) {
                $ref=$record['fields']['record']['ДоговорКонтрагента_Key']??'';
                if (!isset($chunk[$ref])) throw new RuntimeException('1С вернула счёт вне выбранных договоров.',409);
                if ($ownKey!==null && ($record['fields']['record']['Ref_Key'] ?? null)===$ownKey) continue;
                $byContract[$ref][]=$record;
            }
            foreach ($chunk as $ref=>$item) {
                try {
                    self::assertAvailableInRecords($byContract[$ref]??[],$ref,$item['party'],$item['months']);
                } catch (RuntimeException $error) {
                    throw new RuntimeException('Договор № '.$item['number'].'. '.$error->getMessage(),409,$error);
                }
            }
        }
    }

    public static function assertAvailableInRecords(array $rows,string $contractRef,string $partyRef,array $months): void
    {
        $archive=[];
        foreach ($rows as $row) {
            $invoice=YakovlevImport::normalize($row);
            $record=$row['fields']['record'];
            if (($record['ДоговорКонтрагента_Key']??null)!==$contractRef
                || ($record['Контрагент_Key']??$record['Контрагент']??null)!==$partyRef) {
                throw new RuntimeException('1С вернула счёт с другой связью договора или арендатора.',409);
            }
            if ($record['DeletionMark']) continue;
            $lines=PhysicalRentScope::lines($record);
            if (!$lines) continue;
            try {
                $periods=MonthlyRentReconciliation::sourceMonths($record,$invoice['amount'],$invoice['document_date'],$lines);
            } catch (DomainException) {
                $periods=null;
            }
            $archive[]=['periods'=>$periods,'number'=>$invoice['number']];
        }
        self::assertArchiveAvailable($archive,$months);
    }
}
