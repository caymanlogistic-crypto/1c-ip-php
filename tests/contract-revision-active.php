<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Rental\{ActiveLeaseCard,Availability,ContractRevision,Documents,FileOrder,Importer,LegalHandoffCard,PacketEdoDelivery,Service};

$db=DB::pdo();
$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
if (PHP_SAPI!=='cli' || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$schema)
    || $db->query('SELECT CURRENT_USER()')->fetchColumn()!==$schema.'@127.0.0.1'
    || getenv('APP_STAND') || getenv('IPPHP_ALLOW_EXTERNAL') || getenv('IPPHP_RENTAL_MAX_POSTCOMMIT')) {
    throw new RuntimeException('An isolated task DB with external actions disabled is required.');
}

function expectRevision(bool $expected,string $message): void
{
    if (!$expected) throw new RuntimeException($message);
}

function revisionActor(PDO $db,string $role): void
{
    $select=$db->prepare('SELECT id,auth_version FROM users WHERE role=? AND active=1 ORDER BY id LIMIT 1');
    $select->execute([$role]);
    $actor=$select->fetch();
    expectRevision((bool)$actor,'Missing test role '.$role.'.');
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>$actor['auth_version']];
}

$id=(int)($argv[1]??0);
$contract=Service::get($db,'contracts',$id);
expectRevision($contract['status']==='active' && ContractRevision::available($contract),'Use a future, unsigned synthetic active contract.');
$oldPacket=PacketEdoDelivery::latest($db,'contract',$id);
expectRevision(PacketEdoDelivery::endedForRevision($db,$contract),'Fixture must have a checked refusal for this version.');
$objectId=(int)array_key_first(\Modules\Rental\Occupancy::objects($db,$id,true));
$path=$argv[2]??'';
expectRevision($objectId>0 && is_file(Documents::directory().'/'.basename($path)),'Use a fixture with an office and a test Word file.');

$db->beginTransaction();
try {
    FileOrder::lock($db);
    revisionActor($db,'accountant');
    expectRevision(!str_contains(ActiveLeaseCard::render($contract),'Пересогласовать договор'),'An accountant can start a revision.');
    revisionActor($db,'manager');
    expectRevision(str_contains(ActiveLeaseCard::render($contract),'Пересогласовать договор'),'The manager has no revision entry point.');
    expectRevision(!ContractRevision::available(array_replace($contract,['signed'=>1])),'A signed contract can be revised.');
    expectRevision(!ContractRevision::available(array_replace($contract,['start_date'=>date('Y-m-d')])),'A commenced lease can be revised.');

    $fileId=bin2hex(random_bytes(16));
    $file=basename($path);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'contract',?,?,'tenant-amendments','Тестовая новая редакция.docx',?,?,'application/vnd.openxmlformats-officedocument.wordprocessingml.document')")
        ->execute([$fileId,$id,$contract['version'],$file,hash_file('sha256',Documents::directory().'/'.$file)]);
    FileOrder::assign($db,$fileId);
    $command=['id'=>$id,'version'=>$contract['version'],'command_key'=>bin2hex(random_bytes(16)),
        'reason'=>'Тест отказа арендатора','revision_files'=>['tenant-amendments'=>$fileId]];
    $receipt=Importer::decodeExact($oldPacket['receipt_json']);
    $receipt['observation']['status']='sent';
    $setReceipt=$db->prepare('UPDATE rental_delivery_intents SET receipt_json=? WHERE id=?');
    $setReceipt->execute([Importer::json($receipt),$oldPacket['id']]);
    try {
        Service::command(ContractRevision::ACTION,$command);
        throw new LogicException('A packet still awaiting signature allowed reassignment.');
    } catch (RuntimeException $error) {
        expectRevision($error->getCode()===409,'Expected a refusal or cancellation guard.');
    }
    $setReceipt->execute([$oldPacket['receipt_json'],$oldPacket['id']]);

    $invoiceQuery=$db->prepare('SELECT id,amount,paid,status,version FROM invoices WHERE contract_id=? ORDER BY id');
    $invoiceQuery->execute([$id]);
    $invoices=$invoiceQuery->fetchAll();
    $result=Service::command(ContractRevision::ACTION,$command);
    expectRevision($result===Service::command(ContractRevision::ACTION,$command),'The revision was duplicated on retry.');
    $current=Service::get($db,'contracts',$id);
    expectRevision($current['status']==='legal' && (int)$current['version']===(int)$contract['version']+1,'The new version did not reach legal review.');
    $currentPacket=PacketEdoDelivery::latest($db,'contract',$id);
    expectRevision($oldPacket['id']===$currentPacket['id'] && $oldPacket['receipt_json']===$currentPacket['receipt_json'],
        'The old Diadoc receipt was changed.');
    $invoiceQuery->execute([$id]);
    expectRevision($invoiceQuery->fetchAll()===$invoices,'Previously issued invoices were changed.');
    $occupancy=array_column(Availability::items($contract['start_date'],$contract['end_date']),null,'id');
    expectRevision(isset($occupancy[$objectId]) && !$occupancy[$objectId]['available'],'The reserved office is offered again.');
    try {
        Service::available($db,[$objectId],$contract['start_date'],$contract['end_date']);
        throw new LogicException('A conflicting contract was allowed for the reserved office.');
    } catch (RuntimeException $error) {
        expectRevision(str_contains($error->getMessage(),'Объект занят договором'),'Unexpected occupancy failure.');
    }
    $history=$db->prepare('SELECT snapshot_text FROM rental_contract_versions WHERE contract_id=? AND version=?');
    $history->execute([$id,$contract['version']]);
    expectRevision((bool)(Importer::decodeExact((string)$history->fetchColumn())['review']['legal']??[]),'The previous legal decision is missing from history.');
    revisionActor($db,'lawyer');
    $legal=LegalHandoffCard::render($current);
    expectRevision(str_contains($legal,$fileId) && str_contains($legal,'Тест отказа арендатора'),'The lawyer did not receive the exact Word and reason.');
    echo "PASS: active refusal, manager and lawyer paths, preserved history, invoice and occupancy, and replay guard.\n";
} finally {
    $db->rollBack();
}
