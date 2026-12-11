<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{AddendumEdoStatus, Importer, PacketEdoDelivery, RegistryState, Service};

set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
});

function check(bool $valid,string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

$db=DB::pdo();
$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,512,JSON_THROW_ON_ERROR);
check($db->query('SELECT DATABASE()')->fetchColumn()===$receipt['database']
    && str_starts_with($receipt['database'],'ipphp_task_') && realpath($receipt['app_root'])===realpath(APP_ROOT)
    && $receipt['isolated_test_data'],'Verified isolated database required.');
$db->beginTransaction();
try {
    $party=9000200;
    $contract=9000201;
    $document=9000202;
    $intent=bin2hex(random_bytes(16));
    $box='00000000-0000-0000-0000-000000000002';
    $sender='00000000-0000-0000-0000-000000000001';
    $draft='00000000-0000-0000-0000-000000000003';
    $out='00000000-0000-0000-0000-000000000004';
    $entity='00000000-0000-0000-0000-000000000005';
    $identity=['inn'=>'7701234560','kpp'=>'770101001','edo_id'=>$box];
    $wire=['recipient'=>$identity,'attachments'=>[['filename'=>'ДС.pdf','sha256'=>str_repeat('a',64)]]];
    $db->prepare("INSERT INTO parties(id,name,inn,kpp,edo,edo_id,source_json) VALUES(?,'Учебный арендатор',?,?,'Диадок',?,'{}')")
        ->execute([$party,$identity['inn'],$identity['kpp'],$box]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,status,source_json) VALUES(?,'Уч-52',?,'active','{}')")
        ->execute([$contract,$party]);
    $db->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,version,source_json)
        VALUES(?,?,'Уч-52','renewal','approved',3,'{}')")->execute([$document,$contract]);
    $actor=(int)$db->query('SELECT MIN(id) FROM users')->fetchColumn();
    $db->prepare("INSERT INTO rental_delivery_intents(id,request_key,provider,operation,entity_type,entity_id,entity_version,
        baseline_hash,actor_id,payload_json,status,receipt_json) VALUES(?,?,'diadoc',?,'document',?,3,?,?,?,'draft',?)")
        ->execute([$intent,$intent,PacketEdoDelivery::OPERATION,$document,hash('sha256',Importer::canonicalJson($wire)),
            $actor,Importer::json($wire),Importer::json(['draft_id'=>$draft,'sender'=>$sender,'recipient'=>$box])]);
    $status=null;
    $reader=static function(Closure $work) use (&$status,$draft,$out,$entity,$wire): array {
        return $work(static function(array $saved,array $files) use (&$status,$draft,$out,$entity,$wire): ?array {
            check($saved['draft_id']===$draft && Importer::canonicalJson($files)===Importer::canonicalJson($wire['attachments']),
                'Only the verified original draft and files are read.');
            return $status===null?null:['outgoing_id'=>$out,'entity_id'=>$entity,'status'=>$status];
        });
    };
    $record=Service::get($db,'rental_documents',$document);
    check(AddendumEdoStatus::sync($db,$reader)===['checked'=>1,'verified'=>0,'failed'=>0]
        && AddendumEdoStatus::forDocument($db,$record)===null,'Drafts stay in preparation.');
    foreach (['sent','signed','revoked'] as $status) {
        check(AddendumEdoStatus::sync($db,$reader)===['checked'=>1,'verified'=>1,'failed'=>0],'Each outgoing status is read once.');
        $observation=AddendumEdoStatus::forDocument($db,$record);
        $view=RegistryState::approval('document',$record,Service::get($db,'contracts',$contract),'accountant',[]);
        check($observation['status']===$status && $view['stage']===$observation['label']
            && $view['edo_filter']==='edo:'.$status,'The registry and document share the verified status.');
    }
    check(Service::get($db,'rental_documents',$document)===$record
        && PacketEdoDelivery::latest($db,'document',$document)['status']==='draft',
        'Status sync cannot apply a contract change or claim a send.');
    $db->prepare('UPDATE parties SET edo_id=? WHERE id=?')->execute([$draft,$party]);
    check(AddendumEdoStatus::forDocument($db,$record)===null
        && AddendumEdoStatus::sync($db,$reader)['failed']===1,'Changed recipient invalidates the observation.');
    $db->prepare('UPDATE rental_documents SET version=4 WHERE id=?')->execute([$document]);
    check(AddendumEdoStatus::sync($db,$reader)['checked']===0,'An old agreement version is excluded.');
    echo "PASS: automatic observed EDO stages, binding, storage, and no workflow or send side effects.\n";
} finally {
    $db->rollBack();
}
