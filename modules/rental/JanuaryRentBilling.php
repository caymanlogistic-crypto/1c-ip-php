<?php
declare(strict_types=1);
namespace Modules\Rental;

use Modules\Integrations\OnecMapping;
use PDO;
use RuntimeException;

final class JanuaryRentBilling
{
    public const PERIOD = '2027-01';
    public const POLICY = 'january-2027';
    public const RELEASE_UNAVAILABLE = 'Выпуск январских счетов в 1С и черновиков Диадока ещё не подключён.';

    public static function quote(PDO $db,array $contract,string $issued,array $history,array $facts): array
    {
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
        $plan = MonthlyBilling::plan($db,$contract,self::PERIOD,$history);
        $amount = MonthlyRentReconciliation::contractAmount($db,$contract,self::PERIOD);
        [$first,$last] = InvoicePeriods::bounds(self::PERIOD);
        $first = max($first,$contract['start_date']);
        $last = min($last,$contract['end_date']);
        $coverage = $plan['coverage'];
        if (!$coverage || max(array_column($coverage,'end_date')) !== $last
            || array_filter($coverage,static fn(array $line): bool => $line['start_date'] < $first || $line['end_date'] > $last)
            || $amount === null || bccomp($amount,'0',2) <= 0 || bccomp($amount,$plan['amount'],2) !== 0) {
            throw new RuntimeException('Срок или сумма аренды в ERP не совпадают с начислением за январь.',409);
        }

        $regular = RegularInvoice::preview($db,$contract,self::PERIOD,$issued,0,true,$deadline['date'],$history);
        if (isset($regular['token'])) {
            if (bccomp($regular['amount'],$amount,2) !== 0 || $regular['billing']['coverage'] !== $coverage) {
                throw new RuntimeException('Условия договора и начисление ERP за январь расходятся.',409);
            }
            $quote = $regular;
        } else {
            if (!$firstPeriod && !empty($contract['signed']) && isset($facts['base']['form'])) {
                throw new RuntimeException($regular['questions'][0] ?? 'Условия договора не подтверждают расчёт за январь.',409);
            }
            $quote = self::fromPreviousInvoice($db,$contract,$history,$amount,$first,$last,$firstSample);
            $quote['delivery'] = $regular['delivery'];
        }
        unset($quote['token'],$quote['number']);
        $quote['issued'] = $issued;
        $quote['due'] = $deadline['date'];
        $quote['billing'] = $plan;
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
