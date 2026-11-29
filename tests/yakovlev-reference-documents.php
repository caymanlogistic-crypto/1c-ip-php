<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{
    OnecMapping,Support,YakovlevReferenceDocuments,YakovlevRentalExample,YakovlevSandbox,
    YakovlevSandboxRun,YakovlevSandboxSale,YakovlevSandboxUpd,YakovlevTestRun
};

function verify(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$run = YakovlevTestRun::start();
$ids = array_combine(['party','contract','invoice','item','sale','upd','currency'],
    array_map(static fn(): string=>Support::uuid(),range(1,7)));
$data = [
    'contract_number'=>'Т-ДЕМО-301','contract_date'=>'2026-11-01',
    'lines'=>[
        ['code'=>'ТЕСТ1','description'=>'Учебное отопление по договору {договор}','quantity'=>'0.469','price'=>'3374.46','unit'=>'0000'],
        ['code'=>'ТЕСТ1','description'=>'Учебная услуга по договору {договор}','quantity'=>'1.005','price'=>'100.05','unit'=>'796'],
    ],
];
$run['reference'] = $data;
$run['contract'] = ['id'=>$ids['contract'],'description'=>YakovlevRentalExample::contractName($data),'owned'=>true];
$run['records']['party'] = ['id'=>$ids['party'],'owned'=>false];
$invoice = [
    'Ref_Key'=>$ids['invoice'],'Организация_Key'=>OnecMapping::ORGANIZATION,'Контрагент_Key'=>$ids['party'],
    'ДоговорКонтрагента_Key'=>$ids['contract'],'ВалютаДокумента_Key'=>$ids['currency'],
    'Комментарий'=>'Тест ERP '.$run['id'],'Number'=>'АЯИП-000456','Posted'=>false,'DeletionMark'=>false,
    'Date'=>'2026-11-29T00:00:00','СуммаВключаетНДС'=>false,
    'Товары'=>[
        ['Номенклатура'=>$ids['item'],'Содержание'=>'Учебное отопление по договору '.YakovlevRentalExample::contractCaption($data),
            'Количество'=>0.469,'Цена'=>3374.46,'Сумма'=>1582.62,'СуммаНДС'=>79.13,'СтавкаНДС'=>'НДС5'],
        ['Номенклатура'=>$ids['item'],'Содержание'=>'Учебная услуга по договору '.YakovlevRentalExample::contractCaption($data),
            'Количество'=>1.005,'Цена'=>100.05,'Сумма'=>100.55,'СуммаНДС'=>5.03,'СтавкаНДС'=>'НДС5'],
    ],
];
$lines = YakovlevRentalExample::lines($invoice['Товары'],array_column($data['lines'],'unit'));
$totals = YakovlevRentalExample::totals($lines);
verify($totals===['net'=>'1683.17','vat'=>'84.16','gross'=>'1767.33'],'5% is rounded on each line');
$invoice['СуммаДокумента'] = (float)$totals['gross'];
$run['records']['invoice'] = [
    'id'=>$ids['invoice'],'run'=>$run['id'],'number'=>$invoice['Number'],'posted'=>false,'owned'=>true,
    'date'=>'2026-11-29','lines'=>$lines,
] + $totals;
$run['reference_item_keys'] = [$ids['item'],$ids['item']];
$run['pending'] = ['operation'=>'post','kind'=>'invoice','id'=>$ids['invoice']];
$api = new YakovlevSandbox([], $ids['item'], 1, Support::uuid(),
    static function(string $method,string $url) use (&$invoice): array {
        verify($method==='GET' && str_starts_with($url,YakovlevSandbox::BASE),'A delayed confirmation uses only a demo read');
        verify(str_contains($url,$invoice['Ref_Key']),'Read the exact original invoice');
        return [200,$invoice];
    },reference:$data);
$stateFile = tempnam(sys_get_temp_dir(),'yakovlev-reference-');
$service = new YakovlevSandboxRun($api,1);
(new ReflectionProperty($service,'file'))->setValue($service,$stateFile);
try {
    $ready = YakovlevTestRun::start();
    $ready['records']['party'] = $run['records']['party'];
    file_put_contents($stateFile,Support::json($ready));
    $adopted = $service->read();
    verify($adopted['reference']===$data && $adopted['records']===$ready['records']
        && $adopted['id']===$ready['id'] && $adopted['revision']===$ready['revision']+1,
        'Enable the reference before the contract while retaining the existing demo party');
    verify($service->read()['revision']===$adopted['revision'],'Reading again does not change the revision');
    $invoice['Posted'] = true;
    file_put_contents($stateFile,Support::json($run));
    $service->reconcile($run['id'],$run['revision']);
    $run = $service->read();
    verify(!isset($run['pending']) && $run['records']['invoice']['posted'],'An already posted invoice is confirmed without reposting');
    verify(YakovlevSandboxRun::problem($run,'invoice',true)!==null,'A posted invoice cannot be created again');
} finally {
    unlink($stateFile);
    unlink($stateFile.'.lock');
}

$row = ['Номенклатура_Key'=>$ids['item'],'Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы'];
foreach (['СчетДоходов_Key','СчетРасходов_Key','Субконто','СчетУчетаНДСПоРеализации_Key'] as $field) $row[$field] = Support::uuid();
$sample = [
    'Организация_Key'=>OnecMapping::ORGANIZATION,'ВалютаДокумента_Key'=>$ids['currency'],
    'Posted'=>true,'DeletionMark'=>false,'ВидОперации'=>'Услуги',
    'СчетУчетаРасчетовСКонтрагентом_Key'=>Support::uuid(),'СчетУчетаРасчетовПоАвансам_Key'=>Support::uuid(),
    'Услуги'=>[$row],
];
$mapped = YakovlevSandboxSale::build($invoice,$sample,$ids['item'],$ids['sale'],'2026-11-29',true);
$sale = json_decode(OnecMapping::json($mapped),true,12,JSON_THROW_ON_ERROR)
    + ['Number'=>'АЯИП-000368','Posted'=>true,'DeletionMark'=>false];
verify(YakovlevSandboxSale::verified($run,$sale,$ids['item']),'Preserve both service rows through realization');
$run['records']['sale'] = ['id'=>$ids['sale']] + $totals;
$body = YakovlevSandboxUpd::body($sale,$totals,$ids['upd']);
$issued = json_decode(OnecMapping::json($body),true,12,JSON_THROW_ON_ERROR)
    + ['Number'=>'АЯИП-0000368','Posted'=>true,'DeletionMark'=>false];
verify(YakovlevSandboxUpd::verified($run,$issued),'Issued invoice references the exact posted sale');
$foreign = array_replace($issued,['ДокументОснование'=>Support::uuid(),'ДокументыОснования'=>[]]);
verify(!YakovlevSandboxUpd::verified($run,$foreign),'A foreign shipment cannot be attached');

$run['records']['upd'] = ['id'=>$ids['upd'],'number'=>$issued['Number'],'date'=>'2026-11-29','basis_number'=>$sale['Number']] + $totals;
$file = YakovlevReferenceDocuments::upd($run);
$doc = new DOMDocument();
verify($doc->loadXML($file['xml'],LIBXML_NONET),'Seller XML parses');
if (isset($argv[1])) verify($doc->schemaValidate($argv[1]),'Seller XML complies with XSD');
$path = new DOMXPath($doc);
verify($path->evaluate('string(//СвСчФакт/@НомерДок)')==='368','Use the issued document number');
verify($path->evaluate('string(//ОснПер/@РеквНомерДок)')===$data['contract_number'],'Use the rental contract as transfer basis');
verify($path->evaluate('string(//СведТов[2]/@КолТов)')==='1.01','Keep XML quantity rounding separate from amounts');
verify($path->evaluate('string(//СведТов[2]/@СтТовБезНДС)')==='100.55','XML retains saved net amount at rounded display quantity');
verify($path->evaluate('string(//ВсегоОпл/@СтТовУчНалВсего)')===$totals['gross'],'XML retains saved total');
echo "Yakovlev reference documents OK\n";
