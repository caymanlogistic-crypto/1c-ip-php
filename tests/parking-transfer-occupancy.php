<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\{ContractOccupancy,DB};
use Modules\Rental\{ArchivedRentCorrection,Importer,ObjectDirectory,Occupancy,Service};

$db=DB::pdo();
$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
if (!preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$schema) || PHP_SAPI!=='cli'
    || $db->query('SELECT CURRENT_USER()')->fetchColumn()!==$schema.'@127.0.0.1' || getenv('IPPHP_ALLOW_EXTERNAL')) {
    throw new RuntimeException('Verified isolated task DB required.');
}

function verify(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function reject(Closure $attempt,string $expected): void
{
    try { $attempt(); }
    catch (RuntimeException $error) { verify(str_contains($error->getMessage(),$expected),$error->getMessage()); return; }
    throw new RuntimeException('Expected an error: '.$expected);
}
function signIn(PDO $db,string $role): void
{
    $q=$db->prepare('SELECT id,auth_version FROM users WHERE role=? AND active=1 ORDER BY id LIMIT 1');
    $q->execute([$role]);
    $user=$q->fetch() ?: throw new RuntimeException('Test role is missing.');
    $_SESSION=['user_id'=>$user['id'],'auth_version'=>$user['auth_version']];
}
function inFreeWorkbook(): bool
{
    $_GET=['flag'=>'free','export'=>'xlsx','q'=>'1.13'];
    $path=tempnam(sys_get_temp_dir(),'parking-test-');
    try {
        file_put_contents($path,ObjectDirectory::page());
        $book=new ZipArchive();
        verify($book->open($path)===true,'Excel must be readable.');
        $sheet=$book->getFromName('xl/worksheets/sheet1.xml');
        $book->close();
        return str_contains($sheet,'>1.13<');
    } finally { unlink($path); }
}

$db->beginTransaction();
try {
    $id=970438;
    $object=1043;
    $date='2026-11-03';
    $end=max('2027-10-02',(new DateTimeImmutable('+3 months'))->format('Y-m-d'));
    signIn($db,'admin');
    $admin=(int)$_SESSION['user_id'];
    $doc="%PDF-1.4\n% synthetic signed-act fixture\n%%EOF";
    $hash=hash('sha256',$doc);
    $db->prepare("INSERT INTO feedback_tickets(id,author_id,author_name,description,request_key,request_hash)
        VALUES(53,?,'Test manager','Test transfer act',?,?)")->execute([$admin,bin2hex(random_bytes(16)),$hash]);
    $db->prepare("INSERT INTO feedback_ticket_files(ticket_id,position,filename,mime,contents_base64)
        VALUES(53,1,'test.pdf','application/pdf',?)")->execute([base64_encode($doc)]);
    $source=Importer::json(['imported'=>true,ContractOccupancy::EXCEPTIONS=>[$object=>['until'=>$end,'reason'=>'Test billing evidence']]]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,template_type,source_json)
        VALUES(?,'64',1016,'2026-11-02',?,?,25200,'active','parking',?)")->execute([$id,$date,$end,$source]);
    Occupancy::insert($db,'contract_objects',['contract_id'=>$id,'object_id'=>$object]);
    $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,effective_date,source_json)
        VALUES(?,?,?,?,25200,?,'{}')")->execute([$id,$object,$date,$end,$date]);

    $request=['id'=>$id,'version'=>1,'command_key'=>bin2hex(random_bytes(16)),'parking_transfer_sha256'=>$hash];
    signIn($db,'manager');
    verify(inFreeWorkbook(),'Billing-only parking must still appear in the initial workbook.');
    reject(fn()=>Service::command(ArchivedRentCorrection::ACTION,$request),'доступна администратору');
    signIn($db,'admin');
    reject(fn()=>Service::command(ArchivedRentCorrection::ACTION,array_replace($request,
        ['parking_transfer_sha256'=>str_repeat('0',64)])),'отличается от проверенного');
    $db->prepare("INSERT INTO contracts(id,number,party_id,start_date,end_date,amount,status,template_type,source_json)
        VALUES(?,'TEST-COMPETING-LEASE',1016,?,?,25200,'active','parking','{}')")->execute([$id+1,$date,$end]);
    Occupancy::insert($db,'contract_objects',['contract_id'=>$id+1,'object_id'=>$object]);
    reject(fn()=>Service::command(ArchivedRentCorrection::ACTION,$request),'Объект занят договором');
    $db->prepare("UPDATE contracts SET status='closed' WHERE id=?")->execute([$id+1]);
    $result=Service::command(ArchivedRentCorrection::ACTION,$request);
    verify(Service::command(ArchivedRentCorrection::ACTION,$request)==$result,'A retry must return the original receipt.');
    $contract=Service::get($db,'contracts',$id);
    verify([$contract['start_date'],$contract['end_date'],$contract['amount']]===[$date,$end,'25200.00'],
        'Lease dates and rent must stay as agreed.');
    verify(!isset(Occupancy::leasesOn('2026-11-02',$object)[$object]),'The act must not affect prior occupancy.');
    verify((int)Occupancy::leasesOn($date,$object)[$object]['id']===$id,'Parking must be occupied from the confirmed date.');
    signIn($db,'manager');
    verify(!inFreeWorkbook(),'Occupied parking must disappear from the manager workbook.');
} finally {
    $db->rollBack();
}
echo "PASS: transfer evidence, access, conflicting lease, dated occupancy, unchanged rent and Excel\n";

