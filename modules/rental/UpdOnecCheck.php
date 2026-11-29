<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\Config;
use PDO;
use RuntimeException;

/** Compare only values attributed to the same rental contract and month. */
final class UpdOnecCheck
{
    public static function load(PDO $db,string $month): array
    {
        try {
            $report=(new MonthlyRentReconciliation($db,Config::store()))->capture([$month]);
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(),['PRIVATE_FILE_MISSING','PRIVATE_FILE_CORRUPT'],true)) throw $error;
            return [];
        }
        return self::index($report['months'][$month]);
    }

    public static function index(array $clients): array
    {
        $index=[];
        foreach ($clients as $client) {
            $contracts=[];
            foreach ($client['billed'] as $bill) $contracts[$bill['contract']][]=$bill;
            foreach ($contracts as $contract=>$bills) {
                $calculated=$client['planned'][$contract] ?? null;
                $billed=self::sum(array_column($bills,'amount'));
                $received=self::sum(array_column($bills,'paid_from_1c'));
                $invoiceIds=array_column($bills,'invoice_id');
                $allLinked=!in_array(null,$invoiceIds,true) && count(array_unique($invoiceIds))===count($bills);
                $bankConfirmed=count(array_filter($bills,static fn(array $bill): bool=>($bill['bank_confirmed'] ?? false)===true))===count($bills);
                $amounts=self::compare($calculated,$billed,$received);
                foreach ($bills as $bill) {
                    if ($bill['invoice_id']===null || isset($index[$bill['invoice_id']])) continue;
                    $index[$bill['invoice_id']]=$amounts+[
                        'all_linked'=>$allLinked,'bank_confirmed'=>$bankConfirmed,'count'=>count($bills),'bills'=>$bills,
                    ];
                }
            }
        }
        return $index;
    }

    public static function compare(?string $calculated,?string $billed,?string $received): array
    {
        $known=array_values(array_filter([$calculated,$billed,$received],static fn(?string $value): bool=>$value!==null));
        $mismatch=false;
        foreach ($known as $value) {
            if (bccomp($value,$known[0],2)!==0) $mismatch=true;
        }
        $matched=count($known)===3 && !$mismatch && bccomp($known[0],'0',2)>0;
        return compact('calculated','billed','received','mismatch','matched');
    }

    private static function sum(array $amounts): ?string
    {
        if (!$amounts || in_array(null,$amounts,true)) return null;
        return array_reduce($amounts,static fn(string $sum,string $value): string=>bcadd($sum,$value,2),'0.00');
    }
}
