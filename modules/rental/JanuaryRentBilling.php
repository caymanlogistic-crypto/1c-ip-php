<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\BillableTerms;
use DateTimeImmutable;
use Modules\Integrations\OnecMapping;
use PDO;
use RuntimeException;

final class JanuaryRentBilling
{
    public const PERIOD = '2027-01';
    public const POLICY = 'january-2027';
    public const RELEASE_UNAVAILABLE = 'Выпуск январских счетов в 1С и черновиков Диадока ещё не подключён.';

    public static function endedBeforeJanuary(array $contract): bool
    {
        return !empty($contract['finish_date']) && $contract['finish_date']<self::PERIOD.'-01';
    }

    public static function adjustment(PDO $db,array $contract,string $period): ?array
    {
        return self::signedContinuation($db,$contract,$period) ?? self::approvedParkingReduction($db,$contract,$period);
    }

    public static function invoiceRooms(PDO $db,int $id,array $coverage): array
    {
        $objects=Occupancy::objects($db,$id,true);
        if ($coverage) $objects=array_intersect_key($objects,array_flip(array_column($coverage,'object_id')));
        return array_column($objects,'name');
    }

    /** 18.12.2026: owner approved the January charge without parking space 2.2 while DS №9 is being completed. */
    private static function approvedParkingReduction(PDO $db,array $contract,string $period): ?array
    {
        if ($period!==self::PERIOD || (int)$contract['id']!==1000 || $contract['number']!=='12'
            || $contract['document_date']!=='2022-03-01' || $contract['status']!=='active') return null;
        $q=$db->prepare('SELECT * FROM rental_documents WHERE id=? AND contract_id=?');
        $q->execute([9000012,$contract['id']]);
        $document=$q->fetch();
        $terms=BillableTerms::forContract($db,(int)$contract['id']);
        $current=array_filter($terms,static fn(array $term):bool=>$term['start_date']<='2027-01-01'
            && $term['end_date']>='2027-01-31' && $term['superseded_on']===null);
        $next=$document ? BillableTerms::forDocument($db,(int)$document['id']) : [];
        $expected=[1005=>'18900.00',1006=>'18900.00',1060=>'20790.00'];
        $old=array_column($current,'amount','object_id');
        $new=array_column($next,'amount','object_id');
        ksort($old); ksort($new);
        $expectedOld=$expected+[1008=>'20000.00']; ksort($expectedOld);
        if ($document && $document['applied'] && $contract['amount']==='58590.00'
            && $old===$expected && count($current)===3 && count(PhysicalRentScope::terms($current))===3) return null;
        if (!$document || $document['number']!=='9' || $document['kind']!=='renewal' || $document['applied']
            || !in_array($document['status'],['accounting','approved','sent','signed'],true) || $document['amount']!=='58590.00'
            || $document['effective_date']!=='2026-12-17' || $contract['amount']!=='78590.00'
            || $old!==$expectedOld || $new!==$expected || count($current)!==4 || count($next)!==3
            || count(PhysicalRentScope::terms($current))!==4 || count(PhysicalRentScope::terms($next))!==3
            || array_filter($next,static fn(array $term):bool=>$term['start_date']>'2027-01-01' || $term['end_date']<'2027-01-31')) {
            throw new RuntimeException('Изменились условия январского начисления по договору №12 и ДС №9.',409);
        }
        $adjusted=array_replace($contract,['amount'=>'58590.00']);
        return ['contract'=>$adjusted,'terms'=>array_values(array_filter($current,static fn(array $term):bool=>$term['object_id']!==1008)),
            'evidence'=>['id'=>(int)$document['id'],'number'=>'9','effective_date'=>$document['effective_date'],
                'owner_confirmed_on'=>'2026-12-18','excluded_object'=>1008,'amount'=>'58590.00']];
    }

    /** A signed, contiguous extension at unchanged rates is one rental period for January billing. */
    public static function signedContinuation(PDO $db,array $contract,string $period): ?array
    {
        if ($period!==self::PERIOD || $contract['status']!=='active' || !PhysicalRentScope::contract($contract)
            || !$contract['end_date'] || !empty($contract['finish_date'])) return null;
        [$first,$last]=InvoicePeriods::bounds($period);
        $q=$db->prepare("SELECT * FROM rental_documents WHERE contract_id=? AND status IN ('signed','applied')
            AND effective_date>? AND effective_date<=? ORDER BY effective_date,id");
        $q->execute([$contract['id'],$first,$last]);
        $documents=$q->fetchAll();
        if (count($documents)!==1) return null;
        $document=$documents[0];
        if ($document['kind']!=='renewal' || $document['start_date']!==$document['effective_date']
            || !$document['end_date'] || $document['end_date']<$document['start_date']
            || bccomp($document['amount']??'0',$contract['amount']??'0',2)!==0) return null;
        $before=(new DateTimeImmutable($document['effective_date']))->modify('-1 day')->format('Y-m-d');
        $applied=(bool)$document['applied'];
        if ($applied ? ($contract['start_date']!==$document['start_date'] || $contract['end_date']!==$document['end_date'])
            : ($contract['end_date']!==$before || $contract['start_date']>$first)) return null;

        $oldTerms=BillableTerms::forContract($db,(int)$contract['id']);
        $newTerms=BillableTerms::forDocument($db,(int)$document['id']);
        if (!$newTerms || count(PhysicalRentScope::terms($oldTerms))!==count($oldTerms)
            || count(PhysicalRentScope::terms($newTerms))!==count($newTerms)) return null;
        $previous=array_filter($oldTerms,static fn(array $term): bool=>$term['start_date']<=$first && $term['end_date']===$before
            && ($term['effective_date']??$first)<=$first && ($term['superseded_on']??$before)>=$before);
        $oldByObject=array_column($previous,null,'object_id');
        $newByObject=array_column($newTerms,null,'object_id');
        if (count($oldByObject)!==count($previous) || count($newByObject)!==count($newTerms)
            || !$oldByObject || array_diff_key($oldByObject,$newByObject) || array_diff_key($newByObject,$oldByObject)) return null;
        $amount='0.00';
        $terms=[];
        foreach ($oldByObject as $object=>$term) {
            $next=$newByObject[$object];
            if ($next['start_date']!==$document['effective_date'] || $next['end_date']!==$document['end_date']
                || $term['amount']===null || $next['amount']===null || bccomp($term['amount'],$next['amount'],2)!==0) return null;
            $terms[]=array_replace($term,['end_date'=>$next['end_date'],'superseded_on'=>null]);
            $amount=bcadd($amount,$term['amount'],2);
        }
        if (bccomp($amount,$document['amount'],2)!==0 || bccomp($amount,'0',2)<=0) return null;
        try {
            $file=Evidence::latest($db,'document',(int)$document['id'],'signed-addendum',$applied?null:(int)$document['version']-1);
            Evidence::signedDocumentParts($db,$document,$file);
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            throw new RuntimeException('Не подтверждён подписанный файл ДС №'.$document['number'].'.',409,$error);
        }
        $adjusted=$contract;
        $adjusted['start_date']=min(array_column($terms,'start_date'));
        $adjusted['end_date']=$document['end_date'];
        if ($applied && ($adjusted['servicing_effective_date']??null)===$document['effective_date'])
            $adjusted['servicing_effective_date']=null;
        return ['contract'=>$adjusted,'terms'=>$terms,'evidence'=>['id'=>(int)$document['id'],'version'=>(int)$document['version'],
            'number'=>$document['number'],'effective_date'=>$document['effective_date'],'file_sha256'=>$file['sha256']]];
    }

    public static function quote(PDO $db,array $contract,string $issued,array $history,array $facts): array
    {
        if (self::endedBeforeJanuary($contract)) throw new RuntimeException('Договор расторгнут до января.',409);
        $base=$contract;
        $adjustment=self::adjustment($db,$base,self::PERIOD);
        if ($adjustment) $contract=$adjustment['contract'];
        $billingEnd=ArchivedRentCorrection::confirmedBillingEnd($contract,self::PERIOD);
        if (!$billingEnd) throw new RuntimeException('В ERP отсутствует дата окончания договора и нет подтверждённого начисления за январь.',409);
        $contract['end_date']=$billingEnd;
        $firstPeriod=substr((string)$contract['start_date'],0,7)===self::PERIOD;
        $firstSample=null;
        if ($firstPeriod) {
            $bindings=InvoiceContractAssignment::contractBindings($db);
            $linked=array_filter($bindings,static fn(array $ids): bool=>in_array((int)$contract['id'],array_map('intval',$ids),true));
            if (count($linked)!==1 || count(reset($linked))!==1 || $contract['status']!=='active')
                throw new RuntimeException('Нет однозначной связи действующего договора с 1С.',409);
            $firstSample=self::firstPeriodSample($db,$contract);
            if (!$firstSample) throw new RuntimeException('В 1С нет однозначного образца аренды предыдущего договора этого контрагента.',409);
            FixedRentInvoiceHistory::assertArchiveAvailable($history,[self::PERIOD]);
            if (RegularInvoice::existing($db,(int)$contract['id'],self::PERIOD))
                throw new RuntimeException('За январь уже существует счёт по договору.',409);
        } else {
            InitialInvoice::assertBeyondInitial($db,$contract,self::PERIOD,$facts,$history);
        }
        if ($problem = InitialInvoice::dateError($contract,$issued)) throw new RuntimeException($problem,422);
        $deadline = PaymentDayCalendar::januaryRentDue($issued);
        if (!isset($deadline['date'])) throw new RuntimeException($deadline['question'],409);
        $plan = MonthlyBilling::plan($db,$base,self::PERIOD,$history);
        $amount = MonthlyRentReconciliation::contractAmount($db,$base,self::PERIOD);
        [$first,$last] = InvoicePeriods::bounds(self::PERIOD);
        $first = max($first,$contract['start_date']);
        $last = min($last,$contract['end_date']);
        $coverage = $plan['coverage'];
        if (!$coverage || max(array_column($coverage,'end_date')) !== $last
            || array_filter($coverage,static fn(array $line): bool => $line['start_date'] < $first || $line['end_date'] > $last)
            || $amount === null || bccomp($amount,'0',2) <= 0 || bccomp($amount,$plan['amount'],2) !== 0) {
            throw new RuntimeException('Срок или сумма аренды в ERP не совпадают с начислением за январь.',409);
        }

        $regular = RegularInvoice::preview($db,$base,self::PERIOD,$issued,0,true,$deadline['date'],$history);
        if (!$adjustment && isset($regular['token'])) {
            if (bccomp($regular['amount'],$amount,2) !== 0 || $regular['billing']['coverage'] !== $coverage) {
                throw new RuntimeException('Условия договора и начисление ERP за январь расходятся.',409);
            }
            $quote = $regular;
        } else {
            if (!$adjustment && !$firstPeriod && !empty($contract['signed']) && isset($facts['base']['form'])) {
                throw new RuntimeException($regular['questions'][0] ?? 'Условия договора не подтверждают расчёт за январь.',409);
            }
            $quote = self::fromPreviousInvoice($db,$contract,$history,$amount,$first,$last,$firstSample);
            $quote['delivery'] = $regular['delivery'];
        }
        unset($quote['token'],$quote['number']);
        $quote['issued'] = $issued;
        $quote['due'] = $deadline['date'];
        $quote['billing'] = $plan;
        if ($adjustment) $quote['january_adjustment']=$adjustment['evidence'];
        $quote['preparation'] = ['date'=>$issued,'source'=>$deadline['source'],'revision'=>$deadline['revision']];
        $quote['cycle'] = ['mode'=>'monthly','policy'=>self::POLICY,'periods'=>[self::PERIOD]];
        return $quote;
    }

    public static function firstPeriodSample(PDO $db,array $contract): ?array
    {
        $q=$db->prepare("SELECT * FROM contracts WHERE party_id=? AND id<>? AND template_type=?
            AND end_date<? AND status IN ('active','reconciling','ended','closed')");
        $q->execute([$contract['party_id'],$contract['id'],$contract['template_type'],$contract['start_date']]);
        $previous=$q->fetchAll();
        $history=InvoiceBatch::archiveHistory($db,$previous);
        $samples=[];
        foreach ($previous as $lease) {
            $sample=self::decemberSample($db,$lease,$history[$lease['id']]??[]);
            if ($sample) $samples[]=$sample;
        }
        return count($samples)===1 ? $samples[0] : null;
    }

    public static function decemberSample(PDO $db,array $contract,array $history): ?array
    {
        $december = array_filter($history,static fn(array $invoice): bool =>
            isset($invoice['periods']['2026-12'])
            && $invoice['rent_amount'] !== null && bccomp($invoice['rent_amount'],$invoice['amount'],2) === 0);
        if (count($december) === 1) return reset($december);
        $codes=array_unique(array_merge(...array_column($december,'rent_vat_codes')));
        if (count($codes)!==1 || reset($codes)==='') return null;
        $amount=MonthlyRentReconciliation::contractAmount($db,$contract,'2026-12');
        if ($amount===null) return null;
        $matches=array_filter($december,static fn(array $invoice): bool =>
            bccomp($invoice['periods']['2026-12'],$amount,2)===0);
        return count($matches)===1 ? reset($matches) : null;
    }

    private static function fromPreviousInvoice(PDO $db,array $contract,array $history,string $amount,string $first,string $last,?array $firstSample=null): array
    {
        $original = $firstSample ?? self::decemberSample($db,$contract,$history);
        $codes = $original['rent_vat_codes'] ?? [];
        $tax = count($codes) === 1 ? (OnecMapping::profile()['vat_rates'][$codes[0]] ?? []) : [];
        $rate = $tax['rate'] ?? null;
        $breakdown = $rate === null ? null : InvoiceDocument::nativeBreakdown($amount,$rate);
        if ($breakdown === null) {
            throw new RuntimeException('В 1С нет однозначного декабрьского счёта аренды для определения НДС.',409);
        }
        $purpose = 'Арендная плата с '.Documents::dateText($first).' по '.Documents::dateText($last)
            .' по договору № '.$contract['number'].' от '.Documents::dateText($contract['document_date']).'.';
        $vat = !empty($tax['without_vat']) ? null : $breakdown['tax'];
        if ($vat === null) {
            $purpose .= ' Без НДС.';
        } elseif (bccomp($rate,'0',4) > 0) {
            $purpose .= ' В том числе НДС '.$rate.' % — '.Documents::amountText($vat).' ₽.';
        }
        $category = match ($contract['template_type']) {
            'parking','parking-person'=>'parking',
            'apartment-person'=>'apartment',
            default=>'office',
        };
        return ['period'=>self::PERIOD,'amount'=>$amount,'purpose'=>$purpose,'vat_rate'=>$vat === null ? null : $rate,'vat_amount'=>$vat,
            'source'=>['label'=>'Ставка аренды ERP, НДС по счёту 1С № '.$original['number'],'from'=>$first,'to'=>$last,
                'reference'=>$original['reference'],'sha256'=>$original['raw_sha256']]
                +($firstSample?['sample_contract'=>$firstSample['contract_ref']]:[]),
            'report_charges'=>[['period'=>self::PERIOD,'category'=>$category,'gross'=>$amount,'tax'=>$vat]]];
    }
}
