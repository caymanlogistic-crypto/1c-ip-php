<?php
declare(strict_types=1);

use App\DB;
use Modules\Integrations\{Config, Registry, Support, YakovlevImport};
use Modules\Rental\{UpdOnecRefresh, YakovlevRentalSync};

require dirname(__DIR__).'/app/bootstrap.php';

if (getenv('APP_STAND')) throw new RuntimeException('Run with an isolated local database.');
$db=DB::pdo();
$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
if (!preg_match('/\Aipphp_task_[a-z0-9_]{1,20}\z/D',$schema)) throw new RuntimeException('Isolated database required.');
$profile=APP_ROOT.'/.local/yakovlev-rental-accounting.json';
$marker=fopen($profile,'xb');
if (!$marker) throw new RuntimeException('This test requires an unconfigured import profile.');
fwrite($marker,Support::json(['database'=>$schema,'scope'=>'yakovlev-post-archive-accounting','organization'=>YakovlevImport::ORGANIZATION,
    'currency'=>Support::uuid(),'accounts'=>[Support::uuid()]]));
fclose($marker);
$store=Config::store();
$actorQuery=$db->prepare('SELECT id,auth_version FROM users WHERE role=? AND active=1 ORDER BY id LIMIT 1');
$login=static function(string $role) use ($actorQuery): int {
    $actorQuery->execute([$role]);
    $actor=$actorQuery->fetch() ?: throw new RuntimeException("Test account required: $role");
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>(int)$actor['auth_version']];
    return (int)$actor['id'];
};
try {
    $login('manager');
    try {
        UpdOnecRefresh::run('2026-12',Support::uuid());
        throw new LogicException('A manager triggered refresh.');
    } catch (RuntimeException $error) {
        if ($error->getCode()!==403) throw $error;
    }

    $actor=$login('accountant');
    $cycle=Support::uuid();
    $from='2026-11-01';
    $until='2026-12-01';
    $registry=new Registry($db,$store);
    $service=new YakovlevRentalSync($db,$store);
    $start=$db->prepare("INSERT INTO integration_runs(id,provider,operation,request_key,actor_id,revision,fingerprint,status,coverage_json)
        VALUES(?,?,'yakovlev-load',?,?,1,?,'pending',?)");
    $runs=[];
    foreach (['invoices','bank'] as $tab) {
        $scope=['kind'=>'yakovlev-'.$tab,'scope_limited'=>true,'trigger'=>'upd-refresh','from'=>$from,'to'=>$until];
        $snapshot=Support::json(['provider'=>YakovlevImport::PROVIDER,'scope'=>$scope,'coverage'=>[],'documents'=>[]]);
        $key=$cycle.':'.$tab.':'.$from;
        $id=Support::uuid();
        $start->execute([$id,YakovlevImport::PROVIDER,$key,$actor,hash('sha256',Support::json($scope)),Support::json(['scope'=>$scope])]);
        $runs[$tab]=$registry->import(YakovlevImport::PROVIDER,$snapshot,$actor,$key,$id)['id'];
    }
    for ($attempt=0;$attempt<2;$attempt++) {
        $result=$service->afterLoads($runs['invoices'],$runs['bank'],$from,$until,refreshActor:$actor);
        if ($result['state']!=='complete' || $result['created']!==0) throw new RuntimeException('Verified refresh or replay failed.');
    }
    try {
        $service->afterLoads($runs['invoices'],$runs['bank'],$from,'2026-12-02',refreshActor:$actor);
        throw new LogicException('Unrelated import windows were accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage()!=='YAKOVLEV_ARCHIVE_PAIR_REQUIRED') throw $error;
    }
    echo "PASS permitted refresh uses a matching pair of 1C loads and rejects other roles and windows.\n";
} finally {
    unlink($profile);
}
