<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config,Support,YakovlevImport};
use PDO;
use RuntimeException;

/** Compare only values attributed to the same rental contract and month. */
final class UpdOnecCheck
{
    public static function load(PDO $db,string $month): array
    {
        try {
            $report=(new MonthlyRentReconciliation($db,Config::store()))->capture([$month],forUpd:true);
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(),['PRIVATE_FILE_MISSING','PRIVATE_FILE_CORRUPT'],true)) throw $error;
            return [];
        }
        $clients=$report['months'][$month];
        return self::index($clients,self::partyTypes($db,$clients));
    }

    private static function partyTypes(PDO $db,array $clients): array
    {
        $keys=[];
        foreach ($clients as $client) foreach ($client['billed'] as $bill) {
            if ($bill['invoice_id']!==null && !empty($bill['party_ref'])) $keys['parties:'.$bill['party_ref']]=true;
        }
        if (!$keys) return [];
        $query=$db->prepare("SELECT source_id,raw_path,raw_sha256 FROM external_documents WHERE provider=? AND account_id='parties'
            AND source_id IN (".implode(',',array_fill(0,count($keys),'?')).')');
        $query->execute([YakovlevImport::PROVIDER,...array_keys($keys)]);
        $store=Config::store();
        $types=[];
        foreach ($query as $party) {
            try {
                $record=Support::decode($store->read($party['raw_path'],$party['raw_sha256']))['fields']['record'] ?? [];
            } catch (RuntimeException $error) {
                if (!in_array($error->getMessage(),['PRIVATE_FILE_MISSING','PRIVATE_FILE_CORRUPT'],true)) throw $error;
                continue;
            }
            if (!is_string($record['Ref_Key'] ?? null) || $party['source_id']!=='parties:'.$record['Ref_Key']
                || !empty($record['DeletionMark'])) continue;
            $type=match ($record['ЮридическоеФизическоеЛицо'] ?? null) {
                'ЮридическоеЛицо'=>'company',
                'ФизическоеЛицо'=>match ($record['ИндивидуальныйПредприниматель'] ?? null) {
                    true=>'entrepreneur',false=>'person',default=>null,
                },
                default=>null,
            };
            if ($type!==null) $types[$record['Ref_Key']]=$type;
        }
        return $types;
    }

    public static function index(array $clients,array $partyTypes=[]): array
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
                $expectedSupplement=(bool)array_filter(array_column($bills,'approved_supplement'));
                // A verified addendum links to the contract, without duplicating rent coverage on the base invoice.
                if (count($bills)===2 && $bankConfirmed && $calculated!==null && $billed===$received) {
                    $base=array_values(array_filter($bills,static fn(array $bill): bool=>$bill['invoice_id']!==null));
                    $extra=array_values(array_filter($bills,static fn(array $bill): bool=>!empty($bill['assigned_supplement'])));
                    if (count($base)===1 && count($extra)===1 && $extra[0]['invoice_id']===null
                        && $base[0]['amount']!==null && bccomp($extra[0]['amount'],'0',2)>0
                        && !empty($base[0]['contract_ref']) && $base[0]['contract_ref']===$extra[0]['contract_ref']
                        && !empty($base[0]['party_ref']) && $base[0]['party_ref']===$extra[0]['party_ref']) {
                        $charge=$extra[0]['approved_supplement'] ?? null;
                        if ($charge && $charge===($base[0]['approved_supplement'] ?? null)
                            && $charge['invoice_id']===(int)$base[0]['invoice_id'] && $charge['base_ref']===$base[0]['reference']
                            && $charge['base_hash']===$base[0]['archive_hash'] && $charge['archive_hash']===$extra[0]['archive_hash']
                            && $charge['reference']===$extra[0]['reference']
                            && $charge['amount']===$extra[0]['amount'] && $charge['base_amount']===$base[0]['amount']
                            && $calculated===RentSupplement::charge($charge['base_amount'],$charge)) {
                            $amounts['rent_supplement']=$charge;
                            $allLinked=true;
                        } elseif ($base[0]['amount']===$calculated) {
                            $amounts['supplement']=$extra[0]['amount'];
                        }
                    }
                }
                if ($expectedSupplement && !isset($amounts['rent_supplement'])) {
                    // A missing second original or a changed bank split may never fall back to the base invoice alone.
                    $allLinked=false;
                    $amounts['supplement_pending']=true;
                }
                $evidenceBills=array_map(static function(array $bill): array {
                    unset($bill['approved_supplement'],$bill['archive_hash'],$bill['party_ref'],$bill['contract_ref'],$bill['assigned_supplement'],$bill['payment_purpose_issue']);
                    return $bill;
                },$bills);
                foreach ($bills as $bill) {
                    if ($bill['invoice_id']===null || isset($index[$bill['invoice_id']])) continue;
                    $index[$bill['invoice_id']]=$amounts+[
                        'all_linked'=>$allLinked,'bank_confirmed'=>$bankConfirmed,'count'=>count($bills),'bills'=>$evidenceBills,
                        'party_type'=>$partyTypes[$bill['party_ref'] ?? ''] ?? null,
                    ];
                    if (!empty($bill['payment_purpose_issue'])) $index[$bill['invoice_id']]['payment_purpose_issue']=true;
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
