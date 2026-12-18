<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{DB, Menu};
use DateTimeImmutable;
use Modules\Integrations\Config;
use RuntimeException;

/** Payment summary for the fixed-rent portion of posted 1C invoices. */
final class MonthlyRentInvoiceReport
{
    private const ZERO = '0.00';
    private const MONEY = [
        'issued_amount', 'paid_amount', 'erp_without_bank_amount', 'waiting_amount', 'overdue_amount', 'review_amount',
    ];

    public static function authorize(array $actor): void
    {
        if (!MonthlyRentReconciliationPage::available($actor)) {
            throw new RuntimeException('Счета за аренду доступны бухгалтеру и администратору.',403);
        }
        Access::pagesFor([Menu::permissionPage(MonthlyRentReconciliationPage::MENU_KEY)],1,$actor);
    }

    public static function parameters(DateTimeImmutable $now): array
    {
        $first = $now->modify('first day of this month');
        return [
            'from'=>['default'=>$first->modify('-3 months')->format('Y-m'),'format'=>'YYYY-MM'],
            'to'=>['default'=>$first->modify('+1 month')->format('Y-m'),'format'=>'YYYY-MM'],
            'amount_basis'=>['default'=>'gross','values'=>['gross','net'],'optional'=>true],
        ];
    }

    public static function generate(string $today, array $parameters, array $actor): array
    {
        $months = MonthlyRentReconciliation::range($parameters['from'],$parameters['to']);
        if (($parameters['source_basis'] ?? 'legacy') === 'onec') {
            return (new OnecReports(DB::pdo(),Config::store()))->rent($months,$today,$parameters['amount_basis'] ?? 'gross');
        }
        $report = (new MonthlyRentReconciliation(DB::pdo(),Config::store()))->capture($months);
        return self::summarize($report,$today,($parameters['amount_basis'] ?? 'gross') === 'net');
    }

    public static function summarize(array $report, string $today, bool $withoutVat = false): array
    {
        $rows = $months = $issues = $invoiceIds = $included = [];
        $totals = array_fill_keys(self::MONEY,self::ZERO);
        foreach ($report['months'] as $month=>$clients) {
            $summary = array_fill_keys(self::MONEY,self::ZERO) + [
                'service_month'=>$month, 'issued_count'=>0, 'issued_before_month_count'=>0,
                'settled_count'=>0, 'waiting_count'=>0, 'overdue_count'=>0, 'review_count'=>0,
            ];
            foreach ($clients as $client) {
                foreach ($client['billed'] as $bill) {
                    $facts = $report['invoice_facts'][$bill['invoice_id']][$month] ?? [];
                    $row = self::row($month,$client['name'],$bill,$facts,$today);
                    $invoiceIds[$row['invoice_id']] = true;
                    $included[$month][$row['invoice_number']][$row['tenant']] = true;
                    $summary['issued_count']++;
                    $summary['issued_before_month_count'] += (int)$row['issued_before_month'];
                    $summary[$row['status'].'_count']++;
                    if ($row['erp_without_bank_amount'] !== self::ZERO) {
                        $issues[] = self::issue([$month],$row['tenant'],$row['invoice_number'],
                            'Сумма учтена в ERP. Связь с поступлением из выписки 1С не подтверждена.',true);
                    }
                    if (!empty($bill['payment_purpose_issue'])) {
                        $issues[] = self::issue([$month],$row['tenant'],$row['invoice_number'],
                            'Требуется сверить назначение поступления в выписке 1С.',true);
                    }
                    if ($row['review_amount'] !== self::ZERO || $row['status'] === 'review') {
                        $reason = match (true) {
                            $row['balance'] === null => 'Требуется подтвердить оплату и остаток по этому счёту.',
                            $row['due_date'] === null => 'Требуется подтвердить срок оплаты.',
                            $row['balance'] === self::ZERO => 'Требуется сверить источник погашения.',
                            default => 'Срок прошёл. ERP пока не подтвердила просрочку.',
                        };
                        $issues[] = self::issue([$month],$row['tenant'],$row['invoice_number'],$reason,true);
                    }
                    if ($withoutVat) {
                        $withVat = array_intersect_key($row,array_fill_keys([...self::MONEY,'balance'],true));
                        $row = self::withoutVat($row,$bill['net_amount'] ?? null);
                        $row['amounts_with_vat'] = $withVat;
                        if ($row['issued_amount'] === null) {
                            $issues[] = self::issue([$month],$row['tenant'],$row['invoice_number'],
                                'Сверить НДС по строкам оригинала счёта 1С.',true);
                        }
                    }
                    $rows[] = $row;
                    foreach (self::MONEY as $key) {
                        $summary[$key] = $summary[$key] === null || $row['issued_amount'] === null ? null
                            : bcadd($summary[$key],$row[$key] ?? self::ZERO,2);
                    }
                }
            }
            $months[] = $summary + ['difference'=>self::difference($summary)];
            foreach (self::MONEY as $key) {
                $totals[$key] = $totals[$key] === null || $summary[$key] === null ? null
                    : bcadd($totals[$key],$summary[$key],2);
            }
        }
        foreach ($report['issues'] as [$periods,$tenant,$number,$reason]) {
            $serviceMonths = array_values(array_filter(explode(', ',$periods),InvoicePeriods::month(...)));
            $inReport = false;
            foreach ($serviceMonths as $month) {
                $inReport = $inReport || isset($included[$month][$number][$tenant]);
            }
            $issues[] = self::issue($serviceMonths,$tenant,$number,$reason,$inReport);
        }
        usort($rows,static fn(array $a,array $b): int =>
            [$a['service_month'],$a['invoice_date'],$a['invoice_number'],$a['invoice_id']]
            <=> [$b['service_month'],$b['invoice_date'],$b['invoice_number'],$b['invoice_id']]);
        usort($issues,static fn(array $a,array $b): int =>
            [$a['service_months'][0] ?? '',$a['invoice_number'],$a['reason']]
            <=> [$b['service_months'][0] ?? '',$b['invoice_number'],$b['reason']]);
        return [
            'currency'=>'RUB', 'as_of'=>$today, 'months'=>$months, 'rows'=>$rows, 'issues'=>$issues,
            'totals'=>$totals + ['difference'=>self::difference($totals),'distinct_invoice_count'=>count($invoiceIds)],
            'coverage'=>$report['coverage'],
        ] + ($withoutVat ? ['amount_basis'=>'net'] : []);
    }

    private static function row(string $month, string $tenant, array $bill, array $facts, string $today): array
    {
        $amount = $bill['amount'];
        $balance = $bill['balance'];
        $bank = $bill['paid_from_1c'];
        $advance = $facts['advance'] ?? self::ZERO;
        if (!$bill['bank_confirmed'] && bccomp($advance,self::ZERO,2)>0) {
            $bank = bcadd($bank ?? self::ZERO,$advance,2);
        }
        // Only the part applied to this month's rent belongs in the report.
        $paid = $bank !== null ? self::upTo($bank,$amount) : null;
        $allocated = $facts['allocated'] ?? null;
        $other = self::ZERO;
        if (!$bill['bank_confirmed'] && $allocated !== null && $bill['paid_from_1c'] !== null) {
            $other = self::upTo(bcsub($allocated,$bill['paid_from_1c'],2),
                bcsub($amount,$paid ?? self::ZERO,2));
        }
        $waiting = $overdue = self::ZERO;
        $unclassified = bcsub(bcsub($amount,$paid ?? self::ZERO,2),$other,2);
        $status = 'review';
        if ($balance === self::ZERO && $unclassified === self::ZERO) {
            $status = 'settled';
        } elseif ($balance !== null && bccomp($balance,self::ZERO,2)>0) {
            if ($facts['overdue'] ?? false) {
                $overdue = $balance;
                $status = 'overdue';
            } elseif ($bill['due'] !== null && $today <= $bill['due']) {
                $waiting = $balance;
                $status = 'waiting';
            }
        }
        // Known waiting and overdue balances come from ERP. Unassigned amounts remain visible for review.
        $review = self::upTo(bcsub(bcsub($unclassified,$waiting,2),$overdue,2),$amount);
        return [
            'service_month'=>$month, 'invoice_id'=>$bill['reference'], 'invoice_number'=>$bill['number'],
            'invoice_date'=>$bill['issued'], 'contract_number'=>$bill['contract'], 'tenant'=>$tenant,
            'issued_amount'=>$amount, 'paid_amount'=>$paid, 'erp_without_bank_amount'=>$other,
            'waiting_amount'=>$waiting, 'overdue_amount'=>$overdue, 'review_amount'=>$review,
            'balance'=>$balance, 'due_date'=>$bill['due'], 'status'=>$status,
            'issued_before_month'=>substr($bill['issued'],0,7)<$month,
        ];
    }

    private static function withoutVat(array $row, ?string $net): array
    {
        $gross = $row['issued_amount'];
        if ($net === null) return array_replace($row,array_fill_keys([...self::MONEY,'balance'],null));
        if ($gross === $net) return $row;

        // Round cumulative amounts, so the net parts add up exactly to the net invoice amount.
        $halfKopeck = bcmul($gross,'0.005',5);
        $convert = static function(string $amount) use ($net,$gross,$halfKopeck): string {
            $scaled = bcmul($amount,$net,4);
            $adjusted = bccomp($amount,self::ZERO,2)<0 ? bcsub($scaled,$halfKopeck,5) : bcadd($scaled,$halfKopeck,5);
            return bcdiv($adjusted,$gross,2);
        };
        $row['issued_amount'] = $net;
        $cumulative = $converted = self::ZERO;
        foreach (array_slice(self::MONEY,1) as $key) {
            if ($row[$key] === null) continue;
            $cumulative = bcadd($cumulative,$row[$key],2);
            $next = $convert($cumulative);
            $row[$key] = bcsub($next,$converted,2);
            $converted = $next;
        }
        if ($row['balance'] !== null) {
            $row['balance'] = bcsub($net,$convert(bcsub($gross,$row['balance'],2)),2);
        }
        return $row;
    }

    private static function upTo(string $amount, string $limit): string
    {
        if (bccomp($amount,self::ZERO,2)<0) return self::ZERO;
        return bccomp($amount,$limit,2)>0 ? $limit : $amount;
    }

    private static function difference(array $summary): ?string
    {
        $difference = $summary['issued_amount'];
        if ($difference === null) return null;
        foreach (array_slice(self::MONEY,1) as $key) {
            $difference = bcsub($difference,$summary[$key],2);
        }
        return $difference;
    }

    private static function issue(array $months, string $tenant, string $number, string $reason, bool $included): array
    {
        return ['service_months'=>$months,'tenant'=>$tenant,'invoice_number'=>$number,'reason'=>$reason,'included'=>$included];
    }
}
