<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{Support,YakovlevImport,YakovlevReportEvidence};

function same(mixed $actual,mixed $expected): void
{
    if ($actual!==$expected) throw new RuntimeException('Unexpected result: '.var_export([$actual,$expected],true));
}

$org=YakovlevImport::ORGANIZATION;
$payments=[];
for ($id=1;$id<=501;$id++) {
    $payments[]=[
        'Recorder'=>sprintf('00000000-0000-0000-0000-%012d',$id),
        'Recorder_Type'=>'StandardODATA.Document_ПоступлениеНаРасчетныйСчет',
        'Period'=>'2026-12-18T12:00:00','LineNumber'=>1,'Active'=>true,
        'СчетНаОплату'=>'11111111-1111-1111-1111-111111111111',
        'СчетНаОплату_Type'=>'StandardODATA.Document_СчетНаОплатуПокупателю',
        'Организация_Key'=>$org,'Валюта_Key'=>'22222222-2222-2222-2222-222222222222',
        'Сумма'=>'10.01','СуммаНДС'=>'0.48',
    ];
}
$contracts=[[
    'Ref_Key'=>'33333333-3333-3333-3333-333333333333','Организация_Key'=>$org,
    'Номер'=>'17','УстановленСрокОплаты'=>false,'СрокОплаты'=>0,
    'ДатаОплаты'=>'0001-01-01T00:00:00','СрокДействия'=>'0001-01-01T00:00:00',
]];
$pages=[];
$fixture=static function(string $kind,array $query)use($payments,$contracts,&$pages):string {
    same($query['$format'],'json');
    same($query['$inlinecount'],'allpages');
    $pages[]=[$kind,$query['$skip']];
    $rows=match($kind){'invoice_payments'=>$payments,'contracts'=>$contracts,'sales','issued_invoices'=>[]};
    return Support::json(['odata.count'=>count($rows),'value'=>array_slice($rows,(int)$query['$skip'],(int)$query['$top'])]);
};
$data=YakovlevReportEvidence::collect($fixture,'2026-12-18');
same($pages,[['invoice_payments','0'],['invoice_payments','500'],['contracts','0'],['sales','0'],['issued_invoices','0']]);
same($data['organization'],$org);
same(count($data['payments']),501);
same($data['payments'][0]['Сумма'],'10.01');
same($data['contracts'][0]['УстановленСрокОплаты'],false);
same($data['closing']['sales'],[]);
same($data['closing']['issued_invoices'],[]);
$missingClosing=static fn(string $kind,array $query):string=>in_array($kind,['sales','issued_invoices'],true)
    ? Support::json(['odata.count'=>1,'value'=>[]]):$fixture($kind,$query);
$partial=YakovlevReportEvidence::collect($missingClosing,'2026-12-18');
same($partial['closing'],null);
same(count($partial['payments']),501);

$incomplete=static fn(string $kind,array $query):string=>Support::json(['odata.count'=>2,'value'=>[]]);
try {
    YakovlevReportEvidence::collect($incomplete,'2026-12-18');
    throw new LogicException('Incomplete register was accepted.');
} catch (RuntimeException $error) {
    same($error->getMessage(),'REPORT_SOURCE_INCOMPLETE');
}
$duplicate=static fn(string $kind,array $query):string=>Support::json(['odata.count'=>2,'value'=>[$payments[0],$payments[0]]]);
try {
    YakovlevReportEvidence::collect($duplicate,'2026-12-18');
    throw new LogicException('Duplicate register rows were accepted.');
} catch (RuntimeException $error) {
    same($error->getMessage(),'REPORT_SOURCE_DUPLICATE');
}
echo "1C report evidence checks passed.\n";
