<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{Availability, ContinuousLease, ContractDraft, DirectoryScope, Documents, Evidence,
    ExpiryContinuation, FileOrder, Occupancy, ReturnAct, Service};

$db=DB::pdo();
$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
$copy=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
if (PHP_SAPI!=='cli' || ($copy['database'] ?? '')!==$schema || empty($copy['isolated_test_data'])
    || $db->query('SELECT CURRENT_USER()')->fetchColumn()!==$schema.'@127.0.0.1'
    || !preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$schema) || getenv('IPPHP_ALLOW_EXTERNAL')) {
    throw new RuntimeException('Verified isolated task DB required.');
}

function check(bool $valid,string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}
function refuse(Closure $operation,string $message): void
{
    try { $operation(); }
    catch (RuntimeException $error) { check(str_contains($error->getMessage(),$message),$error->getMessage()); return; }
    throw new RuntimeException('Unexpected acceptance: '.$message);
}
function setActor(PDO $db,string $role): void
{
    $q=$db->prepare('SELECT u.id,u.auth_version FROM users u JOIN role_profiles p ON u.role=p.role_id WHERE u.active=1 AND p.kind=? ORDER BY u.id LIMIT 1');
    $q->execute([$role]);
    $actor=$q->fetch();
    $_SESSION=['user_id'=>$actor['id'],'auth_version'=>$actor['auth_version']];
}
function runCommand(string $action,array $fields): array
{
    return Service::command($action,$fields+['command_key'=>bin2hex(random_bytes(16))]);
}

$file=null;
$db->beginTransaction();
try {
    $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE');
    setActor($db,'manager');
    $now=new DateTimeImmutable('today');
    $start=$now->format('Y-m-d');
    $yesterday=$now->modify('-1 day')->format('Y-m-d');
    $earlier=$now->modify('-11 months')->format('Y-m-d');
    $future=$now->modify('+11 months')->format('Y-m-d');
    $party=(int)$db->query('SELECT MAX(id)+1 FROM parties')->fetchColumn();
    $old=(int)$db->query('SELECT MAX(id)+1 FROM contracts')->fetchColumn();
    $office=(int)$db->query('SELECT MAX(id)+1 FROM rental_objects')->fetchColumn();
    $parents=$db->query('SELECT id,number,source_json FROM cadastre WHERE rentable=1 ORDER BY id')->fetchAll();
    $cadastre=array_values(array_filter($parents,DirectoryScope::realCadastre(...)))[0]['id'];
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Учебный арендатор продолжения','{}')")->execute([$party]);
    $db->prepare("INSERT INTO rental_objects(id,name,type,cadastre_id,active,source_json) VALUES(?,'Учебный офис 412','Офис',?,1,'{}')")
        ->execute([$office,$cadastre]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,start_date,end_date,finish_date,amount,status,signed,source_json)
        VALUES(?,?,?,?,?,?,10000,'reconciling',0,'{}')")->execute([$old,'OLD-'.$old,$party,$earlier,$yesterday,$yesterday]);
    Occupancy::insert($db,'contract_objects',['contract_id'=>$old,'object_id'=>$office],null);
    $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json) VALUES(?,?,?,?,10000,'{}')")
        ->execute([$old,$office,$earlier,$yesterday]);
    $original=Service::get($db,'contracts',$old);
    $draft=['intent'=>'draft','start_date'=>$start,'end_date'=>$future,'document_date'=>$start,'party_id'=>$party,
        'objects'=>[$office],'term_amount'=>[$office=>'11000.00'],'amount'=>'11000.00',
        'billing_exception'=>[$office=>['enabled'=>'1','reason'=>'Учебный ошибочный флажок']]];
    $new=(int)runCommand('contract.create',$draft)['id'];
    refuse(fn()=>Service::available($db,[$office],$start,$future,$new,$party),'Финальная сверка');
    $link=['id'=>$new,'predecessor'=>$old,'version'=>Service::get($db,'contracts',$new)['version'],'continuous_confirmed'=>'1'];
    setActor($db,'accountant');
    refuse(fn()=>runCommand(ContinuousLease::SAVE,$link),'Действие недоступно');
    setActor($db,'manager');
    $commandKey=bin2hex(random_bytes(16));
    $ok=Service::command(ContinuousLease::SAVE,$link+['command_key'=>$commandKey]);
    check(Service::command(ContinuousLease::SAVE,$link+['command_key'=>$commandKey])===$ok,'The same command is idempotent.');
    $linked=Service::get($db,'contracts',$new);
    check(!isset(ContractDraft::input($linked)['billing_exception']),'The unused billing exception is cleared only in the draft.');
    check(Service::get($db,'contracts',$old)===$original,'Linking must not change the original agreement.');
    check((int)Occupancy::leasesOn($start,$office)[$office]['id']===$old,'The office still has its original tenant.');
    $items=array_column(Availability::items($start,$future,$new,null,true,$old),null,'id');
    check($items[$office]['available'],'The linked successor can keep the office.');
    refuse(fn()=>Service::available($db,[$office],$start,$future,null,null),'Финальная сверка');
    $submit=array_replace(ContractDraft::input($linked),['id'=>$new,'version'=>$linked['version'],'number'=>$linked['number'],'intent'=>'submit']);
    refuse(fn()=>runCommand('contract.edit',array_replace($submit,['start_date'=>$yesterday])),'начало на следующий день');
    $result=runCommand('contract.edit',$submit);
    check(Service::get($db,'contracts',$new)['status']==='legal','The successor reaches legal review.');
    check(Service::get($db,'contracts',$old)===$original,'Submission does not close or modify the previous agreement.');
    check(ReturnAct::alternative($db,$original)===[],'A draft link is not evidence that the tenant continued.');

    // Fixture for the already completed legal and financial steps. Use the normal sign command below.
    $db->prepare("UPDATE contracts SET status='active' WHERE id=?")->execute([$new]);
    check((int)Occupancy::leasesOn($start,$office)[$office]['id']===$old,'An unsigned successor does not take over the space.');
    $record=Service::get($db,'contracts',$new);
    $name=bin2hex(random_bytes(16));
    $file=Documents::directory().'/'.$name.'.pdf';
    file_put_contents($file,"%PDF-1.4\n% synthetic signed contract\n%%EOF");
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES (?,'contract',?,?,'signed-contract','Учебный договор.pdf',?,?,'application/pdf')")
        ->execute([$name,$new,$record['version'],basename($file),hash_file('sha256',$file)]);
    FileOrder::assign($db,$name);
    runCommand('contract.sign',['id'=>$new,'version'=>$record['version'],'both_signed'=>'1']);
    check((int)Occupancy::leasesOn($yesterday,$office)[$office]['id']===$old,'The predecessor is kept on the last day.');
    check((int)Occupancy::leasesOn($start,$office)[$office]['id']===$new,'Only the signed successor takes over from the first day.');
    check((ReturnAct::alternative($db,$original)['continuous_rental']['file_id'] ?? null)===$name,'Final reconciliation uses the signed successor.');
    check(Service::get($db,'contracts',$old)===$original,'No artificial return or closing is recorded.');
    refuse(fn()=>Evidence::finish($db,$old),'проверка');
    echo "PASS: continuous tenancy, normal submission and signing, immutable predecessor, remaining financial/legal controls\n";
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().' at '.$error->getLine().PHP_EOL);
    $failed=true;
} finally {
    $db->rollBack();
    if ($file && is_file($file)) unlink($file);
}
if (!empty($failed)) exit(1);
