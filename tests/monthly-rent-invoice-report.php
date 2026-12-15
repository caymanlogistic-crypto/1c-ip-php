<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{MonthlyRentInvoiceReport,MonthlyRentReconciliation};

function same(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected report value: '.var_export([$actual,$expected],true));
    }
}

$invoice = static function(string $number, int $id, array $fields=[]): array {
    return $fields + [
        'invoice_id'=>$id, 'reference'=>'1c-'.$number, 'number'=>$number, 'contract'=>'Учебный договор',
        'issued'=>'2026-10-25', 'amount'=>'100.00', 'paid_from_1c'=>'0.00',
        'balance'=>'100.00', 'due'=>'2026-12-20', 'bank_confirmed'=>false,
    ];
};
$bankSettled = ['paid_from_1c'=>'100.00','balance'=>'0.00','bank_confirmed'=>true];
$report = [
    'months'=>[
        '2026-11'=>[['name'=>'Учебный арендатор','billed'=>[
            $invoice('1',101,$bankSettled),
            $invoice('2',102,['paid_from_1c'=>'70.00','balance'=>'30.00']),
            $invoice('3',103,['paid_from_1c'=>'40.00','balance'=>'60.00','due'=>'2026-11-25']),
            $invoice('4',104,['paid_from_1c'=>null,'balance'=>null,'due'=>null]),
            $invoice('5',105,['balance'=>'0.00']),
            $invoice('6',106,['paid_from_1c'=>'99.97','balance'=>'0.03','due'=>'2026-11-25']),
            $invoice('7',107,['paid_from_1c'=>'80.00','balance'=>'0.00']),
        ]]],
        '2026-12'=>[['name'=>'Учебный арендатор','billed'=>[$invoice('1',101,$bankSettled)]]],
    ],
    'invoice_facts'=>[
        103=>['2026-11'=>['allocated'=>'40.00','overdue'=>true]],
        105=>['2026-11'=>['allocated'=>'100.00']],
        107=>['2026-11'=>['allocated'=>'80.00','advance'=>'20.00']],
    ],
    'issues'=>[
        ['2026-11','Учебный арендатор','4','Требуется подтвердить срок оплаты.'],
        ['2026-12','Учебный арендатор','8','Требуется подтвердить договор.'],
    ],
    'coverage'=>['invoices'=>null,'bank'=>null],
];

$data = MonthlyRentInvoiceReport::summarize($report,'2026-12-13');
[$november,$december] = $data['months'];
same($november['issued_count'],7);
same($november['issued_before_month_count'],7);
same($november['issued_amount'],'700.00');
same($november['paid_amount'],'409.97');
same($november['erp_without_bank_amount'],'100.00');
same($november['waiting_amount'],'30.00');
same($november['overdue_amount'],'60.00');
same($november['review_amount'],'100.03');
same($november['settled_count'],3);
same($november['waiting_count'],1);
same($november['overdue_count'],1);
same($november['review_count'],2);
same($november['difference'],'0.00');
same($december['issued_amount'],'100.00');
same($data['totals']['issued_amount'],'800.00');
same($data['totals']['distinct_invoice_count'],7);
same($data['totals']['difference'],'0.00');
same(array_column($data['rows'],'status'),['settled','waiting','overdue','review','settled','review','settled','settled']);
same($data['rows'][3]['paid_amount'],null);
same($data['rows'][3]['balance'],null);
same($data['issues'][count($data['issues'])-1]['included'],false);

$netReport = $report;
foreach ($netReport['months'] as &$clients) {
    foreach ($clients[0]['billed'] as &$bill) $bill['net_amount'] = '95.24';
    unset($bill);
}
unset($clients);
$netReport['months']['2026-12'][0]['billed'][0]['net_amount'] = '100.00';
$net = MonthlyRentInvoiceReport::summarize($netReport,'2026-12-13',true);
same($net['amount_basis'],'net');
same($net['totals']['issued_amount'],'766.68');
same($net['totals']['difference'],'0.00');
same(array_column($net['rows'],'status'),array_column($data['rows'],'status'));
same($net['rows'][0]['paid_amount'],'95.24');
same($net['rows'][1]['waiting_amount'],'28.57');
same($net['rows'][1]['balance'],'28.57');
same($net['rows'][2]['overdue_amount'],'57.14');
same($net['rows'][3]['paid_amount'],null);
same($net['rows'][3]['review_amount'],'95.24');
same($net['rows'][4]['erp_without_bank_amount'],'95.24');
same($net['rows'][5]['review_amount'],'0.03');
same($net['rows'][7]['paid_amount'],'100.00');
same($net['rows'][0]['amounts_with_vat']['paid_amount'],'100.00');
same($net['rows'][3]['amounts_with_vat']['paid_amount'],null);
same(isset($data['rows'][0]['amounts_with_vat']),false);
same(isset($net['totals']['amounts_with_vat']),false);

unset($netReport['months']['2026-11'][0]['billed'][0]['net_amount']);
$incomplete = MonthlyRentInvoiceReport::summarize($netReport,'2026-12-13',true);
same($incomplete['totals']['issued_amount'],null);
same($incomplete['totals']['difference'],null);
same($incomplete['months'][1]['issued_amount'],'100.00');
same($incomplete['rows'][0]['issued_amount'],null);
same($incomplete['rows'][0]['amounts_with_vat']['issued_amount'],'100.00');
same(in_array('Сверить НДС по строкам оригинала счёта 1С.',array_column($incomplete['issues'],'reason'),true),true);

$lines = [
    ['Содержание'=>'Аренда офиса за ноябрь 2026 г.','Сумма'=>'105.00','СуммаНДС'=>'5.00'],
    ['Содержание'=>'Аренда офиса за декабрь 2026 г.','Сумма'=>'120.00','СуммаНДС'=>'20.00'],
    ['Содержание'=>'Аренда офиса за декабрь 2026 г.','Сумма'=>'30.00','СтавкаНДС'=>'БезНДС'],
];
$source = ['СуммаВключаетНДС'=>true,'Услуги'=>$lines];
same(MonthlyRentReconciliation::sourceMonths($source,'255.00','2026-10-25',$lines,true),
    ['2026-11'=>'100.00','2026-12'=>'130.00']);
$incompleteLines = $lines;
unset($incompleteLines[1]['СуммаНДС']);
$incompleteLines[1]['СтавкаНДС'] = 'НДС20';
$incompleteSource = ['СуммаВключаетНДС'=>true,'Услуги'=>$incompleteLines];
same(MonthlyRentReconciliation::sourceMonths($incompleteSource,'255.00','2026-10-25',$incompleteLines,true),
    ['2026-11'=>'100.00','2026-12'=>null]);
$lines[0]['Сумма'] = '100.00';
$lines[1]['Сумма'] = '100.00';
$lines[2]['СуммаНДС'] = '0.00';
$source = ['СуммаВключаетНДС'=>false,'Услуги'=>$lines];
same(MonthlyRentReconciliation::sourceMonths($source,'255.00','2026-10-25',$lines,true),
    ['2026-11'=>'100.00','2026-12'=>'130.00']);

$parameters = MonthlyRentInvoiceReport::parameters(new DateTimeImmutable('2026-12-31T12:00:00+03:00'));
same([$parameters['from']['default'],$parameters['to']['default']],['2026-09','2027-01']);
try {
    MonthlyRentInvoiceReport::authorize(['role'=>'manager']);
    throw new LogicException('A manager could read the report.');
} catch (RuntimeException $error) {
    same($error->getCode(),403);
}

echo "Monthly rent invoice report checks passed.\n";
