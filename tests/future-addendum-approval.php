<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Rental\{AddendumBilling,Documents,Evidence,Importer,NativePacket,Service,SourceCalendar};

function checkFuture(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db=DB::pdo();
$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,32,JSON_THROW_ON_ERROR);
$schema=$db->query('SELECT DATABASE()')->fetchColumn();
checkFuture(PHP_SAPI==='cli' && preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$schema)===1
    && $db->query('SELECT CURRENT_USER()')->fetchColumn()===$schema.'@127.0.0.1'
    && $receipt['database']===$schema && $receipt['isolated_test_data']
    && str_replace('\\','/',$receipt['app_root'])===str_replace('\\','/',APP_ROOT)
    && !getenv('APP_STAND') && !getenv('IPPHP_ALLOW_EXTERNAL'),'Verified local database required');

function futureFixture(PDO $db,string $start,array &$files): array
{
    SourceCalendar::localTest()->recordReference($db);
    $first=new DateTimeImmutable($start);
    $startBefore=$first->modify('-11 months')->format('Y-m-01');
    $endBefore=$first->modify('-1 day')->format('Y-m-d');
    $newEnd=$first->modify('+10 months')->modify('last day of this month')->format('Y-m-d');
    $makeId=static fn(string $table)=>(int)$db->query("SELECT COALESCE(MAX(id),0)+1 FROM ".$table)->fetchColumn();
    $party=$makeId('parties');
    $object=$makeId('rental_objects');
    $contract=$makeId('contracts');
    $document=$makeId('rental_documents');
    $invoice=$makeId('invoices');
    $db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,'Учебный контрагент для ДС','{}')")->execute([$party]);
    $db->prepare("INSERT INTO rental_objects(id,name,type,area,source_json) VALUES(?,'Учебное место 1.47','Машиноместо',10,'{}')")
        ->execute([$object]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,status,version,start_date,end_date,amount,source_json)
        VALUES(?,?,?,'active',1,?,?,23100,?)")
        ->execute([$contract,'FUTURE-'.$contract,$party,$startBefore,$endBefore,Importer::json(['imported'=>true])]);
    $db->prepare('INSERT INTO contract_objects(contract_id,object_id) VALUES(?,?)')->execute([$contract,$object]);
    $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json) VALUES(?,?,?,?,23100,'{}')")
        ->execute([$contract,$object,$startBefore,$endBefore]);
    $db->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,effective_date,document_date,start_date,end_date,amount,base_hash,source_json)
        VALUES(?,?,'4','renewal','accounting',?,?,?,?,24717,?,'{}')")
        ->execute([$document,$contract,$start,date('Y-m-d'),$start,$newEnd,Evidence::documentBase($db,$contract)]);
    $db->prepare('INSERT INTO document_terms(document_id,object_id,start_date,end_date,amount) VALUES(?,?,?,?,24717)')
        ->execute([$document,$object,$start,$newEnd]);
    $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,status,source_json)
        VALUES(?,'УЧЕБНЫЙ СТАРЫЙ СЧЁТ',?,'Аренда',?,23100,'active','{}')")
        ->execute([$invoice,$contract,substr($endBefore,0,7)]);
    $db->prepare('INSERT INTO invoice_coverage(invoice_id,object_id,start_date,end_date) VALUES(?,?,?,?)')
        ->execute([$invoice,$object,substr($endBefore,0,7).'-01',$endBefore]);

    $path=Documents::directory();
    if (!is_dir($path)) mkdir($path,0700,true);
    $file=bin2hex(random_bytes(16));
    $filePath=$files[]=$path.'/'.$file.'.pdf';
    file_put_contents($filePath,Documents::renderPdf('<p>Учебная редакция допсоглашения</p>'));
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'document',?,1,'lawyer-file','Учебное ДС.pdf',?,?,'application/pdf')")
        ->execute([$file,$document,basename($filePath),hash_file('sha256',$filePath)]);
    $lawyer=$db->query("SELECT u.id FROM users u JOIN role_profiles p ON p.role_id=u.role WHERE p.kind='lawyer' AND u.active=1 ORDER BY u.id LIMIT 1")->fetchColumn();
    $d=Service::get($db,'rental_documents',$document);
    $db->prepare("INSERT INTO rental_approvals(entity_type,entity_id,role,baseline_hash,file_id,actor_id)
        VALUES('document',?,'lawyer',?,?,?)")->execute([$document,Evidence::documentSignature($db,$d,$file),$file,$lawyer]);
    return compact('party','object','contract','document','invoice');
}

$files=[];
$db->beginTransaction();
try {
    $fixture=futureFixture($db,'2027-01-01',$files);
    $c=Service::get($db,'contracts',$fixture['contract']);
    $d=Service::get($db,'rental_documents',$fixture['document']);
    checkFuture(AddendumBilling::planned($db,$c,$d,'2026-12-10')===[],'Early January extension requires no invoices');
    foreach (['due','overlap','unknown','added'] as $case) {
        $db->exec('SAVEPOINT future_approval_case');
        if ($case==='overlap') $db->prepare("UPDATE invoice_coverage SET end_date='2027-01-02' WHERE invoice_id=?")->execute([$fixture['invoice']]);
        if ($case==='unknown') $db->prepare('DELETE FROM invoice_coverage WHERE invoice_id=?')->execute([$fixture['invoice']]);
        if ($case==='added') $db->prepare('DELETE FROM contract_objects WHERE contract_id=?')->execute([$fixture['contract']]);
        try {
            AddendumBilling::planned($db,$c,$d,$case==='due'?'2026-12-25':'2026-12-10');
            throw new LogicException('Expected billing coverage guard for '.$case);
        } catch (RuntimeException $error) {
            checkFuture($error->getCode()===409 && str_contains($error->getMessage(),'Перед начислениями'),'Wrong refusal for '.$case.': '.$error->getMessage());
        }
        $db->exec('ROLLBACK TO SAVEPOINT future_approval_case');
    }
    $future=(new DateTimeImmutable('first day of +2 months'))->format('Y-m-d');
    $fixture=futureFixture($db,$future,$files);
    $u=$db->query("SELECT u.id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role WHERE p.kind='accountant' AND u.active=1 ORDER BY u.id LIMIT 1")->fetch();
    $_SESSION=['user_id'=>$u['id'],'auth_version'=>$u['auth_version']];
    $d=Service::get($db,'rental_documents',$fixture['document']);
    $before=Service::get($db,'invoices',$fixture['invoice']);
    $contractBefore=Service::get($db,'contracts',$fixture['contract']);
    $packet=NativePacket::preview($db,'document',$fixture['document'],Auth::user());
    checkFuture($packet['view']['invoices']===[],'Accountant sees a document-only approval');
    $input=['id'=>$d['id'],'version'=>$d['version'],'command_key'=>bin2hex(random_bytes(16)),
        'packet_confirmed'=>'1','expected_packet_hash'=>$packet['expected_packet_hash'],'counterparty_confirmed'=>'1',
        'financial_confirmed'=>'1','document_confirmed'=>'1'];
    $confirmed=Service::command('document.packet',$input);
    checkFuture(Service::command('document.packet',$input)===$confirmed,'Repeat does not duplicate approval');
    checkFuture(Service::get($db,'rental_documents',$d['id'])['status']==='approved','Accountant can approve future extension');
    checkFuture(Service::get($db,'invoices',$fixture['invoice'])===$before
        && Service::get($db,'contracts',$fixture['contract'])===$contractBefore,'Existing rent terms and invoice stay intact');
    $q=$db->prepare('SELECT COUNT(*) FROM invoices WHERE contract_id=?');
    $q->execute([$fixture['contract']]);
    checkFuture((int)$q->fetchColumn()===1,'Approval creates no invoices');
    echo "PASS: future approval, no financial effects, replay, due month, overlap, unknown coverage and added premises.\n";
} finally {
    $db->rollBack();
    foreach ($files as $file) if (is_file($file)) unlink($file);
}
