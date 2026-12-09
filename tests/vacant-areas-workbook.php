<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\VacantAreasWorkbook;

function check(bool $result, string $reason): void
{
    if (!$result) throw new RuntimeException($reason);
}

$items = [
    ['object'=>['name'=>'26Н/26','type'=>'Офис','floor'=>'26','area'=>'54.6000'],'facts'=>['days'=>61]],
    ['object'=>['name'=>'1.10','type'=>'Машиноместо','floor'=>'-1','area'=>'12.5000'],'facts'=>['days'=>null]],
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
    check((int) $sheet->pageSetup['paperSize'] === 9, 'Print format must be A4');
    check((int) $sheet->sheetPr->pageSetUpPr['fitToPage'] === 1
        && (int) $sheet->pageSetup['fitToWidth'] === 1 && (string) $sheet->pageSetup['fitToHeight'] === '0',
        'Fit all columns without forcing every row onto a single page');
    check((string) $workbook->definedNames->definedName[0] === "'Свободные площади'!\$A\$1:\$E\$7"
        && (string) $workbook->definedNames->definedName[1] === "'Свободные площади'!\$1:\$5",
        'Print range includes the data and the heading repeats');
    check(count($sheet->sheetData->row) === 7, 'Only the two real objects belong in the report');
    check((string) $sheet->sheetData->row[5]->c[0]->is->t === '26Н/26', 'Office designation stays intact');
    check((string) $sheet->sheetData->row[5]->c[3]->v === '54.6000', 'Area is an exact numeric cell');
    check((string) $sheet->sheetData->row[6]->c[0]->is->t === '1.10'
        && (string) $sheet->sheetData->row[6]->c[4]->is->t === '—', 'Keep parking number and unknown idle days');
} finally {
    $zip->close();
    unlink($temp);
}
echo "Vacant areas workbook and A4 settings passed.\n";
