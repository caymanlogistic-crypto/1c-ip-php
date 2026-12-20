<?php
declare(strict_types=1);

namespace Modules\Rental;

use DateTimeImmutable;
use Modules\Integrations\{PrivateStore,Support,YakovlevImport};
use PDO;
use RuntimeException;

/** The latest complete 1C observation for each invoice issue date. */
final class OnecReportInvoices
{
    public function __construct(private PDO $db,private PrivateStore $store) {}

    public function current(string $today): array
    {
        $query=$this->db->prepare("SELECT coverage_json,finished_at FROM (
            SELECT coverage_json,finished_at,id,ROW_NUMBER() OVER (
                PARTITION BY JSON_UNQUOTE(JSON_EXTRACT(coverage_json,'$.scope.from')),
                    JSON_UNQUOTE(JSON_EXTRACT(coverage_json,'$.scope.to')) ORDER BY finished_at DESC,id DESC) seq
            FROM integration_runs WHERE provider=? AND operation='yakovlev-load' AND status='success'
                AND JSON_UNQUOTE(JSON_EXTRACT(coverage_json,'$.scope.kind'))='yakovlev-invoices'
        ) evidence WHERE seq=1 ORDER BY finished_at DESC,id DESC");
        $query->execute([YakovlevImport::PROVIDER]);
        $days=$documents=$windows=$seen=[];
        foreach ($query as $run) {
            $coverage=Support::decode($run['coverage_json']);
            $scope=$coverage['scope'];
            $from=$scope['from'] ?? '';
            $to=min($scope['to'] ?? '',$today);
            if (!self::validWindow($from,$to)) continue;
            $newDays=[];
            for ($day=new DateTimeImmutable($from);$day->format('Y-m-d')<=$to;$day=$day->modify('+1 day')) {
                $date=$day->format('Y-m-d');
                if (!isset($days[$date])) $newDays[$date]=true;
            }
            if (!$newDays) continue;
            if (empty($coverage['original_path'])) continue;
            // Registry::import validated the original before recording a successful run.
            $batch=Support::decodeValidatedSnapshot($this->store->read($coverage['original_path']));
            if (($batch['provider']??null)!==YakovlevImport::PROVIDER
                || Support::canonical($batch['scope']??null)!==Support::canonical($scope)
                || count($batch['documents']??[])!==(int)($coverage['records_imported']??-1)) {
                throw new RuntimeException('REPORT_INVOICE_SOURCE_INCOMPLETE');
            }
            foreach ($batch['documents'] as $entry) {
                $invoice=YakovlevImport::normalize($entry);
                if ($invoice['account_id']!=='invoices') throw new RuntimeException('REPORT_INVOICE_SOURCE_INCOMPLETE');
                if (!isset($newDays[$invoice['document_date']])) continue;
                $record=$entry['fields']['record'];
                $ref=$record['Ref_Key'];
                if (isset($seen[$ref])) continue;
                $seen[$ref]=true;
                if ($invoice['status']!=='Проведён') continue;
                $documents[$ref]=$invoice+['record'=>$record,'reference'=>$ref];
            }
            $days+=$newDays;
            $windows[]=['first_date'=>$from,'last_date'=>$to,'finished_at'=>$run['finished_at']];
        }
        $query=$this->db->prepare("SELECT DISTINCT document_date FROM external_documents
            WHERE provider=? AND account_id='invoices' AND status='Проведён' AND document_date<=?");
        $query->execute([YakovlevImport::PROVIDER,$today]);
        $uncovered=array_fill_keys(array_diff($query->fetchAll(PDO::FETCH_COLUMN),array_keys($days)),true);
        for ($date=new DateTimeImmutable(YakovlevImport::DEFAULT_FROM);$date->format('Y-m-d')<=$today;$date=$date->modify('+1 day')) {
            $day=$date->format('Y-m-d');
            if (!isset($days[$day])) $uncovered[$day]=true;
        }
        $coverage=$windows ? [
            'first_date'=>min(array_keys($days)),
            'last_date'=>max(array_keys($days)),
            'finished_at'=>$windows[0]['finished_at'],
            'windows'=>$windows,
        ] : null;
        return ['documents'=>$documents,'coverage'=>$coverage,'uncovered_days'=>count($uncovered)];
    }

    private static function validWindow(string $from,string $to): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to) || $from>$to) return false;
        return (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days<=366;
    }
}
