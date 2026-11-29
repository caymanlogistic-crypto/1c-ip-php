<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{UpdEvidence,UpdOnecCheck,UpdRegister};

function updExpect(mixed $actual,mixed $expected,string $case): void
{
    if ($actual!==$expected) throw new RuntimeException($case);
    echo "PASS $case\n";
}

$db=new class extends PDO {
    public function __construct() {}
};
$date=new ReflectionMethod(UpdRegister::class,'datePlan');
foreach (['rent','regular','extra'] as $kind) {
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
