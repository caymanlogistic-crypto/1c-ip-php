<?php
declare(strict_types=1);

namespace Modules\Rental;

use DomainException;
use Modules\Integrations\{PrivateStore,Support,YakovlevImport};
use PDO;

/** Evidence of bank payments and posted advances used in the reconciliation. */
final class MonthlyBankEvidence
{
    public const THIRD_PARTY = 'rental_yakovlev_confirmed_third_party';
    public const RENT_CREDIT = 'rental_yakovlev_confirmed_rent_credit';

    public function __construct(private PDO $db,private PrivateStore $store) {}

    public function fullyPaid(array $targets,array $invoices,string $through,?array &$purposeIssues=null): array
    {
        return $this->settled($targets,$invoices,$through,wholeOnly:true,purposeIssues:$purposeIssues);
    }

    public function settled(array $targets,array $invoices,string $through,bool $wholeOnly=false,?array &$purposeIssues=null,
        ?string $since=null,?array &$review=null): array
    {
        if (!$targets) return [];
        $paid=[];
        $unreadable=false;
        foreach ($this->records('bank_in',$through,$since,$unreadable) as [$header,$record]) {
            $links=array_column($record['lines'],'СчетНаОплату_Key');
            $related=array_intersect_key($targets,array_fill_keys(array_filter($links,'is_string'),true));
            if ($review!==null) {
                foreach ($targets as $ref=>$target) {
                    if (isset($related[$ref])) continue;
                    if (preg_match('/^АЯИП-(\d{6})$/u',$target['number'],$number)
                        && in_array((int)$number[1],$record['mentioned'],true)) $review[$ref]=true;
                }
            }
            if (!$related) continue;
            if ($since!==null) {
                foreach (array_diff($links,array_keys($invoices)) as $otherRef) {
                    if (is_string($otherRef) && ($original=$this->invoiceForPurpose($otherRef))) {
                        $invoices[$otherRef]=$original;
                    }
                }
            }
            try {
                $conflict=[];
                $links=self::payment($header['amount'],$record,$invoices,$conflict);
                $choice=$this->purposeChoice($header,$record,$invoices,$conflict);
                if (!empty($choice['confirmed'])) {
                    $links=[$choice['invoice_ref']=>$choice['amount']];
                } elseif ($purposeIssues!==null && !empty($conflict['links'])) {
                    $purposeIssues+=array_fill_keys(array_keys(array_intersect_key($conflict['links'],$targets)),true);
                }
                if ($review!==null) $review+=array_fill_keys(array_keys(array_diff_key($related,$links)),true);
                foreach (array_intersect_key($links,$targets) as $ref=>$amount) {
                    $paid[$ref]=bcadd($paid[$ref] ?? '0.00',$amount,2);
                }
            } catch (DomainException) {
                if ($review!==null) $review+=array_fill_keys(array_keys($related),true);
                continue;
            }
        }

        foreach ($paid as $ref=>$amount) {
            $comparison=bccomp($amount,$targets[$ref]['amount'],2);
            if ($wholeOnly ? $comparison!==0 : $comparison>0) {
                if ($review!==null) $review[$ref]=true;
                unset($paid[$ref]);
            }
        }
        $thirdParty=$this->confirmedThirdParty($targets,$through);
        foreach ($thirdParty as $ref=>$fact) $paid[$ref]=$fact['amount'];
        if (!$paid && $review===null) return [];

        foreach ($this->records('bank_out',$through,$since,$unreadable) as [$header,$record]) {
            $links=array_filter(array_column($record['lines'],'СчетНаОплату_Key'),
                static fn($ref)=>isset($invoices[$ref]));
            foreach ($links as $ref) {
                if ($review!==null && isset($targets[$ref])) $review[$ref]=true;
                unset($paid[$ref]);
            }
            if ($links) continue;
            $party=$record['party'];
            foreach ($review===null ? $paid : $targets as $ref=>$value) {
                if ($targets[$ref]['party_ref']===$party
                    || (isset($thirdParty[$ref]) && $thirdParty[$ref]['payer_ref']===$party)) {
                    if ($review!==null) $review[$ref]=true;
                    unset($paid[$ref]);
                }
            }
        }
        if ($review!==null && $unreadable) $review+=array_fill_keys(array_keys($targets),true);
        return $paid;
    }

    private function invoiceForPurpose(string $ref): array
    {
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$ref)) return [];
        $query=$this->db->prepare("SELECT number,status,raw_path,raw_sha256 FROM external_documents
            WHERE provider=? AND account_id='invoices' AND source_id=?");
        $query->execute([YakovlevImport::PROVIDER,'invoices:'.$ref]);
        $row=$query->fetch();
        if (!$row) return [];
        try {
            $record=Support::decode($this->store->read($row['raw_path'],$row['raw_sha256']))['fields']['record'];
        } catch (\RuntimeException|\JsonException) {
            return [];
        }
        if (($record['Ref_Key'] ?? null)!==$ref || ($record['Number'] ?? null)!==$row['number']
            || ($record['Организация_Key'] ?? null)!==YakovlevImport::ORGANIZATION) return [];
        return $row+['party_ref'=>$record['Контрагент_Key'] ?? $record['Контрагент'] ?? null,
            'currency_ref'=>$record['ВалютаДокумента_Key'] ?? null];
    }

    public function purposeConflicts(string $invoiceRef,string $through): array
    {
        $invoices=array_column((new MonthlyInvoiceArchive($this->db,$this->store))->rows(),null,'reference');
        if (!isset($invoices[$invoiceRef])) return [];
        $conflicts=[];
        foreach ($this->records('bank_in',$through) as [$header,$record]) {
            if (!in_array($invoiceRef,array_column($record['lines'],'СчетНаОплату_Key'),true)) continue;
            $purposeConflict=[];
            try {
                self::payment($header['amount'],$record,$invoices,$purposeConflict);
            } catch (DomainException) {
                continue;
            }
            if (isset($purposeConflict['links'][$invoiceRef])) {
                $conflicts[]=['amount'=>$purposeConflict['links'][$invoiceRef],'mentioned'=>$purposeConflict['mentioned'],
                    'number'=>$header['number'],'date'=>$header['document_date']]
                    +$this->purposeChoice($header,$record,$invoices,$purposeConflict);
            }
        }
        return $conflicts;
    }

    private function purposeChoice(array $header,array $record,array $invoices,array $conflict): array
    {
        if (count($record['lines'])!==1 || count($conflict['links'] ?? [])!==1) return [];
        $ref=array_key_first($conflict['links']);
        $invoice=$invoices[$ref];
        $basis=['source_id'=>$header['source_id'],'bank_sha'=>$header['raw_sha256'],'invoice_ref'=>$ref,
            'invoice_sha'=>$invoice['raw_sha256'],'amount'=>$conflict['links'][$ref],'mentioned'=>$conflict['mentioned']];
        $basis['token']=hash('sha256',Importer::canonicalJson($basis));
        $choice=UpdEvidence::fact($this->db,UpdPaymentPurpose::FACT,$basis['source_id']);
        if (($choice['token'] ?? null)===$basis['token']) {
            $basis['revision']=$choice['revision'];
            if ($choice['state']==='confirmed') {
                $basis['confirmed']=true;
                $basis['explanation']=$choice['explanation'];
            }
        }
        return $basis;
    }

    private function confirmedThirdParty(array $targets,string $through): array
    {
        $query=$this->db->prepare("SELECT f.source_key,f.fact_json FROM rental_facts f
            JOIN external_documents d ON d.source_id=JSON_UNQUOTE(JSON_EXTRACT(f.fact_json,'$.bank_source'))
                AND d.raw_sha256=JSON_UNQUOTE(JSON_EXTRACT(f.fact_json,'$.bank_sha'))
            WHERE f.namespace=? AND f.operative=1 AND d.provider=? AND d.account_id='bank_in'
                AND d.status='Проведён' AND d.document_date<=?");
        $query->execute([self::THIRD_PARTY,YakovlevImport::PROVIDER,$through]);
        $confirmed=[];
        foreach ($query as $row) {
            $ref=$row['source_key'];
            $target=$targets[$ref] ?? null;
            if ($target===null) continue;
            $fact=Support::decode($row['fact_json']);
            if ($target['raw_sha256']===$fact['invoice_sha'] && bccomp($target['amount'],$fact['amount'],2)===0)
                $confirmed[$ref]=$fact;
        }
        return $confirmed;
    }

    public function rentCredits(array $invoices,string $through): array
    {
        $query=$this->db->prepare('SELECT source_key,fact_json FROM rental_facts WHERE namespace=? AND operative=1');
        $query->execute([self::RENT_CREDIT]);
        $banks=$this->db->prepare("SELECT raw_sha256 FROM external_documents
            WHERE provider=? AND source_id=? AND account_id='bank_in' AND status='Проведён'");
        $credits=[];
        foreach ($query->fetchAll() as $row) {
            $ref=$row['source_key'];
            $invoice=$invoices[$ref] ?? null;
            $fact=Support::decode($row['fact_json']);
            if (!$invoice || $invoice['status']!=='Проведён' || $invoice['raw_sha256']!==$fact['invoice_sha']
                || $fact['date']>$through) continue;
            foreach ($fact['receipts'] as $bankRef=>$portion) {
                $banks->execute([YakovlevImport::PROVIDER,'bank_in:'.$bankRef]);
                if ($banks->fetchColumn()!==$portion['sha']) continue 2;
            }
            $credits[$ref]=$fact;
        }
        return $credits;
    }

    private function records(string $kind,string $through,?string $since=null,bool &$unreadable=false): iterable
    {
        $query=$this->db->prepare("SELECT source_id,number,document_date,amount,raw_path,raw_sha256 FROM external_documents
            WHERE provider=? AND account_id=? AND status='Проведён' AND document_date<=?"
            .($since===null?'':' AND document_date>=?'));
        $query->execute($since===null?[YakovlevImport::PROVIDER,$kind,$through]:[YakovlevImport::PROVIDER,$kind,$through,$since]);
        $path=APP_ROOT.'/runtime/monthly-rent-'.$kind.'-archive.json';
        $revision=hash_file('sha256',__FILE__).hash_file('sha256',__DIR__.'/YakovlevRentalSync.php');
        $cache=json_decode(@file_get_contents($path) ?: '',true);
        $prior=($cache['revision'] ?? null)===$revision && is_array($cache['records'] ?? null) ? $cache['records'] : [];
        $records=[];
        $changed=false;
        foreach ($query as $header) {
            $key=$header['source_id'].':'.$header['raw_sha256'];
            try {
                $record=$prior[$key] ?? $this->record($header,$kind);
            } catch (\RuntimeException|\JsonException $error) {
                if ($since===null) throw $error;
                $unreadable=true;
                continue;
            }
            $changed=$changed || !array_key_exists($key,$prior);
            $records[$key]=$record;
            if ($record) yield [$header,$record];
        }
        if ($since===null && ($changed || count($records)!==count($prior)))
            MonthlyInvoiceArchive::saveCache($path,['revision'=>$revision,'records'=>$records]);
    }

    private function record(array $header,string $kind): array
    {
        $document=Support::decode($this->store->read($header['raw_path'],$header['raw_sha256']));
        $record=$document['fields']['record'];
        $operation=$kind==='bank_in' ? 'ОплатаПокупателя' : 'ВозвратПокупателю';
        if (($record['Posted'] ?? false)!==true || ($record['DeletionMark'] ?? true)!==false
            || ($record['ВидОперации'] ?? null)!==$operation
            || ($record['Организация_Key'] ?? null)!==YakovlevImport::ORGANIZATION
            || $header['source_id']!==$kind.':'.($record['Ref_Key'] ?? '')) return [];

        $fields=array_fill_keys(['СчетНаОплату_Key','LineNumber','СуммаПлатежа','СуммаВозврата','СуммаВзаиморасчетов'],true);
        return ['party'=>$record['Контрагент_Key'] ?? $record['Контрагент'] ?? null,
            'currency'=>$record['ВалютаДокумента_Key'] ?? null,
            'mentioned'=>YakovlevRentalSync::invoiceNumbersInPurpose((string)($record['НазначениеПлатежа'] ?? '')),
            'lines'=>array_map(static fn(array $line): array=>array_intersect_key($line,$fields),$record['РасшифровкаПлатежа'] ?? [])];
    }

    private static function payment(string $amount,array $record,array $invoices,?array &$purposeConflict=null): array
    {
        $links=$numbers=$seen=[];
        $sum='0.00';
        $party=$record['party'];
        $currency=$record['currency'];
        foreach ($record['lines'] as $line) {
            $ref=$line['СчетНаОплату_Key'] ?? '';
            $id=(string)($line['LineNumber'] ?? '');
            $value=YakovlevRentalSync::cents($line['СуммаПлатежа'] ?? null);
            if (!ctype_digit($id) || isset($seen[$id])
                || YakovlevRentalSync::cents($line['СуммаВозврата'] ?? null,true)!=='0.00'
                || $value!==YakovlevRentalSync::cents($line['СуммаВзаиморасчетов'] ?? null)) {
                throw new DomainException('PAYMENT_LINE_AMBIGUOUS');
            }
            $seen[$id]=true;
            $sum=bcadd($sum,$value,2);
            $invoice=$invoices[$ref] ?? null;
            if ($invoice === null) continue;
            $numbers[]=$invoice['number'];
            if ($invoice['status']!=='Проведён' || !$party || !$currency || $invoice['party_ref']!==$party
                || $invoice['currency_ref']!==$currency) continue;
            $links[$ref]=bcadd($links[$ref] ?? '0.00',$value,2);
        }
        if (bccomp($sum,$amount,2)!==0) return [];
        if (!YakovlevRentalSync::purposeMatchesInvoiceNumbers($record['mentioned'],$numbers)) {
            if ($purposeConflict!==null) $purposeConflict=['links'=>$links,'mentioned'=>$record['mentioned']];
            return [];
        }
        return $links;
    }
}
