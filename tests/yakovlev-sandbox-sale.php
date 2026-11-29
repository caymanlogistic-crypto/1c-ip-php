<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevSandboxRun,YakovlevSandboxSale,YakovlevTestRun};

function verify(bool $condition,string $description): void
{
    if (!$condition) throw new RuntimeException($description);
}

$run = YakovlevTestRun::start();
$party = Support::uuid();
$contract = Support::uuid();
$item = Support::uuid();
$invoiceId = Support::uuid();
$currency = Support::uuid();
$saleId = Support::uuid();
$run['records']['party'] = ['id'=>$party,'run'=>$run['id']];
$run['contract'] = ['id'=>$contract];
$run['records']['invoice'] = ['id'=>$invoiceId,'run'=>$run['id'],'owned'=>true]+YakovlevTestRun::TOTALS;
$invoice = [
    'Ref_Key'=>$invoiceId,'Организация_Key'=>OnecMapping::ORGANIZATION,'Контрагент_Key'=>$party,
    'ДоговорКонтрагента_Key'=>$contract,'ВалютаДокумента_Key'=>$currency,'Комментарий'=>'Тест ERP '.$run['id'],
    'СуммаДокумента'=>1488.40,'СуммаВключаетНДС'=>true,
    'Товары'=>[['Номенклатура'=>$item,'Содержание'=>'Учебная услуга','Количество'=>1,'Цена'=>1488.40,
        'Сумма'=>1488.40,'СтавкаНДС'=>'НДС22','СуммаНДС'=>268.40]],
];
$sample = [
    'Организация_Key'=>OnecMapping::ORGANIZATION,'Контрагент_Key'=>Support::uuid(),'Posted'=>true,
    'DeletionMark'=>false,'ВидОперации'=>'Услуги','ВалютаДокумента_Key'=>$currency,
    'СчетУчетаРасчетовСКонтрагентом_Key'=>Support::uuid(),'СчетУчетаРасчетовПоАвансам_Key'=>Support::uuid(),
    'Услуги'=>[['Номенклатура_Key'=>$item,'СчетДоходов_Key'=>Support::uuid(),'СчетРасходов_Key'=>Support::uuid(),
        'Субконто'=>Support::uuid(),'СчетУчетаНДСПоРеализации_Key'=>Support::uuid(),
        'Субконто_Type'=>'StandardODATA.Catalog_НоменклатурныеГруппы','СтавкаНДС'=>'НДС5']],
];
$wire = OnecMapping::json(YakovlevSandboxSale::build($invoice,$sample,$item,$saleId,'2026-11-29'));
$record = json_decode($wire,true,8,JSON_THROW_ON_ERROR);
verify($record['Контрагент_Key']===$party && $record['СчетНаОплатуПокупателю_Key']===$invoiceId,'Links come from the invoice');
verify($record['Услуги'][0]['СтавкаНДС']==='НДС22' && $record['Услуги'][0]['СуммаНДС']===268.4,'Amounts and rate come from the invoice');
verify(!array_key_exists('Posted',$record),'Posting uses the document operation');
$record += ['Number'=>'TEST-1','Posted'=>true,'DeletionMark'=>false];
verify(YakovlevSandboxSale::verified($run,$record,$item),'Valid external read-back');
$changed = array_replace($record,['СчетНаОплатуПокупателю_Key'=>Support::uuid()]);
verify(!YakovlevSandboxSale::verified($run,$changed,$item),'Foreign invoice rejected');
$run['records']['sale'] = ['id'=>$saleId,'owned'=>true,'run'=>$run['id'],'posted'=>false];
verify(YakovlevSandboxRun::problem($run,'invoice',false)!==null,'Even an unposted sale protects its invoice');
verify(YakovlevSandboxRun::problem($run,'sale',true)===null,'Existing draft can proceed to posting');
$run['records']['sale']['posted'] = true;
verify(YakovlevSandboxRun::problem($run,'sale',true)!==null,'Posted sale cannot be submitted twice');
verify(YakovlevSandboxRun::problem($run,'sale',false)===null,'Posted sale permits unposting');
echo "Yakovlev sale mapping OK\n";
