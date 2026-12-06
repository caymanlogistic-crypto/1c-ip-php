<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{ExpiryContinuation,ExpiryNotice,Importer,LeaseRegistry};

$db=DB::pdo();
if (PHP_SAPI!=='cli' || getenv('APP_CONTRACT_DRAFT_TEST')!=='1' || getenv('IPPHP_ALLOW_EXTERNAL')
    || !preg_match('/^ipphp_task_[a-z0-9_]+$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn())) {
    throw new RuntimeException('Explicit isolated task DB required.');
}

$db->beginTransaction();
try {
    $party=$db->query('SELECT MIN(id) FROM parties')->fetchColumn();
    if (!$party) throw new RuntimeException('The isolated fixture must have a counterparty.');
    $base=(int)$db->query('SELECT MAX(id)+1 FROM contracts')->fetchColumn();
    $next=$base+1;
    $today='2026-12-06';
    $end='2026-12-31';
    $extended='2027-11-30';
    $write=$db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,source_json)
        VALUES(?,?,?,'2026-01-01','2026-01-01',?,100,?,1,'{}')");
    foreach ([$base=>[$end,'active'],$next=>[$extended,'draft']] as $id=>[$until,$status]) {
        $write->execute([$id,'LOCAL-EXPIRY-'.$id,$party,$until,$status]);
    }
    $check=static function(string $color,string $reminder,bool $ending) use($db,$base,$today):void {
        $stage=LeaseRegistry::expiryProgress($db,$today)[$base];
        if ([$stage['color'],$stage['reminder'],$stage['ending']]!==[$color,$reminder,$ending]) {
            throw new RuntimeException('Unexpected expiry stage: '.Importer::json($stage));
        }
    };
    $fact=$db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
        ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)');
    $key=ExpiryNotice::key($base,$end);
    $fact->execute([ExpiryNotice::NS,$key,Importer::json(['state'=>'draft'])]);
    $check('yellow','yellow',true);
    $fact->execute([ExpiryNotice::NS,$key,Importer::json(['state'=>'replied','sent'=>['when'=>'2026-12-05 13:15:00']])]);
    $fact->execute([ExpiryContinuation::NS,$key,Importer::json(['kind'=>'contract','id'=>$next])]);
    $check('blue','',true);
    $db->exec("UPDATE contracts SET status='sent' WHERE id=$next");
    $check('green','',false);
    $db->exec("UPDATE contracts SET status='active' WHERE id=$next");
    $check('gray','',false);

    $doc=(int)$db->query('SELECT COALESCE(MAX(id),9000000)+1 FROM rental_documents')->fetchColumn();
    $db->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,effective_date,document_date,start_date,
        end_date,amount,base_version,base_hash,applied,source_json)
        VALUES(?,?,'1','renewal','sent','2027-01-01','2026-12-05','2027-01-01',?,100,1,REPEAT('a',64),0,?)")
        ->execute([$doc,$base,$extended,Importer::json(['change_baseline'=>['end_date'=>$end]])]);
    $db->exec("UPDATE contracts SET status='cancelled' WHERE id=$next");
    $check('green','',false);
    $db->exec("UPDATE rental_documents SET status='signed' WHERE id=$doc");
    $check('blue','',false);
    $db->exec("UPDATE rental_documents SET status='applied',applied=1 WHERE id=$doc");
    $db->prepare('UPDATE contracts SET end_date=? WHERE id=?')->execute([$extended,$base]);
    $check('gray','',false);
    $later=LeaseRegistry::expiryProgress($db,'2027-11-06')[$base];
    if ($later['color']!=='yellow' || $later['reminder']!=='yellow' || !$later['ending']) {
        throw new RuntimeException('An applied renewal must not suppress the next term reminder.');
    }
    echo "PASS: expiry notice draft, confirmed delivery, linked contract, sent and signed DS, renewal and next reminder.\n";
} finally {
    $db->rollBack();
}
