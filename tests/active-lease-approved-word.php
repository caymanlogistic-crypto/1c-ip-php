<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\Documents;

$db=DB::pdo();
$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$schema)
    || $db->query('SELECT CURRENT_USER()')->fetchColumn()!==$schema.'@127.0.0.1') {
    throw new RuntimeException('An isolated task DB is required.');
}

$db->beginTransaction();
try {
    $contract=(int)$db->query('SELECT MAX(id)+1 FROM contracts')->fetchColumn();
    $party=(int)$db->query('SELECT id FROM parties LIMIT 1')->fetchColumn();
    $lawyer=(int)$db->query("SELECT id FROM users WHERE role='lawyer' LIMIT 1")->fetchColumn();
    $db->prepare("INSERT INTO contracts(id,party_id,number,status,source_json)
        VALUES(?,?,'TEST-APPROVED-WORD','active','{}')")->execute([$contract,$party]);
    $insert=$db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'contract',?,?,'lawyer-file',?,?,REPEAT('0',64),?)");
    $approved=bin2hex(random_bytes(16));
    $newer=bin2hex(random_bytes(16));
    $pdf=bin2hex(random_bytes(16));
    $insert->execute([$approved,$contract,1,'Approved.docx','approved.docx','application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
    $insert->execute([$newer,$contract,2,'New draft.docx','draft.docx','application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
    $insert->execute([$pdf,$contract,2,'Approved.pdf','approved.pdf','application/pdf']);
    if (Documents::approvedContractWord($db,$contract)!==null) throw new RuntimeException('No unapproved Word may be shown.');
    $db->prepare("INSERT INTO rental_approvals(entity_type,entity_id,role,baseline_hash,file_id,actor_id)
        VALUES('contract',?,'lawyer',REPEAT('0',64),?,?)")->execute([$contract,$approved,$lawyer]);
    if (Documents::approvedContractWord($db,$contract)!==$approved) throw new RuntimeException('Use the approved revision.');
    $db->prepare("UPDATE rental_approvals SET file_id=? WHERE entity_type='contract' AND entity_id=? AND role='lawyer'")
        ->execute([$pdf,$contract]);
    if (Documents::approvedContractWord($db,$contract)!==null) throw new RuntimeException('Do not substitute an older Word for an approved PDF.');
    echo "PASS: exact approved Word, unapproved and PDF-only cases.\n";
} finally {
    $db->rollBack();
}
