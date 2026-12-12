<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{ObjectFacts, VacantAreasWorkbook};

function check(bool $result, string $reason): void
{
    if (!$result) throw new RuntimeException($reason);
}

$current = ['name'=>'Арендатор по договору','amount'=>'225225.00','contract_id'=>149,'start_date'=>'2026-08-01','end_date'=>'2026-10-09'];
$historical = ['tenant'=>'Последний арендатор из архива','as_of'=>'2026-10-31','end_date'=>'2026-10-27'];
$archived = ObjectFacts::previousRental($current, $historical, '2026-12-09');
check($archived['tenant']===$historical['tenant'] && $archived['amount']===null
    && $archived['end_date']===$historical['end_date'] && is_string($archived['archive_hash']),
    'Keep archival end date and do not attach an older rate to a newer archival tenant');
$prior = ObjectFacts::previousRental($current, $historical, '2026-10-15');
check($prior['tenant']===$current['name'] && $prior['amount']===$current['amount']
    && $prior['contract_id']===149 && $prior['start_date']===$current['start_date'],
    'A future archival fact cannot replace the last known contract');

$items = [
    ['object'=>['name'=>'1.10','type'=>'Машиноместо','floor'=>'-1','area'=>'12.5000'],'facts'=>['days'=>null,'previous'=>'Прежний арендатор парковки']],
    ['object'=>['name'=>'26Н/26','type'=>'Офис','floor'=>'26','area'=>'54.6000'],'facts'=>['days'=>61,'previous'=>$current['name']],
        'previous_tenant'=>$current['name'],'previous_rent'=>$current['amount'],'previous_start'=>$current['start_date'],'previous_end'=>$current['end_date']],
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
    $styles = simplexml_load_string($zip->getFromName('xl/styles.xml'));
    check((int) $sheet->pageSetup['paperSize'] === 9 && (string) $sheet->pageSetup['orientation'] === 'landscape',
        'Print format must be landscape A4');
    check((int) $sheet->sheetPr->pageSetUpPr['fitToPage'] === 1
        && (int) $sheet->pageSetup['fitToWidth'] === 1 && (string) $sheet->pageSetup['fitToHeight'] === '0',
        'Fit all columns without forcing every row onto a single page');
    check((string) $workbook->definedNames->definedName[0] === "'Свободные площади'!\$A\$1:\$H\$10"
        && (string) $workbook->definedNames->definedName[1] === "'Свободные площади'!\$1:\$5",
        'Print range includes the data and the heading repeats');
    $hiddenColumns = [];
    foreach ($sheet->cols->col as $column) {
        if ((string) $column['hidden'] === '1') $hiddenColumns[] = (int) $column['min'];
    }
    check($hiddenColumns === [5, 6], 'Hide only the tenant and lease period columns');
    $rows = $sheet->sheetData->row;
    check(count($rows) === 10, 'Two objects, two subtotals and one grand total');
    check((string) $rows[4]->c[7]->is->t === 'Простой, дней'
        && (string) $rows[6]->c[7]->is->t === '', 'Keep idle days visible without rate-coverage labels');
    check((string) $rows[5]->c[0]->is->t === '26Н/26' && (string) $rows[5]->c[4]->is->t === $current['name']
        && (string) $rows[5]->c[5]->is->t === '01.08.2026–09.10.2026',
        'Office comes first with its exact designation, tenant and period');
    check((string) $rows[6]->c[3]->v === '54.6000' && (string) $rows[6]->c[6]->v === '225225.00',
        'Office subtotal follows the office rows and includes their exact area and monthly rent');
    check((string) $rows[7]->c[0]->is->t === '1.10' && (string) $rows[7]->c[7]->is->t === '—',
        'Preserve the parking identifier and unknown days');
    $designation = $rows[7]->c[0];
    $designationStyle = $styles->cellXfs->xf[(int) $designation['s']];
    check((string) $designation['t']==='inlineStr' && (string) $designationStyle['numFmtId']==='49'
        && (string) $designationStyle->alignment['horizontal']==='left',
        'Excel keeps the complete designation as left-aligned text');
    check((string) $rows[8]->c[3]->v === '12.5000' && (string) $rows[8]->c[6]->v === '—',
        'Parking subtotal retains area and leaves unverified rent unknown');
    check((string) $rows[9]->c[3]->v === '67.1000' && (string) $rows[9]->c[6]->v === '225225.00',
        'Grand total sums both subtotals without counting individual items again');
} finally {
    $zip->close();
    unlink($temp);
}
echo "Vacant areas workbook and A4 settings passed.\n";
