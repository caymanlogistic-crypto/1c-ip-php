<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{PrivateStore,Support,YakovlevImport,YakovlevReportEvidence};
use Modules\Rental\{OnecClosingDocuments,OnecReportInvoices,OnecReports};

function same(mixed $actual,mixed $expected): void
{
    if ($actual!==$expected) throw new RuntimeException('Unexpected report value: '.var_export([$actual,$expected],true));
}

$storedSnapshot='{"documents":[{"Amount":"123456789012345.67","Optional":null}],"batch_id":9223372036854775808}';
same(Support::decodeValidatedSnapshot($storedSnapshot),Support::decode($storedSnapshot));
$legacySnapshot='{"documents":[{"Amount":123456789012345.67,"Optional":1e-8}]}';
same(Support::decodeValidatedSnapshot($legacySnapshot),Support::decode($legacySnapshot));

$root=sys_get_temp_dir().'/onec-report-source-'.bin2hex(random_bytes(6));
$store=new PrivateStore($root,str_repeat('x',32));
$today='2026-09-16';
$identity=['Организация_Key'=>YakovlevImport::ORGANIZATION,
    'Контрагент_Key'=>'11111111-1111-1111-1111-111111111111',
    'ДоговорКонтрагента_Key'=>'22222222-2222-2222-2222-222222222222',
    'ВалютаДокумента_Key'=>'33333333-3333-3333-3333-333333333333'];
$record=static function(int $id,string $date,string $comment,array $extra=[])use($identity): array {
    return $extra+['Ref_Key'=>sprintf('00000000-0000-0000-0000-%012d',$id),'Number'=>'TEST-'.$id,'Date'=>$date.'T00:00:00',
        'Posted'=>true,'DeletionMark'=>false,'Комментарий'=>$comment,'СуммаДокумента'=>'105.00','СуммаВключаетНДС'=>true,
        'Услуги'=>[['Сумма'=>'105.00','СуммаНДС'=>'5.00']]]+$identity;
};
$old=$record(1,'2026-09-15','Переменные расходы 2026-11 · часть 2');
$unposted=$record(1,$today,'Переменные расходы 2026-11 · часть 2',['Posted'=>false]);
$partOne=$record(2,$today,'Переменные расходы 2026-11 · ERP 99999999-9999-9999-9999-999999999999');
$partTwo=$record(3,$today,'Переменные расходы 2026-11 · часть 2 · ERP 99999999-9999-9999-9999-999999999999');
$ambiguous=$record(4,$today,'Переменные расходы 2026-11');
$files=[];
$batch=static function(string $day,array $records,string $time)use($store,&$files): array {
    $scope=['kind'=>'yakovlev-invoices','from'=>$day,'to'=>$day];
    $entries=array_map(static fn(array $r):array=>['kind'=>'invoices','fields'=>['record'=>$r]],$records);
    $path=$store->put('report-evidence',Support::json(['provider'=>YakovlevImport::PROVIDER,'scope'=>$scope,'documents'=>$entries]));
    $files[$path]=true;
    return ['coverage_json'=>Support::json(['scope'=>$scope,'original_path'=>$path,'records_imported'=>count($entries)]),'finished_at'=>$time];
};
$db=new class extends PDO {
    public array $runs=[];
    public array $reportEvidence=[];
    public int $invoiceSnapshotReads=0;
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if (str_contains($query,'ROW_NUMBER()')) $this->invoiceSnapshotReads++;
        $rows=match(true) {
            str_contains($query,'ROW_NUMBER()')=>$this->runs,
            str_contains($query,'operation=?')=>$this->reportEvidence,
            default=>[],
        };
        return new class($rows) extends PDOStatement {
            public function __construct(private array $rows) {}
            public function execute(?array $params=null): bool {return true;}
            public function getIterator(): Iterator {return new ArrayIterator($this->rows);}
            public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {return $this->rows;}
            public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {return $this->rows[0]??false;}
        };
    }
};
try {
    $older=$batch('2026-09-15',[$old],'2026-09-16 10:00:00');
    $db->runs=[$batch($today,[$unposted,$partOne,$partTwo,$ambiguous],'2026-09-16 11:00:00'),$older];
    $current=(new OnecReportInvoices($db,$store))->current($today);
    same(isset($current['documents'][$old['Ref_Key']]),false);
    same($current['uncovered_days'],0);
    $report=new OnecReports($db,$store);
    $before=$db->invoiceSnapshotReads;
    $bothParts=$report->expenseParts('2026-11',$today,'net',[1,2]);
    same($db->invoiceSnapshotReads-$before,1);
    foreach ([1,2] as $part) {
        $data=$report->expenses('2026-11',$today,'net',$part);
        same($bothParts[$part],$data);
        same(count($data['rows']),1);
        same($data['ambiguous_part_count'],1);
        same($data['invoices_complete'],false);
        same($data['totals']['posted'],null);
        same($data['collections']['waiting']['invoice_count'],null);
    }
    $deleted=$record(1,$today,'Переменные расходы 2026-11 · часть 2',['DeletionMark'=>true]);
    $db->runs=[$batch($today,[$deleted,$partOne,$partTwo],'2026-09-16 11:00:00'),$older];
    $current=(new OnecReportInvoices($db,$store))->current($today);
    same(isset($current['documents'][$old['Ref_Key']]),false);
    $data=$report->expenses('2026-11',$today,'net',2);
    same($data['invoices_complete'],true);
    same($data['totals']['posted'],'100.00');
    same(count($data['rows']),1);
    same($data['rows'][0]['closing_documents']['status'],'unknown');
    same($data['closing_documents']['confirmed_count'],null);
    same($report->expenseMonths($today,2),['2026-11']);

    $sale=$record(5,$today,'',['СчетНаОплатуПокупателю_Key'=>$partTwo['Ref_Key']]);
    $basis=['ДокументОснование'=>$sale['Ref_Key'],'ДокументОснование_Type'=>'StandardODATA.Document_РеализацияТоваровУслуг'];
    $issued=$record(6,$today,'',['Выставлен'=>true,'ВидСчетаФактуры'=>'НаРеализацию','СуммаНДСДокумента'=>'5.00','ДокументыОснования'=>[$basis]]+$basis);
    $closingSource=['first_date'=>'2026-09-15','last_date'=>$today,'sales'=>[$sale],'issued_invoices'=>[$issued]];
    $invoice=$current['documents'][$partTwo['Ref_Key']];
    $closing=(new OnecClosingDocuments($closingSource,$today))->forInvoice($invoice);
    same($closing['status'],'confirmed');
    same(count($closing['realizations']),1);
    same(count($closing['issued_invoices']),1);
    same($closing['issued_invoices'][0]['amount'],'105.00');
    same($closing['issued_invoices'][0]['vat'],'5.00');
    $summary=OnecClosingDocuments::summary([['closing_documents'=>$closing],['closing_documents'=>$closing]],true);
    same($summary['realizations_count'],1);
    same($summary['issued_invoices_count'],1);
    $closingSource['issued_invoices']=[];
    same((new OnecClosingDocuments($closingSource,$today))->forInvoice($invoice)['status'],'realization_only');
    $closingSource['sales']=[];
    same((new OnecClosingDocuments($closingSource,$today))->forInvoice($invoice)['status'],'not_found');

    $unknownVat=$record(3,$today,'Переменные расходы 2026-11 · часть 2',['СуммаВключаетНДС'=>null]);
    $db->runs=[$batch($today,[$deleted,$partOne,$unknownVat],'2026-09-16 11:00:00'),$older];
    $data=$report->expenses('2026-11',$today,'net',2);
    same($data['rows'][0]['paid'],null);
    same($data['rows'][0]['payment_status'],'unknown');
    $evidence=YakovlevReportEvidence::record($store,['organization'=>YakovlevImport::ORGANIZATION,
        'as_of'=>$today,'payments'=>[],'contracts'=>[]]);
    $files[$evidence['original_path']]=true;
    $db->reportEvidence=[['coverage_json'=>Support::json($evidence),'finished_at'=>'2026-09-16 11:01:00']];
    $data=$report->expenses('2026-11',$today,'net',2);
    same($data['rows'][0]['invoice']['amount_before_vat'],null);
    same($data['rows'][0]['paid'],'0.00');
    same($data['rows'][0]['balance'],null);
    same($data['rows'][0]['payment_status'],'unpaid');
    same($data['totals']['paid'],'0.00');
    same($data['totals']['balance'],null);
} finally {
    foreach (array_keys($files) as $path) unlink($root.'/'.$path);
    if (is_dir($root.'/report-evidence')) rmdir($root.'/report-evidence');
    rmdir($root);
}
echo "1C invoice precedence, ambiguous expense part, linked closing documents, and confirmed zero payments with unknown VAT checked.\n";
