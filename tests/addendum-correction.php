<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{AddendumController, AddendumCorrection, AddendumEdoStatus, ApprovalRegistry, Evidence, Importer, PacketEdoDelivery, Scheduler, Service};

if (PHP_SAPI !== 'cli') throw new RuntimeException('Run this test from the command line.');
set_exception_handler(static function(Throwable $error): never {
    fwrite(STDERR,$error->getMessage().' @ '.$error->getFile().':'.$error->getLine().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});
$db = DB::pdo();
$connection = $db->query('SELECT DATABASE() db,CURRENT_USER() account')->fetch();
$receipt = json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
if (!preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$connection['db']) || $connection['account']!==$connection['db'].'@127.0.0.1'
    || $receipt['database']!==$connection['db'] || empty($receipt['isolated_test_data'])
    || str_replace('\\','/',$receipt['app_root'])!==str_replace('\\','/',APP_ROOT) || getenv('IPPHP_ALLOW_EXTERNAL')) {
    throw new RuntimeException('Verified isolated task DB required.');
}

function assertCorrection(bool $ok, string $failure): void
{
    if (!$ok) throw new RuntimeException($failure);
}

function correctionActor(PDO $db, string $role): void
{
    $query = $db->prepare('SELECT id,auth_version FROM users WHERE role=? AND active=1 ORDER BY id LIMIT 1');
    $query->execute([$role]);
    $actor = $query->fetch();
    assertCorrection((bool)$actor, 'Test role required: '.$role);
    $_SESSION = ['user_id'=>$actor['id'], 'auth_version'=>$actor['auth_version']];
}

function refuseCorrection(callable $call, int $status): void
{
    try {
        $call();
    } catch (RuntimeException $error) {
        if ($error->getCode() !== $status) throw $error;
        return;
    }
    throw new RuntimeException('Expected error '.$status);
}

$db->beginTransaction();
try {
    $key = static fn(): string => bin2hex(random_bytes(16));
    $nextId = static fn(string $table): int => (int)$db->query('SELECT COALESCE(MAX(id),900000)+1 FROM '.$table)->fetchColumn();
    $today = date('Y-m-d');
    $party = $nextId('parties');
    $recipient=['inn'=>'7701234560','kpp'=>'770101001','edo_id'=>'00000000-0000-0000-0000-000000000022'];
    $db->prepare("INSERT INTO parties(id,name,inn,kpp,edo,edo_id,source_json)
        VALUES(?,'Учебный контрагент для исправления ДС',?,?,'Диадок',?,'{}')")->execute([$party,...array_values($recipient)]);
    $contract = $nextId('contracts');
    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,source_json)
        VALUES(?,'35-УЧ-ДАТА',?,?,?,DATE_ADD(?,INTERVAL 1 YEAR),25000,'active',1,'{}')")
        ->execute([$contract,$party,$today,$today,$today]);
    $contractBefore = Service::get($db,'contracts',$contract);
    $create = $db->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,applied,document_date,effective_date,amount,base_hash,source_json)
        VALUES(?,?,?,'change',?,?,?,?,'28000',?,'{}')");
    $documentIds = [];
    foreach ([['approved',0],['signed',0],['signed',1],['draft',0]] as $i=>[$state,$applied]) {
        $id = $nextId('rental_documents');
        $create->execute([$id,$contract,'4-ТЕСТ-'.($i+1),$state,$applied,$today,$today,Evidence::documentBase($db,$contract)]);
        $documentIds[]=$id;
    }
    [$awaiting, $signed, $applied, $draft] = $documentIds;
    $original = $key();
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'document',?,1,'signed-addendum','original.pdf','original.pdf',?,'application/pdf')")
        ->execute([$original,$signed,str_repeat('a',64)]);
    $fileBefore = $db->query("SELECT * FROM rental_files WHERE id=".$db->quote($original))->fetch();
    $documentBefore = array_map(fn(int $id)=>Service::get($db,'rental_documents',$id),$documentIds);
    $reason = 'В переданном файле указан неверный год.';
    $request = ['id'=>$awaiting,'version'=>1,'command_key'=>$key(),'reason'=>$reason,'already_in_edo'=>'1'];

    correctionActor($db,'lawyer');
    $_GET = ['q'=>'35-УЧ-ДАТА'];
    $registry = ApprovalRegistry::page();
    assertCorrection(str_contains($registry,'/rental/document?id='.$awaiting.'"')
        && !str_contains($registry,'/rental/document?id='.$signed.'"')
        && !str_contains($registry,'/rental/document?id='.$applied.'"'),
        'Completed addenda must leave Approvals while an unsigned draft in the workflow remains.');
    refuseCorrection(fn()=>Service::command(AddendumCorrection::REQUEST,$request),403);
    correctionActor($db,'accountant');
    refuseCorrection(fn()=>Service::command(AddendumCorrection::REQUEST,array_replace($request,['already_in_edo'=>''])),422);
    refuseCorrection(fn()=>Service::command(AddendumCorrection::REQUEST,array_replace($request,['id'=>$draft])),403);
    $first = Service::command(AddendumCorrection::REQUEST,$request);
    assertCorrection($first===Service::command(AddendumCorrection::REQUEST,$request),'Duplicate request changed receipt.');
    refuseCorrection(fn()=>Service::command(AddendumCorrection::REQUEST,array_replace($request,['command_key'=>$key()])),409);
    foreach ([$signed,$applied] as $id) {
        Service::command(AddendumCorrection::REQUEST,array_replace($request,['id'=>$id,'command_key'=>$key()]));
    }
    $confirm = ['id'=>$awaiting,'version'=>1,'command_key'=>$key(),
        'correction_key'=>$request['command_key'],'corrected_document_date'=>'2026-12-07'];
    refuseCorrection(fn()=>Service::command(AddendumCorrection::CONFIRM,$confirm),403);
    foreach (['document.send','document.edo-draft'] as $action) {
        refuseCorrection(fn()=>Service::command($action,['id'=>$awaiting,'version'=>1,'command_key'=>$key()]),409);
    }
    refuseCorrection(fn()=>Service::command('document.apply',['id'=>$signed,'version'=>1,'command_key'=>$key()]),409);
    $schedule = Scheduler::dated($today,true);
    assertCorrection(!in_array('document-effective:'.$signed,$schedule['applied'],true),'Schedule applied an incorrect document.');
    assertCorrection(in_array('document-effective:'.$signed,array_column($schedule['blocked'],'key'),true),'Schedule did not flag the correction.');

    correctionActor($db,'lawyer');
    $_GET = ['id'=>$awaiting];
    assertCorrection(str_contains(AddendumController::card(),'Подтвердить исправленную дату'),'Lawyer cannot enter date from the card.');
    $_GET = ['flag'=>'mine','q'=>'35-УЧ-ДАТА'];
    $registry = ApprovalRegistry::page();
    assertCorrection(str_contains($registry,'Исправление даты ДС у юриста') && str_contains($registry,'4-ТЕСТ-1'),'Pending correction is missing in My Action.');
    assertCorrection(str_contains($registry,'/rental/document?id='.$signed.'"')
        && str_contains($registry,'/rental/document?id='.$applied.'"'),
        'The lawyer must still see correction tasks on signed or applied addenda.');
    refuseCorrection(fn()=>Service::command(AddendumCorrection::CONFIRM,array_replace($confirm,['correction_key'=>$key()])),409);
    refuseCorrection(fn()=>Service::command(AddendumCorrection::CONFIRM,array_replace($confirm,['corrected_document_date'=>'2026-02-31'])),422);
    $result = Service::command(AddendumCorrection::CONFIRM,$confirm);
    assertCorrection($result===Service::command(AddendumCorrection::CONFIRM,$confirm),'Duplicate decision changed receipt.');
    refuseCorrection(fn()=>Service::command(AddendumCorrection::CONFIRM,array_replace($confirm,['command_key'=>$key()])),409);
    assertCorrection(AddendumCorrection::read($db,$awaiting)['approved_date']==='2026-12-07','Confirmed date missing.');
    correctionActor($db,'accountant');
    refuseCorrection(fn()=>Service::command('document.edo-draft',['id'=>$awaiting,'version'=>1,'command_key'=>$key()]),409);
    $_GET = ['id'=>$awaiting];
    $card = AddendumController::card();
    assertCorrection(str_contains($card,'07.12.2026') && !str_contains($card,'Отправить ДС и счета'),'Confirmed date or send guard missing from UI.');
    assertCorrection(Service::get($db,'contracts',$contract)===$contractBefore,'Existing rent terms were changed.');
    assertCorrection(array_map(fn(int $id)=>Service::get($db,'rental_documents',$id),$documentIds)===$documentBefore,'Original document or legal status was changed.');
    assertCorrection($db->query("SELECT * FROM rental_files WHERE id=".$db->quote($original))->fetch()===$fileBefore,'Original signed file was changed.');
    $events = $db->query("SELECT action FROM rental_events WHERE contract_id=".(int)$contract." AND action LIKE 'document.correction-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    assertCorrection($events===[AddendumCorrection::REQUEST,AddendumCorrection::REQUEST,AddendumCorrection::REQUEST,AddendumCorrection::CONFIRM],
        'Correction history is incomplete or contains duplicates.');

    $intent = $key();
    $wire = ['recipient'=>$recipient,'attachments'=>[['filename'=>'ДС.pdf','sha256'=>str_repeat('a',64)]]];
    $observed = ['outgoing_id'=>'00000000-0000-0000-0000-000000000024',
        'entity_id'=>'00000000-0000-0000-0000-000000000025','status'=>'signed'];
    $deliveryReceipt = AddendumEdoStatus::observed(['draft_id'=>'00000000-0000-0000-0000-000000000023'],$observed);
    $db->prepare("INSERT INTO rental_delivery_intents(id,request_key,provider,operation,entity_type,entity_id,entity_version,
        baseline_hash,actor_id,payload_json,status,receipt_json) VALUES(?,?,'diadoc',?,'document',?,1,?,?,?,'draft',?)")
        ->execute([$intent,$intent,PacketEdoDelivery::OPERATION,$awaiting,hash('sha256',Importer::canonicalJson($wire)),
            $_SESSION['user_id'],Importer::json($wire),Importer::json($deliveryReceipt)]);
    $card = AddendumController::card();
    assertCorrection(str_contains($card,'Статус в Диадоке') && str_contains($card,'Подписано в Диадоке')
        && str_contains($card,'07.12.2026') && !str_contains($card,'Подтвердите отправку в окне'),
        'Observed EDO signature hid the approved date or showed the stale send instruction.');
    $revoked = AddendumEdoStatus::observed($deliveryReceipt,array_replace($observed,['status'=>'revoked']));
    $db->prepare('UPDATE rental_delivery_intents SET receipt_json=? WHERE id=?')->execute([Importer::json($revoked),$intent]);
    correctionActor($db,'manager');
    $card=AddendumController::card();
    assertCorrection(str_contains($card,'Аннулировано в Диадоке') && str_contains($card,'07.12.2026'),'Observed revocation hid the approved date.');
    Service::command('document.cancel',['id'=>$awaiting,'version'=>1,'command_key'=>$key(),'reason'=>'Аннулировано в Диадоке']);
    $card=AddendumController::card();
    assertCorrection(str_contains($card,'Проект аннулирован') && str_contains($card,'07.12.2026')
        && AddendumCorrection::read($db,$awaiting)['approved_date']==='2026-12-07',
        'Closing the old version hid the approved date in the historical card.');
    echo "PASS: accountant handoff, legal review, replay, permissions, scheduler, preserved files and terms, and history after EDO revocation and local closure.\n";
} finally {
    $db->rollBack();
}
