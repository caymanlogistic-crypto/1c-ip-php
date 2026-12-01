<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\{Config,Registry,Support,YakovlevImport,YakovlevPage};

$db=DB::pdo();
if (PHP_SAPI!=='cli' || $db->query('SELECT DATABASE()')->fetchColumn()!=='ipphp_task_yak_requisites') {
    throw new RuntimeException('An isolated Yakovlev requisites fixture is required.');
}
$expect=static function(bool $ok,string $description): void {
    if (!$ok) throw new RuntimeException($description);
};
$actor=(int)$db->query("SELECT id FROM users WHERE username='yakovlev-fixture-admin'")->fetchColumn();
if (!$actor) {
    $db->prepare("INSERT INTO users(username,name,role,password_hash,active) VALUES('yakovlev-fixture-admin','Локальный администратор','admin',?,1)")
        ->execute([password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
    $actor=(int)$db->lastInsertId();
}
$expectedKpp='990001001';
$otherKpp='990002001';
$legal=Support::uuid();
$postal=Support::uuid();
$untyped=Support::uuid();
$kinds=[
    $legal=>['Тип'=>'Адрес','PredefinedDataName'=>'ЮрАдресКонтрагента'],
    $postal=>['Тип'=>'Адрес','PredefinedDataName'=>'ПочтовыйАдресКонтрагента'],
    $untyped=>['Тип'=>'Адрес','Description'=>'Бывший юридический адрес'],
];
$next=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
$makeParty=static function(string $ref,?string $kpp=null,string $inn='9900007196') use ($db,&$next): int {
    $id=$next++;
    $db->prepare("INSERT INTO parties(id,name,inn,kpp,legal_address,source_json) VALUES(?,'Учебная организация',?,?,NULL,?)")
        ->execute([$id,$inn,$kpp,Support::json(['source_party_guid'=>$ref])]);
    return $id;
};
$makeDocument=static function(string $ref,bool $deleted=false) use($expectedKpp,$legal,$postal,$untyped): array {
    return ['kind'=>'parties','fields'=>['record'=>[
        'Ref_Key'=>$ref,'DataVersion'=>'AAAAAAExample=','IsFolder'=>false,'DeletionMark'=>$deleted,
        'Description'=>'Учебная организация','НаименованиеПолное'=>'ООО «Учебная организация»',
        'ИНН'=>'9900007196','КПП'=>$expectedKpp,'ЮридическоеФизическоеЛицо'=>'ЮридическоеЛицо',
        'КонтактнаяИнформация'=>[
            ['Тип'=>'Адрес','Вид_Key'=>$untyped,'Представление'=>'Фактический адрес'],
            ['Тип'=>'Адрес','Вид_Key'=>$legal,'Представление'=>'Юридический адрес'],
            ['Тип'=>'Адрес','Вид_Key'=>$postal,'Представление'=>'Почтовый адрес'],
        ],
    ]]];
};
$ref=Support::uuid();
$target=$makeParty($ref);
$conflict=Support::uuid();
$conflictingParty=$makeParty($conflict,$otherKpp);
$duplicate=Support::uuid();
$firstDuplicate=$makeParty($duplicate);
$secondDuplicate=$makeParty($duplicate);
$mismatch=Support::uuid();
$wrongInn=$makeParty($mismatch,inn:'9900007188');
$deleted=Support::uuid();
$deletedParty=$makeParty($deleted);
$documents=[$makeDocument($ref),$makeDocument($conflict),$makeDocument($duplicate),$makeDocument($mismatch),$makeDocument($deleted,true)];
$import=static function(bool $apply) use($db,$actor,$documents,$kinds): array {
    $batch=Support::uuid();
    $request=Support::uuid();
    $scope=['kind'=>'yakovlev-parties','scope_limited'=>true];
    if ($apply) $scope['party_requisites']=true;
    $db->prepare("INSERT INTO integration_runs(id,provider,operation,request_key,actor_id,revision,fingerprint,status,coverage_json)
        VALUES(?,?,'yakovlev-load',?,?,1,?,'pending',?)")
        ->execute([$batch,YakovlevImport::PROVIDER,$request,$actor,hash('sha256',Support::json($scope)),Support::json(['scope'=>$scope])]);
    return (new Registry($db,Config::store()))->import(YakovlevImport::PROVIDER,Support::json([
        'provider'=>YakovlevImport::PROVIDER,'scope'=>$scope,'documents'=>$documents,'context'=>['party_address_kinds'=>$kinds],
    ]),$actor,$request,$batch)['coverage'];
};
$party=static function(int $id) use($db): array {
    $q=$db->prepare('SELECT kpp,legal_address,postal_address,version FROM parties WHERE id=?');
    $q->execute([$id]);
    return $q->fetch();
};

$import(false);
$expect($party($target)['kpp']===null,'Archive-only imports never modify a directory card.');
$coverage=$import(true);
$expect($coverage['changes']['unchanged']===count($documents),'Existing archived values can fill a directory even when the archive has not changed.');
$expect($coverage['party_requisites']===['linked'=>4,'updated'=>1,'review'=>3], 'Import exposes totals for updated and disputed organizations.');
$expect($party($target)===['kpp'=>$expectedKpp,'legal_address'=>'Юридический адрес','postal_address'=>'Почтовый адрес','version'=>2],
    'Only the verified KPP and typed addresses enter the existing ERP card.');
$expect($party($conflictingParty)['kpp']===$otherKpp && $party($conflictingParty)['legal_address']===null,
    'A conflicting KPP preserves the ERP card including its other fields.');
foreach ([$firstDuplicate,$secondDuplicate,$wrongInn,$deletedParty] as $untouched) {
    $expect($party($untouched)['kpp']===null,'Ambiguous, deleted or tax-identity-mismatched cards are left intact.');
}
$repeat=$import(true);
$expect($repeat['party_requisites']['updated']===0 && $party($target)['version']===2,'Repeating the refresh does not change the version.');
$audit=$db->prepare("SELECT user_id,after_json FROM audit_log WHERE entity_type='party' AND entity_id=? AND action='onec-yakovlev.party-requisites'");
$audit->execute([(string)$target]);
$entries=$audit->fetchAll();
$expect(count($entries)===1 && (int)$entries[0]['user_id']===$actor && Support::decode($entries[0]['after_json'])['source_ref']===$ref,
    'The single audit record keeps the actor and the source reference.');

$profile=$db->query('SELECT id,auth_version FROM users WHERE id='.$actor)->fetch();
$_SESSION=['user_id'=>(int)$profile['id'],'auth_version'=>(int)$profile['auth_version']];
$_GET=['tab'=>'parties','q'=>$expectedKpp];
$html=YakovlevPage::handle();
$expect(str_contains($html,'КПП из 1С') && str_contains($html,'ООО «Учебная организация»') && str_contains($html,$expectedKpp),
    'The authorized list shows full name and KPP and searches by KPP.');
$_GET=['tab'=>'history'];
$expect(str_contains(YakovlevPage::handle(),'Дополнено 1 · Требуют сверки 3'),
    'The loading journal reports card updates and issues separately from archive changes.');
$db->prepare("INSERT INTO users(username,name,role,password_hash,active) VALUES(?,'Учебный менеджер','manager',?,1)")
    ->execute(['yakovlev-fixture-'.bin2hex(random_bytes(6)),password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
$_SESSION=['user_id'=>(int)$db->lastInsertId(),'auth_version'=>1];
try {
    YakovlevPage::handle();
    throw new LogicException('A role without integration rights opened the connection.');
} catch (RuntimeException $error) {
    $expect($error->getCode()===403,'The connection still requires integration rights.');
}
echo "PASS Yakovlev party archive, directory projection, conflicts and repeat.\n";
