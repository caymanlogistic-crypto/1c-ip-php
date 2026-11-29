<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{PaymentDayCalendar,UpdEvidence,UpdOnecCheck,UpdRegister};

function updExpect(mixed $actual,mixed $expected,string $case): void
{
    if ($actual!==$expected) throw new RuntimeException($case);
    echo "PASS $case\n";
}

$db=new class extends PDO {
    public function __construct() {}
};
$date=new ReflectionMethod(UpdRegister::class,'datePlan');
$calendar=tempnam(sys_get_temp_dir(),'upd-calendar-');
if ($calendar===false) throw new RuntimeException('Cannot create workday calendar fixture.');
try {
    $contents=json_encode(['unit'=>'working','admitted'=>true,'source'=>'UPD rules fixture',
        'valid_from'=>'2026-10-30','valid_to'=>'2026-12-31',
        'days'=>['2026-10-30','2026-11-30','2026-12-30']],JSON_THROW_ON_ERROR);
    if (file_put_contents($calendar,$contents)===false) throw new RuntimeException('Cannot write workday calendar fixture.');
    putenv('APP_RENTAL_WORKING_CALENDAR_FILE='.$calendar);
    putenv('APP_RENTAL_WORKING_CALENDAR_SHA256='.hash('sha256',$contents));
    foreach (['2026-10'=>'2026-10-30','2026-11'=>'2026-11-30','2026-12'=>'2026-12-30'] as $month=>$expected) {
        $result=$date->invoke(null,$db,[],$month,'rent','company');
        updExpect($result['date'],$expected,'last working day for rent in '.$month);
    }
    $unknown=$date->invoke(null,$db,[],'2027-01','rent','company');
    updExpect(isset($unknown['date']),false,'month-end date requires calendar coverage');
} finally {
    putenv('APP_RENTAL_WORKING_CALENDAR_FILE');
    putenv('APP_RENTAL_WORKING_CALENDAR_SHA256');
    unlink($calendar);
}
$stand=getenv('APP_STAND');
putenv('APP_STAND=ui');
try {
    updExpect(PaymentDayCalendar::lastWorkdayOfMonth('2026-11',forSchedule:true)['date'],
        '2026-11-30','schedule can show November with the read-only calendar reference');
    updExpect(PaymentDayCalendar::lastWorkdayOfMonth('2026-12',forSchedule:true)['date'],
        '2026-12-30','schedule follows the December holiday in the calendar reference');
    updExpect(isset(PaymentDayCalendar::lastWorkdayOfMonth('2027-01',forSchedule:true)['date']),
        false,'schedule has no estimate outside the calendar reference');
    updExpect(isset($date->invoke(null,$db,[],'2026-11','rent','company')['date']),
        false,'production draft still requires admitted workday calendar');
} finally {
    putenv($stand===false ? 'APP_STAND' : 'APP_STAND='.$stand);
}
foreach (['regular','extra'] as $kind) {
    $result=$date->invoke(null,$db,[],'2026-10',$kind,'company');
    updExpect($result['date'],'2026-10-31','month end remains Saturday for '.$kind);
}
foreach ([['rent','entrepreneur'],['pass','person'],['regular','person'],['rent',null]] as [$kind,$type]) {
    $result=$date->invoke(null,$db,[],'2026-10',$kind,$type);
    updExpect(isset($result['date']),false,'no automatic date for '.$kind.'/'.($type ?? 'unknown'));
}
updExpect(UpdEvidence::money('50000.00000000'),'50000.00','exact amount from stored archive');
updExpect(UpdEvidence::money('50000.001'),null,'archive cents are never rounded silently');
updExpect(UpdOnecCheck::compare('120.00','120.00000000','120.00')['matched'],true,'cross-source equality at money precision');
updExpect(UpdOnecCheck::compare('120.00','120.00',null)['matched'],false,'missing payment evidence cannot match');
updExpect(UpdOnecCheck::compare('120.00','120.00','100.00')['mismatch'],true,'partial payment is visible as a difference');
$compared=UpdOnecCheck::index([['planned'=>['1'=>'120.00'],'billed'=>[
    ['contract'=>'1','invoice_id'=>10,'amount'=>'70.00','paid_from_1c'=>'70.00','bank_confirmed'=>true],
    ['contract'=>'1','invoice_id'=>11,'amount'=>'50.00','paid_from_1c'=>'50.00','bank_confirmed'=>false],
]]]);
updExpect($compared[10]['billed'],'120.00','split invoices compare to the contract total once');
updExpect($compared[10]['bank_confirmed'],false,'one unconfirmed bank source prevents completion');
