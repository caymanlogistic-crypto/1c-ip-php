<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\InvoiceScope;
use DateTimeImmutable;
use Modules\Integrations\Config;
use PDO;
use RuntimeException;

final class InvoiceBatch
{
    public const SAVE = 'invoice.save-month';
    private const REVIEW = 'Сверьте покрытие. Нужны оригинал прежнего счёта из 1С, подписанный договор или ДС и расшифровка начисления с объектами и датами.';

    public static function canSave(array $row): bool
    {
        return isset($row['token']) && ($row['documents'][0]['quote']['cycle']['policy'] ?? '') !== JanuaryRentBilling::POLICY;
    }

    public static function januaryRelease(array $row): bool
    {
        return isset($row['token']) && ($row['documents'][0]['quote']['cycle']['policy'] ?? '') === JanuaryRentBilling::POLICY;
    }

    public static function contracts(PDO $db,bool $byParty=false): array
    {
        $rows = $db->query('SELECT c.* FROM contracts c'.($byParty?' JOIN parties p ON p.id=c.party_id':'')
            ." WHERE c.status IN ('active','reconciling') AND ".ContractDraft::visibleSql()
            .' ORDER BY '.($byParty?'p.name,p.id,CAST(c.number AS UNSIGNED),':'').'c.number,c.id')->fetchAll();
        $visible = [];
        foreach ($rows as $contract) {
            try {
                Access::pages(Access::statusPages($contract['status']));
            } catch (RuntimeException $error) {
                if ($error->getCode() === 403) continue;
                throw $error;
            }
            $visible[] = $contract;
        }
        return $visible;
    }

    public static function archiveHistory(PDO $db, array $contracts): array
    {
        $contracts = array_filter($contracts,PhysicalRentScope::contract(...));
        if (!$contracts) return [];
        $parties = array_unique(array_column($contracts,'party_id'));
        $query = $db->prepare('SELECT id,source_json FROM parties WHERE id IN ('.implode(',',array_fill(0,count($parties),'?')).')');
        $query->execute(array_values($parties));
        $partySources = $query->fetchAll(PDO::FETCH_KEY_PAIR);
        $partyRefs = [];
        foreach ($contracts as $contract) {
            $partyRefs[(int)$contract['id']] = InvoiceContractAssignment::partyRef([
                'party_source'=>$partySources[$contract['party_id']] ?? '{}',
            ]);
        }
        $bindings = InvoiceContractAssignment::contractBindings($db);
        $assignments = InvoiceContractAssignment::index($db);
        $today = (new DateTimeImmutable('today',new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
        $index = [];
        $rolledBack=RentInvoiceRelease::rolledBackReferences($db);
        foreach ((new MonthlyInvoiceArchive($db,Config::store()))->rows() as $invoice) {
            if ($invoice['status'] !== 'Проведён' || $invoice['document_date'] > $today || $invoice['periods'] === []
                || isset($rolledBack[$invoice['reference']])) continue;
            $id = InvoiceContractAssignment::resolveContractId($invoice,$bindings,$assignments);
            if (!isset($partyRefs[$id]) || $invoice['party_ref'] !== $partyRefs[$id]) continue;
            $index[$id][$invoice['reference']] = $invoice;
        }
        return $index;
    }

    public static function archivedInvoices(PDO $db, array $contracts, string $period, ?array $history = null): array
    {
        $quarter = array_fill_keys(InvoiceCycle::quarter($period), true);
        $index = [];
        foreach ($history ?? self::archiveHistory($db,$contracts) as $id=>$invoices) {
            foreach ($invoices as $reference=>$invoice) {
                $months = array_intersect_key($invoice['periods'] ?? [],$quarter);
                if (!$months) continue;
                $linked = array_filter(InvoiceContractAssignment::invoiceMatches($db,$reference),
                    static fn(array $local): bool => (int)$local['contract_id'] === $id && $local['status'] !== 'revoked'
                        && MonthlyInvoiceArchive::matchesInvoice($invoice,$local));
                $local=count($linked)===1 ? reset($linked) : null;
                $verified=$local ? Importer::decodeExact($local['source_json'])['regular_invoice']['verified_onec'] ?? [] : [];
                $index[$id][$reference] = [
                    'id'=>$local ? (int)$local['id'] : null,
                    'number'=>$invoice['number'], 'issued'=>$invoice['document_date'],
                    'periods'=>$months, 'kind'=>'Аренда', 'due'=>null, 'archived'=>true,
                    'issued_in_erp'=>($verified['reference'] ?? null)===$reference && ($verified['number'] ?? null)===$invoice['number'],
                ];
            }
        }
        return $index;
    }

    public static function externalInvoice(array $invoice): bool
    {
        return !empty($invoice['archived']) && empty($invoice['issued_in_erp']);
    }

    public static function issuedLabel(array $invoice): string
    {
        $external=self::externalInvoice($invoice);
        $text='Выставлен счёт '.$invoice['number'].' от '.Documents::dateText($invoice['issued'])
            .($external ? ' · напрямую в 1С' : '');
        return '<span class="registry-ui-status '.($external?'registry-ui-system':'registry-ui-success').'">'.\App\View::e($text).'</span>';
    }

    public static function row(PDO $db, array $contract, string $period, array $archived, ?array $history = null,
        ?string $issued = null): array
    {
        $id = (int)$contract['id'];
        $cycle = InvoiceCycle::read($db,$id,$period);
        $mode = $cycle['mode'] ?? '';
        $january = $period === JanuaryRentBilling::PERIOD && PhysicalRentScope::contract($contract);
        $quarterly = $mode === 'quarterly' && !$january;
        $months = $quarterly ? InvoiceCycle::quarter($period) : [$period];
        $row = ['contract'=>$contract,'cycle'=>$cycle,'mode'=>$mode,'months'=>$months,'documents'=>[],
            'existing'=>[],'question'=>null,'preparation'=>null,'estimate'=>null];

        $history ??= self::archiveHistory($db,[$contract])[$id] ?? [];
        [$existing,$review,$unresolved] = self::history($db,$contract,$months,$history);
        $monthKeys = array_fill_keys($months,true);
        $archivedForPeriod = [];
        foreach ($archived as $invoice) {
            $covered = array_intersect_key($invoice['periods'],$monthKeys);
            if (!$covered) continue;
            $invoice['amount'] = array_reduce($covered,static fn(string $sum,string $amount): string=>bcadd($sum,$amount,2),'0.00');
            $invoice['periods'] = array_keys($covered);
            if ($invoice['id'] !== null) {
                if (isset($existing[$invoice['id']])) $invoice['due'] = $existing[$invoice['id']]['due'];
                $existing[$invoice['id']] = $invoice;
            } else {
                $archivedForPeriod[] = $invoice;
            }
        }
        $existing = array_values($existing);
        array_push($existing,...$archivedForPeriod);
        $row['existing'] = $existing;
        if ($existing) return array_replace($row,['question'=>'Выбранный период уже покрыт полностью или частично. Откройте выставленный счёт.']);
        if ($january && JanuaryRentBilling::endedBeforeJanuary($contract))
            return array_replace($row,['question'=>'Договор расторгнут до января.']);
        if ($review) {
            $question=$january
                ? ($unresolved ? 'В архиве 1С не подтверждён период счёта '.implode(', ',array_slice($unresolved,0,3)).'.'
                    : 'В архиве 1С отсутствуют оригиналы прежних счетов по договору.')
                : $review.' '.self::REVIEW;
            return array_replace($row,['question'=>$question,'unconfirmed_history'=>$unresolved]);
        }
        try {
            FixedRentInvoiceHistory::assertArchiveAvailable($history,$months);
        } catch (RuntimeException $error) {
            if ($error->getCode()!==409) throw $error;
            return array_replace($row,['question'=>$error->getMessage()]);
        }
        $last = (new DateTimeImmutable($months[count($months)-1].'-01'))->format('Y-m-t');
        if (($contract['start_date'] && $contract['start_date'] > $last)
            || ($contract['end_date'] && $contract['end_date'] < $months[0].'-01'))
            return array_replace($row,['question'=>'Выбранный период вне срока аренды.']);
        if ($mode === 'self') return array_replace($row,['question'=>'Подтверждена самостоятельная оплата. Счёт в пакет не входит.']);

        $facts = LeasePaymentTerms::facts($db,$id);
        if (($facts['decision']['decision'] ?? '') === 'self')
            return array_replace($row,['question'=>'Подтверждена самостоятельная оплата. Счёт в пакет не входит.']);
        if ($january) {
            $issued ??= (new DateTimeImmutable('today',new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
            try {
                $quote = JanuaryRentBilling::quote($db,$contract,$issued,$history,$facts);
            } catch (RuntimeException $error) {
                if ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) throw $error;
                return array_replace($row,['question'=>$error->getMessage()]);
            }
            $row['mode'] = 'monthly';
            $row['preparation'] = $quote['preparation'];
            $row['documents'][] = ['periods'=>$months,'quote'=>$quote];
            $row['token'] = InvoiceCycle::revision([(int)$contract['version'],$id,$period,$row['documents']]);
            return $row;
        }
        $preparation = PaymentDayCalendar::preparation($months[0]);
        $row['preparation'] = $preparation;
        $issued = $preparation['date'] ?? (new DateTimeImmutable($months[0].'-01'))->modify('-1 month')->format('Y-m-17');
        $documents = $quarterly ? ($cycle['documents'] ?? []) : [['periods'=>$months,'due'=>null]];
        if (!$documents) return array_replace($row,['question'=>'Подтвердите число счетов, месяцы покрытия и срок каждого квартального счёта.']);
        $pending = [];
        foreach ($documents as $document) {
            $quotes = [];
            foreach ($document['periods'] as $month) {
                try {
                    InitialInvoice::assertBeyondInitial($db,$contract,$month,$facts);
                    $quote = RegularInvoice::preview($db,$contract,$month,$issued,0,true,$document['due'],$history);
                } catch (RuntimeException $error) {
                    if ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) throw $error;
                    $pending[] = $error->getMessage();
                    continue;
                }
                if (isset($quote['amount'])) $row['estimate'] = $quote;
                if (empty($quote['token'])) {
                    $pending[] = $quote['questions'][0] ?? 'Сверьте существующее начисление.';
                    continue;
                }
                unset($quote['token'],$quote['number']);
                $quotes[] = $quote;
            }
            if (count($quotes) !== count($document['periods'])) continue;
            $combined = self::combine($contract,$quotes,$document);
            if (isset($combined['question'])) {
                $pending[] = $combined['question'];
                continue;
            }
            $row['documents'][] = ['periods'=>$document['periods'],'quote'=>$combined];
        }
        if (!$mode && ($facts['decision']['decision'] ?? '') !== 'invoice')
            $pending[] = 'Подтвердите по договору или переписке помесячный либо квартальный порядок и число счетов.';
        if (isset($preparation['question'])) $pending[] = $preparation['question'];
        if ($pending) return array_replace($row,['question'=>implode(' ',array_unique($pending))]);

        foreach ($row['documents'] as &$document) {
            $document['quote']['preparation'] = $preparation;
            $document['quote']['cycle'] = ['mode'=>$mode ?: 'monthly','confirmed'=>$cycle,'periods'=>$document['periods']];
        }
        unset($document);
        $row['token'] = InvoiceCycle::revision([(int)$contract['version'],$id,$period,$row['documents']]);
        return $row;
    }

    private static function history(PDO $db, array $contract, array $months, array $archive): array
    {
        $id = (int)$contract['id'];
        $first = $months[0].'-01';
        $last = (new DateTimeImmutable(end($months).'-01'))->format('Y-m-t');
        $existing = [];
        foreach ($months as $month) {
            foreach (RegularInvoice::existing($db,$id,$month) as $invoice) $existing[(int)$invoice['id']] = $invoice;
        }
        $review = null;
        $unresolved = [];
        try {
            MonthlyBilling::assertCoverageReady($db,$id,$archive,count($months)===1?$months[0]:null);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'IMPORTED_COVERAGE_REVIEW_REQUIRED') throw $error;
            $review = 'По импортированному договору покрытие не подтверждено.';
        }
        $query = $db->prepare("SELECT id,contract_id,number,kind,period,amount,issued,due,source_json FROM invoices
            WHERE contract_id=? AND status<>'revoked' AND kind<>'Обеспечительный платёж' ORDER BY id"
            .($db->inTransaction() ? ' FOR UPDATE' : ''));
        $query->execute([$id]);
        $intervals = $db->prepare('SELECT start_date,end_date FROM invoice_coverage WHERE invoice_id=?');
        foreach ($query->fetchAll() as $invoice) {
            $invoiceId = (int)$invoice['id'];
            $scope = InvoiceScope::read($db,$invoiceId);
            if (($scope['classification'] ?? '') === 'NOT_RENTAL_SECURITY' && $scope['availability'] === 'KNOWN' && !$scope['runtime_hold']) continue;
            if ($scope !== null && ($scope['availability'] !== 'KNOWN' || $scope['runtime_hold'] || $scope['classification'] !== 'RENTAL')) {
                $unresolved[] = $invoice['number'];
                continue;
            }
            $intervals->execute([$invoiceId]);
            $parts = $scope['coverage'] ?? $intervals->fetchAll();
            if (!$parts) {
                // The exact posted original may prove an old period omitted by the legacy ERP card.
                $original=$months===[JanuaryRentBilling::PERIOD] && $scope===null
                    ? FixedRentInvoiceHistory::storedOriginal($invoice,$archive) : null;
                $historical=$months===[JanuaryRentBilling::PERIOD] && $scope===null
                    && ($original ? FixedRentInvoiceHistory::outsidePeriod($original,$months[0])
                        : FixedRentInvoiceHistory::historicalSourceOutsidePeriod($invoice,$months[0]));
                if (!$historical) $unresolved[] = $invoice['number'];
            }
            foreach ($parts as $part) {
                if ($part['start_date'] <= $last && $part['end_date'] >= $first)
                    $existing[$invoiceId] = array_diff_key($invoice,['source_json'=>true]);
            }
        }
        if ($unresolved) $review = trim($review.' Не подтверждены интервалы по счетам '.implode(', ',array_slice($unresolved,0,3))
            .(count($unresolved)>3 ? ' и другим.' : '.'));
        return [$existing,$review,$unresolved];
    }

    private static function combine(array $contract, array $quotes, array $document): array
    {
        $first = $quotes[0];
        if (count($quotes) === 1) return array_replace($first,['due'=>$document['due'] ?? $first['due']]);

        $coverage = [];
        $amount = '0.00';
        $vat = null;
        foreach ($quotes as $quote) {
            if (isset($quote['billing']['invoice_targets']) || $quote['vat_rate'] !== $first['vat_rate']
                || $quote['billing']['objects'] !== $first['billing']['objects'])
                return ['question'=>'Сверьте предметы начисления и НДС. Эти месяцы нельзя объединить в один счёт автоматически.'];
            foreach ($quote['billing']['coverage'] as $line) {
                $object = $line['object_id'];
                if (isset($coverage[$object])
                    && (new DateTimeImmutable($coverage[$object]['end_date']))->modify('+1 day')->format('Y-m-d') !== $line['start_date'])
                    return ['question'=>'Покрытие месяцев прерывается. Сверьте согласованный состав квартальных счетов.'];
                $coverage[$object] = ['object_id'=>$object,'start_date'=>$coverage[$object]['start_date'] ?? $line['start_date'],
                    'end_date'=>$line['end_date']];
            }
            $amount = bcadd($amount,$quote['amount'],2);
            if (isset($quote['vat_amount'])) $vat = bcadd($vat ?? '0.00',$quote['vat_amount'],2);
        }
        $start = $document['periods'][0];
        $end = $document['periods'][count($document['periods'])-1];
        $scope = array_values($coverage);
        $first['billing']['coverage'] = $scope;
        $first['billing']['amount'] = $amount;
        $first['billing']['key'] = $contract['id'].':quarter:'.$start.':'.$end.':'.InvoiceCycle::revision($scope);
        $first['amount'] = $amount;
        $first['due'] = $document['due'];
        $first['purpose'] = 'Арендная плата за '.implode(', ',$document['periods']).' по договору № '.$contract['number']
            .' от '.Documents::dateText($contract['document_date']).'.';
        if ($vat !== null && $first['vat_rate'] !== null)
            $first['purpose'] .= ' В том числе НДС '.$first['vat_rate'].' % — '.Documents::amountText($vat).' ₽.';
        $first['rates'] = array_column($quotes,'source');
        $first['report_charges'] = array_merge(...array_column($quotes,'report_charges'));
        return $first;
    }

    public static function save(PDO $db, array $actor, array $input,?RentInvoiceRelease $release=null): array
    {
        RegularInvoice::requireAccess(2);
        $period = RegularInvoice::period((string)($input['period'] ?? ''));
        $choices = $input['choices'] ?? [];
        if (!is_array($choices) || !$choices || count($choices)>250 || ($input['confirmed'] ?? '') !== '1')
            throw new RuntimeException('Выберите разрешённые позиции и подтвердите сохранение.',422);
        ksort($choices,SORT_NUMERIC);
        $contracts = [];
        foreach ($choices as $id=>$token) {
            if (!is_int($id) || $id<1 || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token))
                throw new RuntimeException('Проверьте выбранные позиции.',422);
            RegularInvoice::contract($id);
            $contracts[$id] = Service::get($db,'contracts',$id);
        }
        if ($period===JanuaryRentBilling::PERIOD && isset($input['mode'])) {
            if (RentInvoiceRelease::busy($db)) throw new RuntimeException('Выпуск или откат уже выполняется.',409);
            $mode=(string)$input['mode'];
            // Same order as the contracts in the release window, including all agreements of a selected counterparty.
            $ordered=array_column(self::contracts($db,true),'id');
            $contracts=array_replace(array_intersect_key(array_flip($ordered),$contracts),$contracts);
            $contracts=RentInvoiceRelease::selection($contracts,$mode,(int)($input['party']??0));
            if (!$contracts) throw new RuntimeException($mode==='five'?'Для пробы нужны пять готовых контрагентов.':'Выберите готового контрагента.',409);
        }
        $history = self::archiveHistory($db,$contracts);
        $archived = self::archivedInvoices($db,$contracts,$period,$history);
        $plan = [];
        foreach ($contracts as $id=>$contract) {
            $row = self::row($db,$contract,$period,$archived[$id] ?? [],$history[$id] ?? [],$release?->issued());
            $token = $choices[$id];
            if (!isset($row['token']) || !hash_equals($row['token'],$token))
                throw new RuntimeException('Договор № '.$contract['number'].': '.($row['question'] ?? 'изменились условия расчёта.')
                    .' Обновите предпросмотр. Пакет не сохранён.',409);
            $plan[] = $row;
        }
        FixedRentInvoiceHistory::assertCurrentBatch($db,$plan);
        $january=array_filter($plan,self::januaryRelease(...));
        if ($january) {
            if (count($january)!==count($plan)) throw new RuntimeException('Выберите только позиции выпуска январских счетов.',409);
            $release ??= new RentInvoiceRelease($db);
            $ids=[];
            foreach ($plan as $row) $ids[]=$release->reserve($row);
            return RentInvoiceRelease::commandResult($ids,$actor,$input['command_key'] ?? '');
        }
        $ids = [];
        $total = '0.00';
        foreach ($plan as $row) {
            foreach ($row['documents'] as $document) {
                $quote = $document['quote'];
                $ids[] = RegularInvoice::issue($db,$actor,$row['contract'],$quote,$document['periods'],$input['command_key']);
                $total = bcadd($total,$quote['amount'],2);
            }
        }
        return ['invoice_ids'=>$ids,'total'=>$total,
            'message'=>'Сохранено счетов: '.count($ids).'. Сумма '.Documents::amountText($total).' ₽.'];
    }
}
