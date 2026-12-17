<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevClosingSale,YakovlevReferenceDocuments,YakovlevSandbox};
use Modules\Rental\{Documents,VariableExpenseInvoice,VariableExpensePartTwo,VariableExpensePrint,VariableExpenseUpd};

function expectGrouped(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

$maintenance=Support::uuid();
$sewer=Support::uuid();
$electricity=Support::uuid();
$templates=[
    'maintenance'=>['item'=>$maintenance,'item_name'=>'Содержание помещения','unit'=>'м²'],
    'sewer'=>['item'=>$sewer,'item_name'=>'Водоотведение','unit'=>'м³'],
    'electricity'=>['item'=>$electricity,'item_name'=>'Электроэнергия','unit'=>'кВт·ч'],
];
$charge=static fn(string $provider,string $service,string $account,string $amount,string $rate): array=>[
    'provider'=>$provider,'service'=>$service,'account'=>$account,'amount'=>$amount,'rate'=>$rate,
    'correction'=>'0.00','gross'=>OnecMapping::expenseGrossFromNet($amount),
];
$mesRule=['provider'=>'mosenergo','key'=>'77660001012162','kind'=>'electricity','numerator'=>'84.7','denominator'=>'1314.2'];
$mesSource=['account'=>$mesRule['key'],'pdf'=>null,'rows'=>[
    ['service'=>'electricity','quantity'=>'7173.36','rate'=>'8.042970','amount'=>'70388.05',
        'amount_without_supplier_vat'=>'57695.12','correction'=>'0.00'],
]];
[$mesLine]=array_values(VariableExpensePartTwo::allocate([$mesRule],
    [VariableExpensePartTwo::sourceId($mesRule)=>$mesSource],0,30,30)['lines']);
$primary=[
    $charge('pik','maintenance','110505600192','5377.60','63.49'),
    $charge('pik','maintenance','110505600182','901.04','63.49'),
    $charge('mosvodokanal','sewer','НП18','36.14','60.24'),
    $charge('mosvodokanal','sewer','НП19','38.10','63.50'),
    $charge('pik','sewer','110505600192','12.30','61.50'),
    $mesLine,
];
$quote=VariableExpensePartTwo::pricing(['304'=>$primary],$templates,[],'5.00','2026-11');
[$pik,$water,$pikSewer]=$quote['lines'];
expectGrouped(count($quote['lines'])===4 && $pik['quantity']==='98.892' && $pik['tariff']==='63.49'
    && array_column($pik['expense_parts'],'quantity')===['84.700','14.192'],
    'PIK maintenance from two receipts has one line with the exact sum of quantities.');
expectGrouped($water['quantity']==='1.200' && $water['tariff']==='61.87' && $water['rooms']===['304']
    && count($water['expense_parts'])===2 && !isset($pikSewer['expense_parts'])
    && $water['print_label']==='Водоотведение · Мосводоканал' && $pikSewer['print_label']==='Водоотведение · ПИК Комфорт',
    'Sewerage with differing rates is combined within Mosvodokanal, with the PIK sewerage kept separate.');
expectGrouped($quote['total']==='11445.61' && $quote['rounding']['difference']==='0.01',
    'Consolidation preserves the sum of the previous invoice lines and the existing reconciliation.');

$invoice=Support::uuid();
$buyerId=Support::uuid();
$currency=Support::uuid();
$contract=Support::uuid();
$ref=static fn(string $type,string $id): array=>['key'=>$id,'version'=>'TEST','type'=>OnecMapping::REFS[$type]];
$items=[
    $maintenance=>['Ref_Key'=>$maintenance,'Description'=>'Содержание помещения','Услуга'=>true],
    $sewer=>['Ref_Key'=>$sewer,'Description'=>'Водоотведение','Услуга'=>true],
    $electricity=>['Ref_Key'=>$electricity,'Description'=>'Электроэнергия','Услуга'=>true],
];
foreach ($items as &$item) $item+=['DataVersion'=>'TEST','IsFolder'=>false,'DeletionMark'=>false];
unset($item);
$renderLines=new ReflectionMethod(VariableExpenseInvoice::class,'invoiceLines');
$basisText='Договор аренды нежилых помещений № 143 от 15.01.2026';
[$lines,$units]=$renderLines->invoke(null,$quote['lines'],$items,['304'=>range(1,30)],$basisText);
$multiOffice=VariableExpensePartTwo::pricing(['304'=>[$primary[2]],'305'=>[$primary[3]]],$templates,[],'5.00','2026-11');
[$multiLines]=$renderLines->invoke(null,$multiOffice['lines'],$items,['304'=>range(1,30),'305'=>range(19,30)],$basisText);
expectGrouped(count($multiLines)===1 && str_contains($multiLines[0]['description'],'(304) за ноябрь 2026 г.')
    && str_contains($multiLines[0]['description'],'(305) за период с 19.11.2026 по 30.11.2026'),
    'A combined line retains each contributing office and its rental period.');
$data=[
    'organization'=>$ref('organization',OnecMapping::ORGANIZATION),
    'counterparty'=>$ref('counterparty',$buyerId),
    'contract'=>$ref('contract',$contract)+['organization_key'=>OnecMapping::ORGANIZATION,'counterparty_key'=>$buyerId],
    'currency'=>$ref('currency',$currency),'date'=>'2026-12-17','prices_include_vat'=>false,
    'comment'=>'Учебный счёт ERP','lines'=>$lines,'total'=>$quote['total'],
];
$profile=OnecMapping::profile([$currency=>['rate'=>'1','multiplicity'=>'1']]);
try {
    OnecMapping::build('customer_invoice',$data,$invoice,$profile);
    throw new LogicException('Other issuance paths must not accept grouped input.');
} catch (InvalidArgumentException $error) {
    expectGrouped($error->getMessage()==='ONEC_UNSUPPORTED_FIELDS','Grouped input is limited to the approved part-two path.');
}
$job=['key'=>$invoice,'header'=>Support::uuid(),'data'=>$data,'amount'=>$quote['total'],'units'=>$units];
$remote=null;
$creates=$posts=0;
$recalculate=false;
$client=new YakovlevSandbox([],Support::uuid(),1,closing:['invoice'=>$invoice],
    exchange:static function(string $method,string $url,array $headers,?array $body) use (&$remote,&$creates,&$posts,&$recalculate): array {
        if ($method==='GET') return $remote===null ? [404,[]] : [200,$remote];
        if ($method==='POST' && str_contains($url,'/Post?')) {
            $posts++;
            $remote['Posted']=true;
            $remote['DataVersion']='TEST2';
            if ($recalculate) $remote['Товары'][1]['СуммаНДС']='3.71';
            return [204,[]];
        }
        expectGrouped($method==='POST' && $remote===null && $body!==null,'Only the new group invoice may be created.');
        $creates++;
        $remote=Support::decode(OnecMapping::json($body))+[
            'Posted'=>false,'DeletionMark'=>false,'DataVersion'=>'TEST1','Number'=>'TEST-143',
        ];
        return [201,$remote];
    });
$db=new class extends PDO {
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        expectGrouped($query==='SELECT number,document_date FROM contracts WHERE id=?','Only the print contract is read.');
        return new class extends PDOStatement {
            public function execute(?array $params=null): bool {return $params===[143];}
            public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed
            {
                return ['number'=>'143','document_date'=>'2026-01-15'];
            }
        };
    }
};
$transport=new class($db,$client) extends VariableExpenseInvoice {
    public function __construct(PDO $db,private YakovlevSandbox $testClient) {parent::__construct($db,['type'=>'variable-2'],1);}
    protected function client(array $job): YakovlevSandbox {return $this->testClient;}
};
$job['invoice']=$transport->issue($job);
$readback=$transport->updSource($job);
expectGrouped(count($readback['Товары'])===4 && $readback['Товары'][0]['Сумма']==='6278.65'
    && $readback['Товары'][0]['СуммаНДС']==='313.93' && $readback['Товары'][1]['Сумма']==='74.24'
    && $readback['Товары'][1]['СуммаНДС']==='3.72' && $readback['Товары'][3]['Цена']==='9.81'
    && $readback['Товары'][3]['Количество']==='462.322' && $readback['Товары'][3]['Сумма']==='4535.38' && $readback['Товары'][3]['СуммаНДС']==='226.77',
    'The grouped quantities and exact sums, including summed VAT, reach the posted payment invoice.');
expectGrouped($transport->issue($job)===$job['invoice'] && $creates===1 && $posts===1,
    'A retry reads the same invoice without duplicate writes.');

$printJob=$job+['contract'=>143,'description'=>'Учебный счёт за ноябрь','print_basis'=>$basisText,
    'payer'=>['name'=>'ООО Учебное'],'payee'=>['name'=>'ИП Пример','bankDetails'=>[
        'bank'=>'Учебный банк','bik'=>'222222222','account'=>str_repeat('2',20),'correspondent_account'=>str_repeat('2',20),
    ]]];
$body=(new ReflectionMethod(VariableExpenseInvoice::class,'body'))->invoke($transport,$job);
$print=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$printJob,$body,$job['invoice']['number']);
$invoiceHtml=VariableExpensePrint::html($db,$print);
expectGrouped(str_contains($invoiceHtml,'98,892') && str_contains($invoiceHtml,'74,24')
    && str_contains($invoiceHtml,'Всего наименований 4') && str_contains($invoiceHtml,'9,81'),
    'The invoice PDF template prints the grouped lines and the confirmed amounts.');
if (class_exists(\Dompdf\Dompdf::class)) {
    expectGrouped(str_starts_with(Documents::renderPdf($invoiceHtml),'%PDF-'),'The grouped invoice can be rendered as a PDF.');
}

$updBasis=VariableExpenseUpd::basis($readback);
$intent=['date'=>'2026-11-30','month'=>'2026-11','sale'=>Support::uuid(),'upd'=>Support::uuid(),
    'formed'=>'2026-12-17T10:00:00+03:00','expense_contract'=>143,'basis'=>$updBasis];
$sample=['Posted'=>true,'DeletionMark'=>false,'Организация_Key'=>OnecMapping::ORGANIZATION,
    'ВалютаДокумента_Key'=>$currency,'ВидОперации'=>'Услуги','СчетУчетаРасчетовСКонтрагентом_Key'=>Support::uuid(),
    'СчетУчетаРасчетовПоАвансам_Key'=>Support::uuid()];
$accounts=['Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы','СчетДоходов_Key'=>Support::uuid(),
    'СчетРасходов_Key'=>Support::uuid(),'Субконто'=>Support::uuid(),'СчетУчетаНДСПоРеализации_Key'=>Support::uuid()];
$sample['Услуги']=array_map(static fn(string $id): array=>['Номенклатура_Key'=>$id,'СтавкаНДС'=>'НДС5']+$accounts,[$maintenance,$sewer,$electricity]);
$sale=Support::decode(OnecMapping::json(YakovlevClosingSale::body($intent,$updBasis,$readback,[$maintenance=>$sample,$sewer=>$sample,$electricity=>$sample])));
expectGrouped(count($sale['Услуги'])===4 && $sale['Услуги'][0]['Количество']==='98.892'
    && $sale['Услуги'][1]['Сумма']==='74.24' && $sale['Услуги'][1]['СуммаНДС']==='3.72'
    && $sale['Услуги'][3]['Цена']==='9.81' && $sale['Услуги'][3]['СуммаНДС']==='226.77'
    && $sale[YakovlevClosingSale::ADVANCE_METHOD]===YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES,
    'The closing document uses the same grouped lines as the payment invoice.');

$seller=['name'=>'ИП Пример','inn'=>'390613939405','surname'=>'Примеров','given'=>'Иван','patronymic'=>'Иванович',
    'ogrnip'=>'326990000000010','registration'=>'01.01.2026','address'=>'Учебный адрес','okpo'=>'1234567890',
    'phone'=>'+70000000000','edo'=>'2BM-390613939405-202201010000000000001'];
$buyer=['name'=>'ООО Учебное','inn'=>'1234567890','kpp'=>'123456789','address'=>'Учебный адрес',
    'edo'=>'2BM-1234567890-123456789-202601110000000000001'];
$xmlLines=$updBasis['lines'];
foreach ($xmlLines as $index=>&$line) $line['unit']=['055','113','113','245'][$index];
unset($line);
$xml=YakovlevReferenceDocuments::closingUpd($intent,['Number'=>'TEST-UPD'],['Number'=>'TEST-SALE'],[
    'lines'=>$xmlLines,'reference'=>['contract_number'=>'143','contract_date'=>'2026-01-15','rent'=>compact('seller','buyer'),
        'lines'=>[['code'=>'1'],['code'=>'2'],['code'=>'2'],['code'=>'3']]],
]);
$doc=new DOMDocument();
expectGrouped($doc->loadXML($xml,LIBXML_NONET),'The UPD XML opens.');
$xp=new DOMXPath($doc);
expectGrouped($xp->evaluate('count(//СведТов)')===4.0
    && $xp->evaluate('string(//СведТов[1]/@КолТов)')==='98.892'
    && $xp->evaluate('string(//СведТов[2]/@КолТов)')==='1.2'
    && $xp->evaluate('string(//СведТов[2]/@СтТовБезНДС)')==='74.24'
    && $xp->evaluate('string(//СведТов[2]/СумНал/СумНал)')==='3.72'
    && $xp->evaluate('string(//СведТов[4]/@КолТов)')==='462.322'
    && $xp->evaluate('string(//СведТов[4]/@ЦенаТов)')==='9.81'
    && $xp->evaluate('string(//СведТов[4]/СумНал/СумНал)')==='226.77'
    && $xp->evaluate('string(//ВсегоОпл/@СтТовУчНалВсего)')==='11445.61',
    'UPD XML has the same grouped quantity, sum and VAT as the posted invoice.');

$remote['Posted']=false;
$recalculate=true;
try {
    $transport->issue($job);
    throw new LogicException('A 1C recalculation must block release.');
} catch (RuntimeException $error) {
    expectGrouped($error->getCode()===409 && $creates===1 && $posts===2,
        'A changed amount or VAT on the read-back cannot be treated as a successful issue.');
}
echo "Grouped PIK and sewerage: invoice, read-back, retry, realization and UPD XML OK\n";
