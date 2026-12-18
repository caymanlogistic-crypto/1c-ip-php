<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{VariableExpenseInvoiceLines,VariableExpensePartTwo,VariableExpenseScope,VariableExpensesPage};

function expectHeating(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Ноябрьские строки отопления ПИК. Колонка 12 = начисление по тарифу + перерасчёт.
$receipts=[
    '203'=>['1,5542','5244,48','-1947,10','3297,38'],
    '219'=>['0,5431','1832,74','817,78','2650,52'],
    '221'=>['0,6811','2298,31','-426,95','1871,36'],
    '223'=>['0,8680','2928,93','-544,08','2384,85'],
];
$sources=[];
foreach ($receipts as $suffix=>[$quantity,$amount,$correction,$payable]) {
    $account='110505600'.$suffix;
    $text="Виды услуг\nОтопление $quantity Гкал 3374,46 $amount 0,00 0,00 $correction $payable $payable $payable $payable\nВсего к оплате за Услуги";
    $rows=VariableExpenseInvoiceLines::fromLayout('pik',$text,str_replace(',','.',$amount),str_replace(',','.',$correction),true);
    expectHeating(bcadd($rows[0]['amount'],$rows[0]['correction'],2)===str_replace(',','.',$payable),'Reconcile exact provider column 12.');
    $sources['pik:'.$account]=['account'=>$account,'pdf'=>null,'rows'=>$rows];
}
$sourcesBefore=$sources;
$templates=['heating'=>['item'=>'heating','item_name'=>'Отопление','unit'=>'Гкал']];
$offices=VariableExpensePartTwo::offices();
$quote=static function(string $office,int $before,int $days,bool $corrected=true) use($offices,$sources,$templates):array {
    $rules=array_values(array_filter($offices[$office]['rules'],static fn(array $rule):bool=>$rule['provider']==='pik'
        && in_array($rule['kind'],['main','corridor'],true)));
    $allocation=VariableExpensePartTwo::allocate($rules,$sources,$before,$days,30,$corrected?$office:null);
    expectHeating(!$allocation['needs'],'No extra reconciliation is needed for confirmed heating amounts.');
    return VariableExpensePartTwo::pricing([$office=>$allocation['lines']],$templates,[],'5.00','2026-11');
};
foreach ([
    ['406',0,30,'0.792','0.624','2210.94'],
    ['409',0,10,'0.291','0.280','992.09'],
    ['409',10,20,'0.582','0.560','1984.19'],
    ['414',0,30,'0.534','0.421','1491.68'],
] as [$office,$before,$days,$oldVolume,$volume,$gross]) {
    $old=$quote($office,$before,$days,false);
    $new=$quote($office,$before,$days);
    $line=$new['lines'][0];
    expectHeating($old['lines'][0]['quantity']===$oldVolume,"Old invoice quantity for office $office.");
    expectHeating(count($new['lines'])===1 && $line['quantity']===$volume && $line['tariff']==='3374.46'
        && !isset($line['expense_parts']) && $new['total']===$gross && $new['rounding']['allowed'],
        "Corrected heating is merged before rounding for office $office.");
}
$first=$quote('409',0,10);
$second=$quote('409',10,20);
$full=$quote('409',0,30);
expectHeating(bcadd($first['lines'][0]['quantity'],$second['lines'][0]['quantity'],3)===$full['lines'][0]['quantity'],
    'Split lease preserves the full monthly corrected volume.');
expectHeating($quote('413',0,30)===$quote('413',0,30,false),
    'The same pair of PIK receipts remains under the previously accepted rule for office 413.');
expectHeating($sources===$sourcesBefore,'The parsed primary amounts and corrections are immutable.');

$pageClass=new ReflectionClass(VariableExpensesPage::class);
$page=$pageClass->newInstanceWithoutConstructor();
$pageClass->getProperty('scope')->setValue($page,VariableExpenseScope::Second);
$group=['ready'=>true,'contract'=>['id'=>141,'party_id'=>1,'tenant'=>'ООО Учебное','number'=>'141'],
    'rooms'=>[['name'=>'406']], 'saved'=>[], 'type'=>'variable-2','invoice_total'=>'24585.09','invoice_lines'=>[['quantity'=>'0.624']],
    'invoice_rounding'=>['allowed'=>true,'expected'=>'24585.56','difference'=>'-0.47','limit'=>'5.00']];
$groups=[141=>$group];
$queue=$pageClass->getMethod('issueQueue');
$batch=['key'=>'old-batch','state'=>'finished'];
$rollback=[141=>['state'=>'rolled_back','amount'=>'24373.72']];
$html=$queue->invoke($page,'2026-11','all',$groups,$batch,$rollback,$groups,true,false,null,false)['body'];
$plain=preg_replace('/\s+/u',' ',html_entity_decode(strip_tags($html)));
expectHeating(str_contains($plain,'24 585,09 ₽') && str_contains($plain,'Готов к выпуску') && !str_contains($plain,'24 373,72 ₽'),
    'A rolled-back part-two job displays the current calculation amount in the release dialog.');
$issued=[141=>['state'=>'complete','amount'=>'24373.72','edo'=>'draft']];
$html=$queue->invoke($page,'2026-11','all',$groups,$batch,$issued,[],true,false,null,false)['body'];
$plain=preg_replace('/\s+/u',' ',html_entity_decode(strip_tags($html)));
expectHeating(str_contains($plain,'24 373,72 ₽') && str_contains($plain,'Сохранён в черновиках Диадока'),
    'A completed job retains the amount of the actual invoice.');

echo "November heating: actual tariff/corrections, four invoices, conserved volume, unchanged other office, rollback dialog OK\n";
