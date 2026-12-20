<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\VariableExpenseAnalytics;

function same(mixed $actual,mixed $expected): void
{
    if ($actual!==$expected) throw new RuntimeException('Unexpected report value: '.var_export([$actual,$expected],true));
}

$part=static function(string $ref,string $receipt,string $paid,string $balance,string $status): array {
    $supplier=['provider'=>'pik','document'=>$receipt,'received'=>true,'amount'=>'100.00',
        'adjustment'=>'5.00','payable'=>'105.00'];
    $closing=['status'=>'confirmed','realizations'=>[['reference'=>'sale-'.$ref]],'issued_invoices'=>[['reference'=>'vat-'.$ref]]];
    $row=['invoice'=>['reference'=>$ref,'state'=>'posted'],'to_bill'=>'0.00','paid'=>$paid,'balance'=>$balance,
        'collection_status'=>$status,'closing_documents'=>$closing];
    return ['data'=>['rows'=>[$row],'totals'=>['current_charges'=>'100.00','positive_adjustments'=>'5.00','negative_adjustments'=>'0.00',
        'reimbursable'=>'90.00','noncompensated'=>'15.00','allocated_charges'=>'105.00','without_compensation'=>'15.00','to_bill'=>'0.00',
        'posted'=>'90.00','posted_before_vat'=>'90.00','posted_vat'=>'4.50','paid'=>$paid,'balance'=>$balance,
        'amounts_with_vat'=>['posted'=>'94.50']],
        'invoices_complete'=>true,'ambiguous_part_count'=>0,'closing_documents'=>['confirmed_count'=>1],
        'collections'=>[],'invoice_count'=>1,'known'=>['to_bill'=>1],'incomplete'=>['suppliers'=>0,'to_bill'=>0],'missing_sources'=>[]],
        'receipts'=>[$supplier]];
};
$parts=['variable-expenses-part-one'=>$part('a','d1','90.00','0.00','paid'),
    'variable-expenses-part-two'=>$part('b','d2','20.00','70.00','overdue')];
$result=VariableExpenseAnalytics::combine($parts);
same($result['invoice_count'],2);
same($result['totals']['posted'],'180.00');
same($result['totals']['paid'],'110.00');
same($result['collections']['paid']['amount'],'110.00');
same($result['collections']['paid']['fully_paid_amount'],'90.00');
same($result['collections']['overdue'],['invoice_count'=>1,'amount'=>'70.00']);
same($result['supplier_totals']['payable'],'210.00');
same($result['totals']['allocated_charges'],'210.00');
same($result['totals']['without_compensation'],'30.00');
same($result['closing_documents']['confirmed_count'],2);
same(array_keys($result['parts']),array_keys($parts));

$parts['variable-expenses-part-two']['receipts'][0]['document']='d1';
$result=VariableExpenseAnalytics::combine($parts);
same($result['supplier_totals']['received'],1);
same($result['supplier_totals']['payable'],'105.00');
same($result['totals']['allocated_charges'],null);
same($result['totals']['posted'],'180.00');
$parts['variable-expenses-part-two']['receipts'][0]['amount']='101.00';
$result=VariableExpenseAnalytics::combine($parts);
same($result['suppliers'],[]);
same($result['supplier_totals']['charged'],null);

$parts['variable-expenses-part-two']['data']['rows'][0]['invoice']['reference']='a';
$result=VariableExpenseAnalytics::combine($parts);
same(count($result['rows']),1);
same($result['invoice_count'],null);
same($result['invoices_complete'],false);
same($result['totals']['posted'],null);
same($result['collections']['paid']['amount'],null);
same($result['closing_documents']['confirmed_count'],null);

echo "ERP expense totals, mixed payments, duplicate receipts and cross-part invoice conflict checked.\n";
