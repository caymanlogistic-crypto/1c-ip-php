<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{ApprovalRegistry,ExpiryContinuation,ExpiryNotice,Importer,LeaseRegistry,Service};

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
    $draft=['contract_id'=>$base,'old_end'=>$end,'state'=>'draft','version'=>1,'offer_revision'=>1,
        'offer'=>['party_id'=>(int)$party,'new_start'=>'2027-01-01','new_end'=>$extended,'new_amount'=>'150.00']];
    $fact->execute([ExpiryNotice::NS,$key,Importer::json($draft)]);
    $check('yellow','yellow',true);
    $grant=$db->prepare("INSERT INTO role_page_grants(role_id,page_key,level) VALUES(?,?,2)
        AS wanted ON DUPLICATE KEY UPDATE level=wanted.level");
    $actors=[];
    $user=$db->prepare('SELECT id,auth_version FROM users WHERE role=? AND active=1 ORDER BY id LIMIT 1');
    foreach (['manager','lawyer','accountant'] as $role) {
        $grant->execute([$role,'rental.contracts-active']);$grant->execute([$role,'rental.approvals']);
        $user->execute([$role]);$identity=$user->fetch();
        if (!$identity) throw new RuntimeException('Missing local role fixture: '.$role);
        $actors[$role]=['user_id'=>$identity['id'],'auth_version'=>$identity['auth_version']];
    }
    $perform=static function(string $role,string $action,int $revision,int $expected=0,array $additional=[]) use($actors,$db,$base,$end): void {
        $_SESSION=$actors[$role];
        $q=$db->prepare('SELECT version FROM contracts WHERE id=?');$q->execute([$base]);
        try {
            Service::command($action,$additional+['id'=>$base,'notice_end'=>$end,'version'=>(int)$q->fetchColumn(),
                'notice_version'=>$revision,'command_key'=>bin2hex(random_bytes(16))]);
        } catch (RuntimeException $error) {
            if ($expected && $error->getCode()===$expected) return;
            throw $error;
        }
        if ($expected) throw new RuntimeException('Unexpected approval of invalid notice command '.$action);
    };
    $perform('manager',ExpiryNotice::SENT,1,409);
    $perform('manager',ExpiryNotice::SUBMIT,1);
    $perform('manager',ExpiryNotice::LEGAL,2,403);
    $perform('accountant',ExpiryNotice::FINANCE,2,409);
    $_SESSION=$actors['lawyer'];
    $_GET=['flag'=>'mine','q'=>'LOCAL-EXPIRY-'.$base];
    if (!str_contains(ApprovalRegistry::page(),'/rental/expiry-notice?id='.$base.'&amp;end='.$end)) {
        throw new RuntimeException('The assigned lawyer cannot find the notice in approvals.');
    }
    $_GET=[];
    $perform('lawyer',ExpiryNotice::LEGAL,2);
    $perform('accountant',ExpiryNotice::BACK,3,0,['review_reason'=>'Уточнить ставку']);
    $perform('manager',ExpiryNotice::SUBMIT,4);
    $perform('lawyer',ExpiryNotice::LEGAL,5);
    $perform('accountant',ExpiryNotice::FINANCE,6);
    $approved=ExpiryNotice::read($db,$base,$end);
    if (ExpiryNotice::reviewStage($approved)!=='approved' || $approved['state']!=='draft'
        || Importer::canonicalJson($approved['offer'])!==Importer::canonicalJson($draft['offer']) || isset($approved['sent'])) {
        throw new RuntimeException('Approval must preserve the terms and must not send the notice.');
    }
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
