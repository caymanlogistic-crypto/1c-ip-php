<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{BillableTerms,InvoiceScope};
use DomainException;
use Modules\Integrations\{Config,Support,YakovlevImport};
use PDO;
use RuntimeException;

/** Read-only attribution of a contract discrepancy to confirmed invoice coverage and source lines. */
final class UpdInvoiceDifference
{
    public static function breakdown(PDO $db,int $contractId,string $month,array $check): array
    {
        if (empty($check['all_linked']) || $check['calculated']===null) return [];
        [$first,$last]=InvoicePeriods::bounds($month);
        $totals=$coverageByInvoice=$covered=[];
        $sum='0.00';
        $recordedCoverage=$db->prepare('SELECT 1 FROM invoice_coverage WHERE invoice_id=? AND start_date<=? AND end_date>=? LIMIT 1');
        try {
            $contract=Access::contract($contractId);
            $terms=array_reverse(PhysicalRentScope::terms(BillableTerms::forContract($db,$contractId)));
            foreach ($check['bills'] as $bill) {
                $id=(int)$bill['invoice_id'];
                $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? null;
                if (!$invoice || (int)$invoice['contract_id']!==$contractId || $bill['amount']===null) return [];
                if (InvoiceScope::metadata($db,$id)===null && !str_starts_with($invoice['coverage_key'] ?? '','billable-monthly:')) {
                    $recordedCoverage->execute([$id,$last,$first]);
                    if (!$recordedCoverage->fetchColumn()) return [];
                }
                $coverage=[];
                foreach (MonthlyBilling::coverage($db,$contract,$invoice) as $segment) {
                    $from=max($first,$segment['start_date']);
                    $to=min($last,$segment['end_date']);
                    if ($from>$to) continue;
                    $target=$segment['target_key'] ?? 'object:'.$segment['object_id'];
                    foreach ($covered[$target] ?? [] as [$start,$end]) {
                        if ($from<=$end && $to>=$start) return [];
                    }
                    $covered[$target][]=[$from,$to];
                    $coverage[]=array_replace($segment,['start_date'=>$from,'end_date'=>$to]);
                }
                if (!$coverage || ($amount=InvoiceCalculation::expected($coverage,$terms))===null) return [];
                $coverageByInvoice[$id]=$coverage;
                $totals[$id]=['expected'=>$amount,'difference'=>bcsub($amount,$bill['amount'],2),'periods'=>[]];
                $sum=bcadd($sum,$amount,2);
            }
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            return [];
        }
        if (bccomp($sum,$check['calculated'],2)!==0) return [];
        foreach ($check['bills'] as $bill) {
            $id=(int)$bill['invoice_id'];
            if ($totals[$id]['difference']!=='0.00') {
                $totals[$id]['periods']=self::periods($db,$month,$bill,$coverageByInvoice[$id],$terms,$totals[$id]['expected']);
            }
        }
        return $totals;
    }

    private static function periods(PDO $db,string $month,array $bill,array $coverage,array $terms,string $expected): array
    {
        if (count(array_unique(array_column($coverage,'object_id')))!==1 || empty($bill['reference'])) return [];
        $query=$db->prepare("SELECT document_date,raw_path,raw_sha256 FROM external_documents
            WHERE provider=? AND account_id='invoices' AND source_id=? AND number=?");
        $query->execute([YakovlevImport::PROVIDER,'invoices:'.$bill['reference'],$bill['number']]);
        $source=$query->fetch();
        if (!$source) return [];
        try {
            $record=Support::decode(Config::store()->read($source['raw_path'],$source['raw_sha256']))['fields']['record'] ?? [];
            $included=$record['СуммаВключаетНДС'] ?? null;
            if (!is_bool($included) || ($record['Ref_Key'] ?? null)!==$bill['reference']) return [];

            $actualByRange=[];
            $actualTotal='0.00';
            foreach (PhysicalRentScope::lines($record) as $line) {
                [$period,$from,$to]=YakovlevInvoiceCoverage::period(trim((string)$line['Содержание']),$source['document_date']);
                if ($period!==$month) continue;
                $range=$from.':'.$to;
                if (isset($actualByRange[$range])) return [];
                $amount=YakovlevRentalSync::cents($line['Сумма'] ?? null,true);
                if (!$included) $amount=bcadd($amount,YakovlevRentalSync::cents($line['СуммаНДС'] ?? null,true),2);
                $actualByRange[$range]=$amount;
                $actualTotal=bcadd($actualTotal,$amount,2);
            }
            if (bccomp($actualTotal,$bill['amount'],2)!==0) return [];

            $result=[];
            $expectedTotal='0.00';
            foreach ($coverage as $segment) {
                $from=$segment['start_date'];
                $to=$segment['end_date'];
                $range=$from.':'.$to;
                if (!isset($actualByRange[$range]) || ($erp=InvoiceCalculation::expected([$segment],$terms))===null) return [];
                $onec=$actualByRange[$range];
                unset($actualByRange[$range]);
                $expectedTotal=bcadd($expectedTotal,$erp,2);
                $result[]=compact('from','to','erp','onec')+['difference'=>bcsub($erp,$onec,2)];
            }
            if (!$actualByRange && bccomp($expectedTotal,$expected,2)===0) return $result;
        } catch (DomainException | RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
        }
        return [];
    }
}
