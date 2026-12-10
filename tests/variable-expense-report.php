<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\{Config,Support,YakovlevImport};
use Modules\Rental\{Importer,VariableExpenseReport};

function expectExpense(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db=DB::pdo();
$schema=$db->query('SELECT DATABASE()')->fetchColumn();
$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
expectExpense(PHP_SAPI==='cli' && preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$schema)===1
    && $db->query('SELECT CURRENT_USER()')->fetchColumn()===$schema.'@127.0.0.1' && $receipt['database']===$schema
    && str_replace('\\','/',$receipt['app_root'])===str_replace('\\','/',APP_ROOT)
    && $receipt['isolated_test_data'] && !getenv('APP_STAND') && !getenv('IPPHP_ALLOW_EXTERNAL'),'Verified local copy required');

$store=Config::store();
$db->beginTransaction();
try {
    $writeArchive=static function(string $kind,array $document,string $number,string $date,string $amount) use ($db,$store): void {
        $raw=Support::json(['fields'=>['record'=>$document]]);
        $db->prepare("INSERT INTO external_documents(id,provider,source_id,account_id,document_date,number,title,amount,status,
            raw_sha256,raw_path,batch_id) VALUES(?,?,?,?,?,?,'Учебный документ',?,'Проведён',?,?,?)")
            ->execute([Support::uuid(),YakovlevImport::PROVIDER,$kind.':'.$document['Ref_Key'],$kind,$date,$number,$amount,
                hash('sha256',$raw),$store->put('raw',$raw),Support::uuid()]);
    };
    $scope=['kind'=>'yakovlev-bank','from'=>'2026-12-01','to'=>'2026-12-10'];
    $db->prepare("INSERT INTO integration_runs(id,provider,operation,request_key,actor_id,revision,fingerprint,status,coverage_json,finished_at)
        VALUES(?,?,'yakovlev-load',?,0,1,?,'success',?,'2026-12-10 12:00:00')")
        ->execute([Support::uuid(),YakovlevImport::PROVIDER,Support::uuid(),str_repeat('a',64),Importer::json(['scope'=>$scope])]);

    $currency=Support::uuid();
    $party=Support::uuid();
    $org=['Организация_Key'=>YakovlevImport::ORGANIZATION,'Posted'=>true,'DeletionMark'=>false,
        'ВалютаДокумента_Key'=>$currency,'Контрагент_Key'=>$party];
    $first=Support::uuid();
    $second=Support::uuid();
    $outside=Support::uuid();
    $orphan=Support::uuid();
    $writeArchive('invoices',$org+['Ref_Key'=>$first,'Number'=>'АЯИП-009901','СуммаДокумента'=>'600.00'],
        'АЯИП-009901','2026-12-09','600.00');
    $writeArchive('invoices',$org+['Ref_Key'=>$second,'Number'=>'АЯИП-009902','СуммаДокумента'=>'900.00'],
        'АЯИП-009902','2026-12-09','900.00');
    $writeArchive('invoices',$org+['Ref_Key'=>$outside,'Number'=>'АЯИП-009904','СуммаДокумента'=>'25.00'],
        'АЯИП-009904','2026-12-09','25.00');
    $payment=static fn(string $ref,string $sum,string $purpose): array=>$org+[
        'Ref_Key'=>Support::uuid(),'ВидОперации'=>'ОплатаПокупателя','НазначениеПлатежа'=>$purpose,
        'РасшифровкаПлатежа'=>[['СчетНаОплату_Key'=>$ref,'LineNumber'=>'1','СуммаПлатежа'=>$sum,
            'СуммаВозврата'=>'0.00','СуммаВзаиморасчетов'=>$sum]],
    ];
    $combined=$payment($first,'150.00','Оплата по счёту № 9901 и счёту № 9904');
    $combined['РасшифровкаПлатежа'][]=['СчетНаОплату_Key'=>$outside,'LineNumber'=>'2',
        'СуммаПлатежа'=>'25.00','СуммаВозврата'=>'0.00','СуммаВзаиморасчетов'=>'25.00'];
    $writeArchive('bank_in',$combined,'1','2026-12-10','175.00');
    $writeArchive('bank_in',$payment($second,'900.00','Оплата по счёту № 9902'),'2','2026-12-10','900.00');

    $group=static fn(string $number,array $days,string $cost,string $planned): array=>[
        'contract'=>['number'=>$number,'tenant'=>'Проверочный арендатор'],'rooms'=>['Объект А'=>['days'=>$days]],
        'ready'=>true,'basis'=>'fixture','saved'=>[],'compensation_total'=>$cost,'invoice_total'=>$planned,
    ];
    $source=static fn(string $amount,?string $adjustment,string $payable): array=>[
        'amount'=>$amount,'adjustment'=>$adjustment,'payable'=>$payable,'received'=>true,
    ];
    $registry=['summary'=>['noncompensated_total'=>'440.00'],'rooms'=>[
        'Объект А'=>['occupancy'=>'rented','sources'=>['pik'=>$source('1000.00','100.00','1200.00'),
            'mosvodokanal'=>$source('300.00','-30.00','170.00')]],
        'Объект Б'=>['occupancy'=>'vacant','sources'=>['pik'=>$source('400.00',null,'400.00')]],
    ],'groups'=>[
        1=>$group('140',range(1,4),'400.00','600.00'), 2=>$group('162',range(5,30),'700.00','900.00'),
        3=>$group('171',[1,3],'200.00','230.00'), 4=>$group('172',[5,6],'60.00','67.00'),
    ]];
    $job=static fn(string $key,string $number,string $amount,string $edo): array=>[
        'key'=>$key,'amount'=>$amount,'state'=>'complete','invoice'=>['number'=>$number,'date'=>'2026-12-09'],'edo'=>$edo,
    ];
    $batch=['jobs'=>[1=>$job($first,'АЯИП-009901','600.00','draft'),
        2=>$job($second,'АЯИП-009902','900.00','manual_pdf'),4=>$job($orphan,'АЯИП-009903','66.00','draft')]];
    $report=VariableExpenseReport::read($db,$registry,$batch,'2026-12-10');
    expectExpense($report['providers']['pik']['expected']===2
        && $report['providers']['pik']['charged']==='1400.00'
        && $report['providers']['pik']['payable']==='1600.00'
        && $report['providers']['mosvodokanal']['net']==='270.00'
        && $report['noncompensated']==='440.00','Supplier receipts counted once with the approved unreimbursable amount');
    expectExpense($report['rows'][1]['balance']==='450.00'
        && $report['rows'][1]['payment_state']==='Оплачен частично'
        && $report['rows'][2]['balance']==='0.00' && $report['rows'][2]['payment_state']==='Оплачен',
        'Partials and full payments are recorded using the exact posted invoice identity');
    expectExpense($report['rows'][1]['invoice']['delivery']==='Черновик Диадока создан'
        && $report['rows'][4]['balance']===null && $report['rows'][4]['paid']===null
        && $report['rows'][4]['difference']==='1.00' && $report['totals']['posted']==='1566.00'
        && $report['totals']['to_bill']==='230.00' && $report['totals']['paid']==='1050.00',
        'Delivery, unbilled cost, known payments and unresolved balances remain separate');
    $offline=$registry;
    unset($offline['groups'][4]['invoice_total']);
    $withoutInvoiceCalculation=VariableExpenseReport::read($db,$offline,$batch,'2026-12-10');
    expectExpense($withoutInvoiceCalculation['rows'][4]['difference']===null
        && $withoutInvoiceCalculation['rows'][4]['reimbursable']==='60.00'
        && $withoutInvoiceCalculation['rows'][4]['invoice']['amount']==='66.00',
        'The supplier share and a posted invoice are different bases when there is no invoice calculation');
    $late=VariableExpenseReport::read($db,$registry,$batch,'2026-12-11');
    expectExpense($late['rows'][1]['balance']===null && $late['rows'][1]['paid']==='150.00'
        && $late['rows'][2]['balance']===null && $late['rows'][2]['paid']==='900.00',
        'Do not claim a current residual when the bank coverage ends earlier');
    $writeArchive('bank_in',$payment($first,'20.00','Оплата по счёту № 9910'),'3','2026-12-10','20.00');
    $batch['jobs'][2]['state']='rolled_back';
    $review=VariableExpenseReport::read($db,$registry,$batch,'2026-12-10');
    expectExpense($review['rows'][1]['balance']===null && $review['rows'][1]['payment_state']==='Проверить поступление или возврат'
        && $review['rows'][2]['invoice']['state']==='cancelled' && $review['rows'][2]['to_bill']==='900.00',
        'Do not count rolled-back invoices or show a conclusive balance for an ambiguous payment');
    $batch['jobs'][2]=$batch['jobs'][1];
    $duplicate=VariableExpenseReport::read($db,$registry,$batch,'2026-12-10');
    expectExpense($duplicate['rows'][1]['invoice']['state']==='review' && $duplicate['rows'][2]['invoice']['state']==='review'
        && $duplicate['totals']['posted']==='66.00','Do not count the same invoice twice');
    $onlyUnlinked=VariableExpenseReport::read($db,$registry,['jobs'=>[4=>$job($orphan,'АЯИП-009903','66.00','draft')]],'2026-12-10');
    $summary=(new ReflectionMethod(\Modules\Rental\VariableExpenseReportPage::class,'totals'))->invoke(null,$onlyUnlinked);
    expectExpense($onlyUnlinked['known']['paid']===0 && $onlyUnlinked['known']['balance']===0
        && $onlyUnlinked['incomplete']['paid']===1 && $onlyUnlinked['incomplete']['balance']===1
        && preg_match('/Подтверждённые оплаты<\/span><span[^>]*>— · требуется сверка/u',$summary)===1
        && preg_match('/Остаток к оплате по счетам<\/span><span[^>]*>— · требуется сверка/u',$summary)===1,
        'An unlinked posted invoice and several unbilled contracts must not turn a wholly unknown payment total into zero');
    echo "PASS: suppliers, split contracts, issued invoices, drafts, partial payment, full payment, stale statements, ambiguous and duplicate evidence, rollback.\n";
} finally {
    $db->rollBack();
}
