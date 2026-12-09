<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{ObjectFacts, VacantAreasWorkbook};

function check(bool $result, string $reason): void
{
    if (!$result) throw new RuntimeException($reason);
}

$current = ['name'=>'Арендатор по договору','amount'=>'225225.00','contract_id'=>149,'end_date'=>'2026-10-09'];
$historical = ['tenant'=>'Последний арендатор из архива','as_of'=>'2026-10-31','end_date'=>'2026-10-27'];
check(ObjectFacts::previousRental($current, $historical, '2026-12-09') ===
    ['tenant'=>$historical['tenant'],'amount'=>null,'contract_id'=>null],
    'Do not attach an older rate to a newer historical tenant');
check(ObjectFacts::previousRental($current, $historical, '2026-10-15') ===
    ['tenant'=>$current['name'],'amount'=>$current['amount'],'contract_id'=>149],
    'A future archival fact cannot replace the last known contract');

$items = [
    ['object'=>['name'=>'1.10','type'=>'Машиноместо','floor'=>'-1','area'=>'12.5000'],'facts'=>['days'=>null,'previous'=>'Прежний арендатор парковки']],
    ['object'=>['name'=>'26Н/26','type'=>'Офис','floor'=>'26','area'=>'54.6000'],'facts'=>['days'=>61,'previous'=>$current['name']],
        'previous_rent'=>$current['amount']],
    ['object'=>['name'=>'Учебный ZIP 207 офис А','type'=>'Офис','floor'=>'2','area'=>'24.0000'],'facts'=>['days'=>3]],
];
$temp = tempnam(sys_get_temp_dir(), 'vacant-test-');
check($temp !== false, 'Temporary workbook needed');
$zip = new ZipArchive();
try {
    file_put_contents($temp, VacantAreasWorkbook::build($items, '2026-12-09'));
    check($zip->open($temp) === true, 'Workbook must be a readable archive');
    $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
    $workbook = simplexml_load_string($zip->getFromName('xl/workbook.xml'));
    check((int) $sheet->pageSetup['paperSize'] === 9 && (string) $sheet->pageSetup['orientation'] === 'landscape',
        'Print format must be landscape A4');
    check((int) $sheet->sheetPr->pageSetUpPr['fitToPage'] === 1
        && (int) $sheet->pageSetup['fitToWidth'] === 1 && (string) $sheet->pageSetup['fitToHeight'] === '0',
        'Fit all columns without forcing every row onto a single page');
    check((string) $workbook->definedNames->definedName[0] === "'Свободные площади'!\$A\$1:\$G\$10"
        && (string) $workbook->definedNames->definedName[1] === "'Свободные площади'!\$1:\$8",
        'Print range includes the data and the heading repeats');
    $rows = $sheet->sheetData->row;
    check(count($rows) === 10, 'Only the two real objects belong in the report');
    check((string) $rows[3]->c[3]->v === '54.6000' && (string) $rows[3]->c[5]->v === '225225.00',
        'Office subtotal includes its exact area and monthly rent');
    check((string) $rows[4]->c[3]->v === '12.5000' && (string) $rows[4]->c[5]->v === '—',
        'Parking subtotal retains area and leaves unverified rent unknown');
    check((string) $rows[8]->c[0]->is->t === '26Н/26' && (string) $rows[8]->c[4]->is->t === $current['name'],
        'Office comes first with its exact designation and tenant');
    check((string) $rows[9]->c[0]->is->t === '1.10' && (string) $rows[9]->c[6]->is->t === '—',
        'Preserve the parking identifier and unknown days');
} finally {
    $zip->close();
    unlink($temp);
}
echo "Vacant areas workbook and A4 settings passed.\n";
