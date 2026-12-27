<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\BillableTerms;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Modules\Integrations\{PrivateStore, YakovlevImport};
use PDO;
use RuntimeException;

/** Read-only comparison of physical lease accruals, posted 1C invoices, and ERP allocations. */
final class MonthlyRentReconciliation
{
    private const ZERO = '0.00';

    public function __construct(private PDO $db, private PrivateStore $store) {}

    public static function range(string $first, string $last): array
    {
        if (!InvoicePeriods::month($first) || !InvoicePeriods::month($last) || $first > $last) {
            throw new RuntimeException('Укажите первый и последний месяц в порядке возрастания.', 422);
        }
        $months = [];
        $end = new DateTimeImmutable($last.'-01');
        for ($month = new DateTimeImmutable($first.'-01'); $month <= $end; $month = $month->modify('+1 month')) {
            if (count($months) === 24) throw new RuntimeException('Выберите период не больше 24 месяцев.', 422);
            $months[] = $month->format('Y-m');
        }
        return $months;
    }

    public function capture(array $months, bool $reviewOnly = false, bool $forUpd = false): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
        if ($this->db->inTransaction()) return $this->collect($months, $now, $reviewOnly, $forUpd);
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $this->db->beginTransaction();
        try {
            return $this->collect($months, $now, $reviewOnly, $forUpd);
        } finally {
            $this->db->rollBack();
        }
    }

    private function collect(array $months, DateTimeImmutable $now, bool $reviewOnly, bool $forUpd): array
    {
        $report = array_fill_keys($months, []);
        $contracts = $this->db->query('SELECT c.*,p.name client,p.source_json party_source FROM contracts c JOIN parties p ON p.id=c.party_id ORDER BY p.name,c.number')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $rentalContracts = array_filter($contracts, PhysicalRentScope::contract(...));
        $issues = [];
        $throughMonth = [];
        foreach ($rentalContracts as $successor) {
            $predecessor = Importer::decodeExact($successor['source_json'])['archiveContinuity']['predecessor'] ?? null;
            if (isset($rentalContracts[$predecessor]) && $rentalContracts[$predecessor]['status']==='ended') {
                $throughMonth[$predecessor] = substr($rentalContracts[$predecessor]['end_date'],0,7);
            }
        }
        // A closing agreement does not cancel invoices already issued for the service month.
        if ($forUpd) {
            $issued = $this->db->prepare("SELECT DISTINCT i.contract_id FROM invoices i
                WHERE i.status='active' AND i.issued IS NOT NULL AND i.kind IN ('Аренда','Первый период')
                AND ".InvoicePeriods::rentalPredicate());
            foreach ($months as $month) {
                $issued->execute(InvoicePeriods::rentalParameters($month));
                foreach ($issued->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    if (in_array($rentalContracts[$id]['status'] ?? null,['reconciling','ended','closed'],true)) {
                        $throughMonth[$id] = max($throughMonth[$id] ?? '',$month);
                    }
                }
            }
        }
        $manual = InvoiceContractAssignment::index($this->db);
        $supplements=[];
        foreach ($contracts as $id => &$contract) {
            $contract['id'] = (int)$id;
            $contract['party_ref'] = InvoiceContractAssignment::partyRef($contract);
            if (!isset($rentalContracts[$id])) continue;
            if ($contract['status'] !== 'active' && !isset($throughMonth[$id])) continue;
            $allTerms = BillableTerms::forContract($this->db, (int)$id);
            $terms = PhysicalRentScope::terms($allTerms);
            if ($allTerms && !$terms) {
                unset($rentalContracts[$id]);
                continue;
            }
            $sharedRent = self::sharedMonthlyRent($this->db, $contract, $terms);
            $previousStart = self::previousReplacementTermStart($contract,$terms);
            foreach ($months as $month) {
                [$first,$last] = InvoicePeriods::bounds($month);
                if (($contract['start_date'] && $contract['start_date'] > $last)
                    || ($contract['end_date'] && $contract['end_date'] < $first)) continue;
                $entry = &$this->entry($report[$month], $contract);
                try {
                    $base = self::plannedAmount(
                        $this->db,$contract,$terms,$month,$first,$last,$sharedRent,$previousStart
                    );
                    $supplements[$id][$month]=RentSupplement::find($manual,(int)$id,$month);
                    $entry['planned'][$contract['number']] = RentSupplement::charge($base,$supplements[$id][$month]);
                } catch (RuntimeException $error) {
                    if ($error instanceof \PDOException) throw $error;
                    $entry['planned'][$contract['number']] = null;
                    $issues[] = [$month, $contract['client'], 'Договор №'.$contract['number'], $error->getMessage()];
                }
                unset($entry);
            }
        }
        unset($contract);

        $bindings = InvoiceContractAssignment::contractBindings($this->db);
        $invoices = $this->db->query("SELECT i.* FROM invoices i WHERE i.status='active'
            AND i.kind IN ('Аренда','Первый период') ORDER BY i.due,i.id")
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $invoiceLinks = $this->db->query("SELECT DISTINCT source_id,entity_id FROM rental_source_bindings
            WHERE entity_type='invoice' AND collection='Document_СчетНаОплатуПокупателю' AND relation_kind='invoice_control'")
            ->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);
        foreach ($invoices as $id => &$invoice) {
            $invoice['id'] = (int)$id;
            $guid = Importer::decodeExact($invoice['source_json'])['Ref_Key'] ?? null;
            if ($guid) $invoiceLinks[$guid][] = (int)$id;
        }
        unset($invoice);

        $today = $now->format('Y-m-d');
        $customers = MonthlyInvoiceArchive::customers($this->db);
        $verified = [];
        $originals = array_column((new MonthlyInvoiceArchive($this->db,$this->store))->rows(),null,'reference');
        $rolledBack = RentInvoiceRelease::rolledBackReferences($this->db);
        foreach ($originals as $archived) {
            $periods = $archived['periods'];
            if ($archived['status'] !== 'Проведён' || $periods === [] || $archived['document_date'] > $today
                || isset($rolledBack[$archived['reference']])) continue;
            $contractId = InvoiceContractAssignment::resolveContractId($archived,$bindings,$manual);
            $contract = $contracts[$contractId] ?? null;
            $sourceParty = $archived['party_ref'];
            $matchesContract = $contract && $sourceParty && $sourceParty === $contract['party_ref'];
            if ($matchesContract ? !isset($rentalContracts[$contract['id']]) : !$archived['explicit_rental']) continue;
            $client = $matchesContract ? $contract['client'] : ($customers[$sourceParty ?? ''] ?? 'Уточнить');
            if ($periods === null) {
                $issuedMonth = substr($archived['document_date'],0,7);
                if (isset($report[$issuedMonth])) $issues[] = ['—', $client, $archived['number'],
                    'Уточнить период и суммы строк оригинала 1С.', $archived['name']];
                continue;
            }
            $selected = array_intersect_key($periods, $report);
            if (!$matchesContract) {
                if ($selected) $issues[] = [implode(', ',array_keys($selected)), $client, $archived['number'],
                    'Подтвердить объект и договор аренды в реестре. Счёт пока вне итога.', $archived['name']];
                continue;
            }
            $invoiceId = null;
            $linked = array_unique($invoiceLinks[$archived['reference']] ?? []);
            $invoice = count($linked) === 1 ? ($invoices[reset($linked)] ?? null) : null;
            if ($invoice && (int)$invoice['contract_id'] === $contract['id'] && MonthlyInvoiceArchive::matchesInvoice($archived,$invoice)) {
                $invoiceId = $invoice['id'];
                $verified[$invoiceId] = $archived;
            } elseif ($selected) {
                $approved=$manual[$archived['id']]['rent_supplement'] ?? null;
                // The separate charge has no independent rent coverage or due date.
                $linkedCharge=!$linked && $approved && $approved['reference']===$archived['reference']
                    && isset($selected[$approved['month']])
                    && self::assignedSupplement($archived,$manual,$bindings,$contractId,$approved['month']);
                if (!$linkedCharge) {
                    $issues[] = [implode(', ',array_keys($selected)), $contract['client'], $archived['number'],
                        'Нужна точная связь с карточкой счёта ERP и сроком оплаты.', $archived['name']];
                }
            }
            if (!$reviewOnly) {
                foreach ($selected as $month => $amount) {
                    if (!self::includesContract($contract,$month,$throughMonth)) continue;
                    $entry = &$this->entry($report[$month], $contract);
                    $entry['billed'][$archived['source_id']] = ['number'=>$archived['number'],
                        'contract'=>$contract['number'],'amount'=>$amount,'invoice_id'=>$invoiceId,'name'=>$archived['name'],
                        ...($forUpd ? [
                            'contract_ref'=>$archived['contract_ref'],
                            'archive_hash'=>$archived['raw_sha256'],
                            'approved_supplement'=>$supplements[$contractId][$month] ?? null,
                            'assigned_supplement'=>!$linked && self::assignedSupplement($archived,$manual,$bindings,$contractId,$month),
                        ] : []),
                        'net_amount'=>$archived['net_periods'][$month] ?? null,
                        'reference'=>$archived['reference'],'party_ref'=>$sourceParty,'issued'=>$archived['document_date']];
                    unset($entry);
                }
            }
        }
        $credits = $reviewOnly ? [] : (new MonthlyBankEvidence($this->db,$this->store))->rentCredits($originals,$today);
        $allocations = $reviewOnly ? [] : $this->paymentTotals($today);
        $invoiceFacts = [];
        foreach ($invoices as $id => $invoice) {
            $original = $verified[$id] ?? null;
            if ($original === null) continue;
            $contract = $contracts[$invoice['contract_id']];
            $due = InvoiceDueDate::archivedRent($invoice,$original['periods']);
            $invoice['due'] = $due;
            $rentalMonths = array_intersect_key($original['periods'],$report);
            if (!$rentalMonths) continue;
            if (!$due) $issues[] = [implode(', ',array_keys($rentalMonths)), $contract['client'], $invoice['number'],
                'В карточке ERP отсутствует срок оплаты.', $original['name']];
            if ($invoice['paid'] !== null && MonthlyInvoiceArchive::rentPayment($original,$invoice['paid']) === null) {
                $issues[] = [implode(', ',array_keys($rentalMonths)), $contract['client'], $invoice['number'],
                    'Уточнить, какая часть оплаты относится к аренде.', $original['name']];
            }
            if ($reviewOnly) continue;
            $paid = $allocations[$id]['paid'] ?? self::ZERO;
            $rentPaid = MonthlyInvoiceArchive::rentPayment($original,$paid);
            $rentPaidFromOnec = MonthlyInvoiceArchive::rentPayment($original,$allocations[$id]['paid_from_1c'] ?? self::ZERO);
            $match = $invoice['paid'] !== null && bccomp($invoice['paid'],$paid,2) === 0;
            $overdue = $match && !$invoice['manual_review'] && $rentPaid !== null
                && InvoiceFacts::overdueDays(PaymentReview::attach($this->db,$invoice,$now)) > 0;
            foreach ($rentalMonths as $month=>$amount) {
                $monthlyPaid = self::monthlyPortion($original,$amount,$rentPaid);
                $fromOnec = self::monthlyPortion($original,$amount,$rentPaidFromOnec);
                $balance = $match && $monthlyPaid !== null
                    ? InvoiceFacts::remaining(array_replace($invoice,['amount'=>$amount,'paid'=>$monthlyPaid])) : null;
                $credit=$credits[$original['reference']] ?? null;
                $advance='0.00';
                if ($balance!==null && ($credit['month'] ?? null)===$month) {
                    $advance=self::unusedAdvance($credit['receipts'],$allocations[$id]['by_source'] ?? []);
                    if (bccomp($advance,$balance,2)>0) $advance=$balance;
                    $balance=bcsub($balance,$advance,2);
                }
                if ($balance!==null && $month===RusSteelD20::MONTH) {
                    $offset=RusSteelD20::invoiceCredit($this->db,$invoice);
                    if (bccomp($offset,$balance,2)>0) $offset=$balance;
                    $advance=bcadd($advance,$offset,2);
                    $balance=bcsub($balance,$offset,2);
                }
                $monthlyOverdue = $overdue && $balance !== null && bccomp($balance,self::ZERO,2)>0;
                $invoiceFacts[$id][$month] = ['due'=>$due,'paid_from_1c'=>$fromOnec,'balance'=>$balance,
                    'allocated'=>$monthlyPaid,'advance'=>$advance,'overdue'=>$monthlyOverdue];
                if (!self::includesContract($contract,$month,$throughMonth)) continue;
                $entry = &$this->entry($report[$month],$contract);
                $entry['due'][] = ['id'=>$id,'number'=>$invoice['number'],'contract'=>$contract['number'],
                    'due'=>$due,'amount'=>$amount,'paid'=>$monthlyPaid,'paid_from_1c'=>$fromOnec,'balance'=>$balance,'advance'=>$advance,
                    'verified'=>true,'overdue'=>$monthlyOverdue];
                unset($entry);
            }
        }
        if (!$reviewOnly) $this->settledBills($report,$invoiceFacts,$originals,$today);
        $coverage = MonthlyInvoiceArchive::latestImportCoverage($this->db);
        return ['months'=>$report, 'issues'=>$issues, 'archive'=>array_map(static fn(?array $run): ?string=>$run['finished_at'] ?? null,$coverage), 'coverage'=>$coverage, 'invoice_facts'=>$invoiceFacts,
            'generated'=>$now->format('d.m.Y H:i:s').' МСК'];
    }

    private static function assignedSupplement(array $bill,array $assignments,array $bindings,int $contractId,string $month): bool
    {
        $contracts=$bindings[$bill['contract_ref']] ?? [];
        return $bill['explicit_rental'] && count($contracts)===1 && (int)reset($contracts)===$contractId
            && InvoiceContractAssignment::contractId($bill,$assignments[$bill['id']] ?? null)===$contractId
            && array_keys($bill['periods'])===[$month] && bccomp($bill['periods'][$month],$bill['amount'],2)===0
            && count($bill['intervals'])===1 && preg_match('/\bдоплата\b.*\bДС\s*№\s*\d+/iu',$bill['name'])===1;
    }

    private function settledBills(array &$report,array $invoiceFacts,array $originals,string $today): void
    {
        $targets=[];
        foreach ($report as $clients) {
            foreach ($clients as $client) foreach ($client['billed'] as $bill) {
                $targets[$bill['reference']]=$originals[$bill['reference']];
            }
        }
        $purposeIssues=[];
        $paid=(new MonthlyBankEvidence($this->db,$this->store))->fullyPaid($targets,$originals,$today,$purposeIssues);
        foreach ($report as $month=>&$clients) {
            foreach ($clients as &$client) foreach ($client['billed'] as &$bill) {
                $facts=$invoiceFacts[$bill['invoice_id']][$month] ?? [];
                $bill['due']=$facts['due'] ?? null;
                $bill['paid_from_1c']=$facts['paid_from_1c'] ?? null;
                $bill['balance']=$facts['balance'] ?? null;
                $bill['not_allocated']=self::ZERO;
                $bill['bank_confirmed']=isset($paid[$bill['reference']]);
                if (!$bill['bank_confirmed'] && isset($purposeIssues[$bill['reference']])) $bill['payment_purpose_issue']=true;
                if (!isset($paid[$bill['reference']])) continue;
                $allocated=$bill['invoice_id'] === null ? self::ZERO : ($facts['allocated'] ?? null);
                $bill['paid_from_1c']=$bill['amount'];
                $bill['balance']=self::ZERO;
                $bill['not_allocated']=$allocated === null ? null
                    : (bccomp($bill['amount'],$allocated,2)>0 ? bcsub($bill['amount'],$allocated,2) : self::ZERO);
            }
            unset($bill,$client);
        }
        unset($clients);
    }

    private static function monthlyPortion(array $original, string $amount, ?string $rentPaid): ?string
    {
        if ($rentPaid === null || count($original['periods']) === 1 || bccomp($rentPaid,self::ZERO,2) === 0)
            return $rentPaid;
        return bccomp($rentPaid,$original['rent_amount'],2) === 0 ? $amount : null;
    }

    private static function unusedAdvance(array $receipts,array $allocationsBySource): string
    {
        $total=self::ZERO;
        foreach ($receipts as $ref=>$portion) {
            $difference=bcsub($portion['amount'],$allocationsBySource[$ref] ?? self::ZERO,2);
            if (bccomp($difference,self::ZERO,2)>0) $total=bcadd($total,$difference,2);
        }
        return $total;
    }

    private function paymentTotals(string $date): array
    {
        $archive = $this->db->prepare("SELECT source_id FROM external_documents
            WHERE provider=? AND account_id='bank_in' AND status='Проведён'");
        $archive->execute([YakovlevImport::PROVIDER]);
        $posted = array_fill_keys(array_map('strtolower', $archive->fetchAll(PDO::FETCH_COLUMN)), true);

        $bankReferences = [];
        $bindings = $this->db->query("SELECT entity_id,source_id FROM rental_source_bindings WHERE entity_type='payment'
            AND collection='Document_ПоступлениеНаРасчетныйСчет' AND relation_kind='allocation_no_cash_replay'");
        foreach ($bindings as $binding) {
            $reference = strstr($binding['source_id'], ':', true);
            if ($reference !== false && isset($posted['bank_in:'.strtolower($reference)])) {
                $bankReferences[$binding['entity_id']][strtolower($reference)] = true;
            }
        }

        $query = $this->db->prepare("SELECT a.invoice_id,a.payment_id,a.amount,
            JSON_UNQUOTE(JSON_EXTRACT(p.source_json,'$.bank_external_id')) bank_ref,
            JSON_UNQUOTE(JSON_EXTRACT(p.source_json,'$.Ref_Key')) source_ref
            FROM payment_allocations a JOIN payments p ON p.id=a.payment_id JOIN invoices i ON i.id=a.invoice_id
            WHERE p.payment_date<=? AND i.status='active' AND i.kind IN ('Аренда','Первый период')");
        $query->execute([$date]);
        $totals = [];
        foreach ($query as $allocation) {
            $id = $allocation['invoice_id'];
            $payment = $allocation['payment_id'];
            $amount = $allocation['amount'];
            foreach (['bank_ref','source_ref'] as $field) {
                $ref=strtolower($allocation[$field] ?? '');
                if (isset($posted['bank_in:'.$ref])) $bankReferences[$payment][$ref]=true;
            }
            $totals[$id] ??= ['paid'=>self::ZERO,'paid_from_1c'=>self::ZERO];
            $totals[$id]['paid'] = bcadd($totals[$id]['paid'], $amount, 2);
            if (isset($bankReferences[$payment])) {
                $totals[$id]['paid_from_1c'] = bcadd($totals[$id]['paid_from_1c'], $amount, 2);
                foreach ($bankReferences[$payment] as $ref=>$_) {
                    $totals[$id]['by_source'][$ref]=bcadd($totals[$id]['by_source'][$ref] ?? self::ZERO,$amount,2);
                }
            }
        }
        return $totals;
    }

    private static function includesContract(array $contract,string $month,array $throughMonth): bool
    {
        return $contract['status']==='active' || $month<=($throughMonth[$contract['id']] ?? '');
    }

    public static function contractAmount(PDO $db,array $contract,string $month,?array &$supplement=null,?array $assignments=null): ?string
    {
        if ($month===JanuaryRentBilling::PERIOD && JanuaryRentBilling::endedBeforeJanuary($contract)) return null;
        if (!PhysicalRentScope::contract($contract)) return null;
        [$first,$last] = InvoicePeriods::bounds($month);
        if (($contract['start_date'] && $contract['start_date'] > $last)
            || ($contract['end_date'] && $contract['end_date'] < $first)) return null;
        $terms = PhysicalRentScope::terms(BillableTerms::forContract($db,(int)$contract['id']));
        $base=self::plannedAmount($db,$contract,$terms,$month,$first,$last,
            self::sharedMonthlyRent($db,$contract,$terms),self::previousReplacementTermStart($contract,$terms));
        $supplement=RentSupplement::find($assignments ?? InvoiceContractAssignment::index($db),(int)$contract['id'],$month);
        return RentSupplement::charge($base,$supplement);
    }

    private static function plannedAmount(PDO $db,array $contract,array $terms,string $month,string $first,string $last,
        ?string $sharedRent,?string $previousStart): string
    {
        $continuation=JanuaryRentBilling::adjustment($db,$contract,$month);
        if ($continuation) {
            $contract=$continuation['contract'];
            $terms=$continuation['terms'];
            $previousStart=null;
        }
        $billingEnd = ArchivedRentCorrection::confirmedBillingEnd($contract,$month);
        if (!$terms || !$contract['start_date'] || !$billingEnd) {
            throw new RuntimeException('Нужны подтверждённые сроки и цены аренды.',409);
        }
        HandoverQuestion::assertBillingReady($db,(int)$contract['id'],$month);
        if ($sharedRent !== null) return self::prorateSharedRent($sharedRent,array_replace($contract,['end_date'=>$billingEnd]),$first,$last);
        $openingDate = $previousStart !== null && substr($contract['start_date'],0,7) === $month
            ? $previousStart : $contract['start_date'];
        $planContract = array_replace($contract,['start_date'=>$openingDate,'end_date'=>$billingEnd]);
        if (self::changeInMonth($contract,$terms,$month)!==null) {
            // The invoice run starts at the last amendment. The comparison needs the earlier billed days too.
            $planContract['servicing_effective_date']=null;
        }
        $credit=RentReturnAdjustment::forMonth($db,$contract,$month);
        if ($credit) $terms=RentReturnAdjustment::forBilling($terms,$credit);
        $amount=BillableMonthlyPlan::calculate($planContract,$terms,[],$month)['amount'];
        if ($credit && $amount!==bcsub($credit['original'],$credit['credit'],2)) {
            throw new RuntimeException('Начисление по ставкам расходится с суммой возврата по ДС.',409);
        }
        return $amount;
    }

    /** Applied terms meet on consecutive days. A first import alone cannot establish earlier rent. */
    public static function changeInMonth(array $contract,array $terms,string $month): ?string
    {
        $date=$contract['servicing_effective_date'] ?? null;
        if (empty($contract['servicing_document_id']) || !$date || substr($date,0,7)!==$month
            || $date<=$month.'-01' || $date<=$contract['start_date']) return null;

        $previous=(new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $before=$after=false;
        foreach ($terms as $term) {
            if ($term['superseded_on']===$previous && $term['effective_date']<=$previous
                && $term['start_date']<=$previous && $term['end_date']>=$previous) $before=true;
            if ($term['effective_date']===$date && $term['start_date']<=$date && $term['end_date']>=$date
                && ($term['superseded_on']===null || $term['superseded_on']>=$date)) $after=true;
        }
        return $before && $after ? $date : null;
    }

    /** Include the old object in the month of a confirmed uninterrupted replacement. */
    private static function previousReplacementTermStart(array $contract, array $terms): ?string
    {
        $replacement = Importer::decodeExact($contract['source_json'])['ownerConfirmedReplacement'] ?? [];
        $boundary = $replacement['date'] ?? null;
        if (!$boundary || $boundary !== $contract['start_date'] || empty($replacement['from']) || empty($replacement['to'])
            || $replacement['from'] === $replacement['to']) return null;

        $previousDay = (new DateTimeImmutable($boundary))->modify('-1 day')->format('Y-m-d');
        $previousStart = null;
        $newTermExists = false;
        foreach ($terms as $term) {
            if ($term['target_kind'] !== 'physical-object' || $term['amount'] === null) continue;
            if ($term['object_id'] === (int)$replacement['to'] && $term['start_date'] === $boundary
                && $term['end_date'] >= $boundary && $term['effective_date'] <= $boundary
                && ($term['superseded_on'] === null || $term['superseded_on'] >= $boundary)) $newTermExists = true;
            if ($term['object_id'] === (int)$replacement['from'] && $term['end_date'] === $previousDay
                && $term['start_date'] !== null && $term['start_date'] <= $previousDay
                && $term['effective_date'] <= $previousDay
                && ($term['superseded_on'] === null || $term['superseded_on'] >= $previousDay)) {
                $previousStart = $previousStart === null ? $term['start_date'] : min($previousStart,$term['start_date']);
            }
        }
        return $newTermExists ? $previousStart : null;
    }

    /** A documented rate for the entire set of leased objects. */
    public static function sharedMonthlyRent(PDO $db,array $contract,array $terms): ?string
    {
        $amount = $contract['amount'] ?? null;
        if (!$terms || !$contract['start_date'] || !$contract['end_date'] || $amount === null
            || bccomp($amount, '0', 2) <= 0 || array_column($terms, 'amount') !== array_fill(0, count($terms), null)) {
            return null;
        }
        $mapping = Importer::decodeExact($contract['source_json'])['sourceLegalMapping'] ?? [];
        $allocations = $mapping['unresolvedComponentAllocation'] ?? [];
        $conditions = $mapping['sourceConditions'] ?? [];
        if (count($allocations) !== 1 || count($conditions) !== 1) return null;
        $allocation = $allocations[0];
        $condition = $allocation['condition'] ?? [];
        if (empty($condition['condition_id']) || $condition['condition_id'] !== ($conditions[0]['condition_id'] ?? null)
            || ($condition['kind'] ?? null) !== 'RENT' || ($condition['monthly_gross'] ?? null) !== $amount
            || ($condition['start'] ?? null) !== $contract['start_date'] || ($condition['end'] ?? null) !== $contract['end_date']) {
            return null;
        }
        $objects = [];
        foreach ($terms as $term) {
            if ($term['target_kind'] !== 'physical-object' || $term['start_date'] !== $contract['start_date']
                || $term['end_date'] !== $contract['end_date'] || !empty($term['superseded_on'])
                || (!empty($term['effective_date']) && $term['effective_date'] > $contract['start_date'])) {
                return null;
            }
            $objects[] = $term['object_id'];
        }
        $recorded = array_map('intval', $allocation['objects'] ?? []);
        sort($objects, SORT_NUMERIC);
        sort($recorded, SORT_NUMERIC);
        if ($objects !== $recorded) return null;

        $statement = $db->prepare('SELECT object_id FROM contract_objects WHERE contract_id=? ORDER BY object_id');
        $statement->execute([$contract['id']]);
        $current = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        return $current === $objects ? $amount : null;
    }

    private static function prorateSharedRent(string $amount, array $contract, string $first, string $last): string
    {
        $start = max($first, $contract['start_date'], $contract['servicing_effective_date'] ?? $first);
        $end = min($last, $contract['end_date']);
        if ($start > $end) return self::ZERO;
        $days = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
        return Billing::round(bcdiv(bcmul($amount, (string)$days, 12), substr($last, -2), 12));
    }

    public static function rentLines(array $source): array
    {
        return array_values(array_filter(array_merge($source['Товары'] ?? [], $source['Услуги'] ?? []), self::isRentLine(...)));
    }

    private static function isRentLine(array $line): bool
    {
        $description = (string)($line['Содержание'] ?? '');
        return (YakovlevInvoiceCoverage::hasRentLine(['Услуги'=>[$line]])
                || PhysicalRentScope::describesObject($description))
            && !preg_match('/(?<!\p{L})переменн\p{L}*\s+част\p{L}*/iu', $description);
    }

    /** Totals from the priced lines of the original, independent of ERP tariff matching. */
    public static function sourceMonths(array $source, string $total, ?string $issued = null, ?array $selectedLines = null,
        bool $withoutVat = false): array
    {
        $periods = [];
        $sum = self::ZERO;
        $included = $source['СуммаВключаетНДС'] ?? null;
        if (!is_bool($included)) throw new DomainException('Нет признака включения НДС.');
        foreach (array_merge($source['Товары'] ?? [], $source['Услуги'] ?? []) as $line) {
            $amount = YakovlevRentalSync::cents($line['Сумма'] ?? null, true);
            if (!$included) {
                $amount = bcadd($amount, YakovlevRentalSync::cents($line['СуммаНДС'] ?? null, true), 2);
            }
            $sum = bcadd($sum, $amount, 2);
            if ($selectedLines === null ? !self::isRentLine($line) : !in_array($line, $selectedLines, true)) continue;
            [$period] = YakovlevInvoiceCoverage::period(trim((string)$line['Содержание']), $issued);
            if ($withoutVat) {
                if (array_key_exists($period,$periods) && $periods[$period] === null) continue;
                try {
                    $tax = $line['СуммаНДС'] ?? null;
                    if ($tax === null && in_array($line['СтавкаНДС'] ?? null,['БезНДС','НДС0'],true)) $tax = self::ZERO;
                    $amount = bcsub($amount,YakovlevRentalSync::cents($tax,true),2);
                    if (bccomp($amount,self::ZERO,2)<0) throw new DomainException('НДС превышает сумму строки.');
                } catch (DomainException) {
                    $periods[$period] = null;
                    continue;
                }
            }
            $periods[$period] = bcadd($periods[$period] ?? self::ZERO, $amount, 2);
        }
        if (bccomp($sum, $total, 2) !== 0) throw new DomainException('Суммы строк расходятся с итогом.');
        return $periods;
    }

    private function &entry(array &$month, array $contract): array
    {
        $id = $contract['party_id'];
        $month[$id] ??= ['name'=>$contract['client'],'planned'=>[],'billed'=>[],'due'=>[]];
        return $month[$id];
    }
}
