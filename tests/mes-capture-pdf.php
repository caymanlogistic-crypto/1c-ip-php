<?php
declare(strict_types=1);

use Modules\Integrations\{CabinetFileArchive,CaptureFiles,PrivateStore,Support};

$root = isset($argv[1]) ? realpath($argv[1]) : false;
if (!$root || !is_dir($root) || scandir($root)!==['.','..']) {
    throw new RuntimeException('An empty isolated fixture directory must be supplied');
}
define('APP_ROOT',$root);
putenv('APP_STAND=ui');
putenv('IPPHP_ALLOW_EXTERNAL');
spl_autoload_register(static function (string $class): void {
    $prefix = 'Modules\\Integrations\\';
    if (str_starts_with($class,$prefix)) {
        require dirname(__DIR__).'/modules/integrations/'.substr($class,strlen($prefix)).'.php';
    }
});

$dbPath = $root.DIRECTORY_SEPARATOR.'case.sqlite';
$db = new Pdo\Sqlite('sqlite:'.$dbPath);
if (realpath($db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'])!==realpath($dbPath)) {
    throw new RuntimeException('Wrong fixture database');
}
$db->createFunction('NOW',static fn(int $digits): string => '2026-12-24 13:15:00.000000',1);
$db->exec(<<<'SQL'
    CREATE TABLE integration_connections (provider TEXT,enabled INTEGER,revision INTEGER,config_json TEXT);
    CREATE TABLE integration_runs (id TEXT,provider TEXT,operation TEXT,request_key TEXT,actor_id INTEGER,
        revision INTEGER,fingerprint TEXT,status TEXT,result_code TEXT,coverage_json TEXT,created_at TEXT,finished_at TEXT);
    CREATE TABLE external_documents (id TEXT,provider TEXT,source_id TEXT,document_date TEXT,
        version INTEGER,raw_path TEXT,raw_sha256 TEXT);
    CREATE TABLE external_document_versions (document_id TEXT,version INTEGER,raw_path TEXT,raw_sha256 TEXT);
    CREATE TABLE external_files (id TEXT);
    CREATE TABLE external_fetch_attempts (id TEXT,document_id TEXT,document_version INTEGER,operation TEXT,
        status TEXT,actor_id INTEGER,request_key TEXT,result_code TEXT,receipt_path TEXT,file_id TEXT);
    CREATE TABLE integration_captures (id TEXT,status TEXT);
    CREATE TABLE integration_capture_documents (capture_id TEXT,source_id TEXT,provider TEXT,native_source_id TEXT,
        raw_sha256 TEXT,raw_path TEXT,target_document_id TEXT);
    CREATE TABLE integration_capture_blobs (capture_id TEXT,sha256 TEXT,byte_size INTEGER,private_path TEXT,
        available INTEGER,source_status TEXT);
    CREATE TABLE integration_capture_file_refs (source_id TEXT,capture_id TEXT,owner_key TEXT,original_name TEXT,
        content_type TEXT,role TEXT,blob_sha256 TEXT,target_document_id TEXT,namespace TEXT,link_status TEXT);
    INSERT INTO integration_connections VALUES ('mosenergo',1,1,'{"access_reference":"fixture"}'),
        ('pik',1,1,'{"access_reference":"fixture"}');
    SQL
);
mkdir($root.'/.local',0700);
file_put_contents($root.'/.local/cabinet-hourly-read.json',Support::json(['scope'=>'hourly-cabinet-read','profiles'=>[
    'mosenergo'=>['reference'=>'fixture','revision'=>1],
    'pik'=>['reference'=>'fixture','revision'=>1],
]]));
$store = new PrivateStore($root.'/store',str_repeat('t',32));
mkdir(CaptureFiles::directory().'/blobs',0700,true);
$raw = hash('sha256','{}');
$rawPath = 'capture-documents/'.$raw;
$document = 'a0bcdef1123456789012345678901234';
$owner = 'A0BCDEF1-1234-5678-9012-345678901234';
$capture = str_repeat('c',64);
$pdf = "%PDF-1.7\n% archived fixture\n";
$sha = hash('sha256',$pdf);
$path = CaptureFiles::directory().'/blobs/'.$sha;
file_put_contents($path,$pdf);
$db->prepare("INSERT INTO external_documents VALUES (?,'mosenergo','provider-key','2026-10-31',1,?,?)")
    ->execute([$document,$rawPath,$raw]);
$db->prepare('INSERT INTO external_document_versions VALUES (?,1,?,?)')->execute([$document,$rawPath,$raw]);
$db->prepare("INSERT INTO integration_captures VALUES (?,'complete')")->execute([$capture]);
$db->prepare("INSERT INTO integration_capture_documents VALUES (?,?,'mosenergo','provider-key',?,?,?)")
    ->execute([$capture,$document,$raw,$rawPath,$document]);
$db->prepare("INSERT INTO integration_capture_blobs VALUES (?,?,?,?,1,'verified')")
    ->execute([$capture,$sha,strlen($pdf),'blobs/'.$sha]);
$db->prepare("INSERT INTO integration_capture_file_refs VALUES ('pdf-reference',?,?,'bill.pdf','application/pdf',
    'print',?,?,'external_documents','source-owner-exact')")->execute([$capture,$owner,$sha,$document]);
$db->prepare("INSERT INTO external_fetch_attempts VALUES ('legacy',?,1,'pdf','uncertain',0,'legacy-key',
    'FILE_BINDING_FAILED',NULL,NULL)")->execute([$document]);

$archive = new CabinetFileArchive($db,$store);
$run = static fn(string $provider='mosenergo'): array => $archive->run($provider,'2026-10-01','2026-12-24',hrtime(true)/1e9+10);
$expect = static function (array $result, bool $saved): void {
    if ($result['status']!==($saved?'success':'partial') || $result['required']!==1
        || $result['saved']!==(int)$saved || $result['new_files']!==0 || $result['blocked']!==(int)!$saved
        || ($result['archive_saved']??0)!==(int)$saved) {
        throw new RuntimeException('Unexpected archive coverage '.json_encode($result,JSON_THROW_ON_ERROR));
    }
};
$expect($run(),true);
foreach ([
    "UPDATE external_fetch_attempts SET status='pending'",
    "UPDATE external_fetch_attempts SET result_code='FILE_RESULT_UNKNOWN_NO_REPLAY'",
    'UPDATE external_documents SET version=2',
    "UPDATE external_document_versions SET raw_sha256='different'",
    "UPDATE integration_capture_documents SET raw_sha256='different'",
    "UPDATE integration_capture_documents SET native_source_id='another-document'",
    "UPDATE integration_capture_file_refs SET owner_key='01234567-1234-5678-9012-345678901234'",
    "UPDATE integration_capture_file_refs SET link_status='unresolved'",
    "UPDATE integration_captures SET status='pending'",
    "UPDATE integration_capture_file_refs SET content_type='application/json'",
    "UPDATE integration_capture_file_refs SET role='source'",
    'UPDATE integration_capture_blobs SET available=0',
    'UPDATE integration_capture_blobs SET byte_size=byte_size+1',
] as $change) {
    $db->beginTransaction();
    $db->exec($change);
    $expect($run(),false);
    $db->rollBack();
}
file_put_contents($path,str_replace('archived','corrupt!',$pdf));
$expect($run(),false);
file_put_contents($path,$pdf);
$expect($run(),true);
$db->beginTransaction();
$db->exec("UPDATE external_documents SET provider='pik'");
$expect($run('pik'),false);
$db->rollBack();

if ((int)$db->query('SELECT COUNT(*) FROM external_fetch_attempts')->fetchColumn()!==1
    || $db->query('SELECT status FROM external_fetch_attempts')->fetchColumn()!=='uncertain'
    || (int)$db->query('SELECT COUNT(*) FROM external_files')->fetchColumn()!==0
    || (int)$db->query("SELECT COUNT(*) FROM integration_runs WHERE result_code='CABINET_FILES_SAVED'")->fetchColumn()!==2) {
    throw new RuntimeException('An archive check wrote a live attempt or failed to record coverage');
}
echo "MES archive coverage accepts a verified exact PDF without a live attempt and rejects unsafe candidates\n";
