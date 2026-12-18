<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Rental\{Addenda,AddendumBilling,Billing,Documents,Evidence,Importer,NativePacket,Service,SourceCalendar};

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

/** A paid month with a removed place and otherwise unchanged terms. */
function returnFixture(PDO $db,array &$files): array
{
    $today=date('Y-m-d');
    $fixture=futureFixture($db,(new DateTimeImmutable('first day of next month'))->format('Y-m-d'),$files);
    $contract=$fixture['contract'];
    $document=$fixture['document'];
    $invoice=$fixture['invoice'];
    $first=(new DateTimeImmutable($today))->modify('-4 months')->format('Y-m-01');
    $end=(new DateTimeImmutable($today))->modify('+6 months')->format('Y-m-t');
    $db->prepare('UPDATE contracts SET start_date=?,end_date=?,amount=78590 WHERE id=?')->execute([$first,$end,$contract]);
    $db->prepare('UPDATE contract_terms SET start_date=?,end_date=?,amount=18900 WHERE contract_id=?')->execute([$first,$end,$contract]);
    $db->prepare('UPDATE document_terms SET start_date=?,end_date=?,amount=18900 WHERE document_id=?')->execute([$first,$end,$document]);
    $db->prepare('UPDATE rental_documents SET document_date=?,effective_date=?,start_date=?,end_date=?,amount=58590 WHERE id=?')
        ->execute([$today,$today,$first,$end,$document]);
    $cadastre=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM cadastre')->fetchColumn();
    $db->prepare("INSERT INTO cadastre(id,number,area,source_json) VALUES(?,?,47.5,'{}')")
        ->execute([$cadastre,'77:01:0000000:'.$cadastre]);
    $db->prepare('UPDATE rental_objects SET cadastre_id=? WHERE id=?')->execute([$cadastre,$fixture['object']]);
    foreach ([['3.86','18900',true],['1.46','20790',true],['2.2','20000',false]] as [$name,$amount,$keep]) {
        $object=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM rental_objects')->fetchColumn();
        $db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES(?,?,'Машиноместо',12.5,?,'{}')")->execute([$object,$name,$cadastre]);
        $db->prepare('INSERT INTO contract_objects(contract_id,object_id) VALUES(?,?)')->execute([$contract,$object]);
        $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json) VALUES(?,?,?,?,?,'{}')")
            ->execute([$contract,$object,$first,$end,$amount]);
        if ($keep) $db->prepare('INSERT INTO document_terms(document_id,object_id,start_date,end_date,amount) VALUES(?,?,?,?,?)')
            ->execute([$document,$object,$first,$end,$amount]);
        else $fixture['removed']=$object;
    }
    // Historic invoices may have no trusted object-level coverage, but still remain the original paid records.
    $db->prepare('DELETE FROM invoice_coverage WHERE invoice_id=?')->execute([$invoice]);
    $db->prepare('UPDATE invoices SET period=?,amount=78590,paid=78590 WHERE id=?')->execute([substr($today,0,7),$invoice]);
    $db->prepare('UPDATE rental_documents SET base_hash=? WHERE id=?')->execute([Evidence::documentBase($db,$contract),$document]);
    $file=$db->query("SELECT file_id FROM rental_approvals WHERE entity_type='document' AND entity_id=".$document)->fetchColumn();
    $d=Service::get($db,'rental_documents',$document);
    $db->prepare("UPDATE rental_approvals SET baseline_hash=? WHERE entity_type='document' AND entity_id=?")
        ->execute([Evidence::documentSignature($db,$d,$file),$document]);
    return $fixture;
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

    $returned=returnFixture($db,$files);
    $c=Service::get($db,'contracts',$returned['contract']);
    $d=Service::get($db,'rental_documents',$returned['document']);
    $today=date('Y-m-d');
    foreach (['rate','term','aggregate_start','added','linked_invoice'] as $case) {
        $db->exec('SAVEPOINT return_only_case');
        if ($case==='rate') $db->prepare('UPDATE document_terms SET amount=amount+1 WHERE document_id=? AND object_id=?')->execute([$d['id'],$returned['object']]);
        if ($case==='term') $db->prepare('UPDATE document_terms SET end_date=DATE_ADD(end_date,INTERVAL 1 DAY) WHERE document_id=? AND object_id=?')->execute([$d['id'],$returned['object']]);
        if ($case==='aggregate_start') $d['start_date']=$today;
        if ($case==='added') $db->prepare('DELETE FROM contract_objects WHERE contract_id=? AND object_id=?')->execute([$c['id'],$returned['object']]);
        if ($case==='linked_invoice') $db->prepare('UPDATE invoices SET planning_document_id=? WHERE id=?')->execute([$d['id'],$returned['invoice']]);
        try {
            AddendumBilling::planned($db,$c,$d,$today);
            throw new LogicException('Expected billing coverage guard for '.$case);
        } catch (RuntimeException $error) {
            checkFuture($error->getCode()===409 && str_contains($error->getMessage(),'Перед начислениями'),'Wrong refusal for '.$case.': '.$error->getMessage());
        }
        $db->exec('ROLLBACK TO SAVEPOINT return_only_case');
        $d=Service::get($db,'rental_documents',$returned['document']);
    }
    $before=Service::get($db,'invoices',$returned['invoice']);
    checkFuture(AddendumBilling::planned($db,$c,$d,$today)===[],'A pure physical return needs no new invoice');
    $packet=NativePacket::preview($db,'document',$d['id'],Auth::user());
    checkFuture($packet['view']['invoices']===[],'Return-only DS has the document-only packet');
    $input=['id'=>$d['id'],'version'=>$d['version'],'command_key'=>bin2hex(random_bytes(16)),
        'packet_confirmed'=>'1','expected_packet_hash'=>$packet['expected_packet_hash'],'counterparty_confirmed'=>'1',
        'financial_confirmed'=>'1','document_confirmed'=>'1'];
    $confirmed=Service::command('document.packet',$input);
    checkFuture(Service::command('document.packet',$input)===$confirmed,'Return approval retry does not duplicate work');
    $approved=Service::get($db,'rental_documents',$d['id']);
    checkFuture($approved['status']==='approved','Accountant can approve pure return');
    checkFuture(Service::get($db,'contracts',$c['id'])===$c,'Approval does not apply unsigned conditions');
    checkFuture(Service::get($db,'invoices',$returned['invoice'])===$before,'The paid invoice does not change');
    $q->execute([$c['id']]);
    checkFuture((int)$q->fetchColumn()===1,'No invoice for the return-only DS');
    // Applying a confirmed DS retains the removed object until an act and changes only future rent.
    Addenda::apply($db,$c,$approved);
    $q=$db->prepare('SELECT COUNT(*) FROM rental_object_holds WHERE contract_id=? AND document_id=? AND object_id=?');
    $q->execute([$c['id'],$d['id'],$returned['removed']]);
    checkFuture((int)$q->fetchColumn()===1,'Removed physical place requires the return act');
    checkFuture(Billing::month($db,$c['id'],(new DateTimeImmutable('first day of next month'))->format('Y-m'))==='58590.00','Following month uses remaining rent');
    checkFuture(Service::get($db,'invoices',$returned['invoice'])===$before,'Applying conditions preserves the original paid invoice');
    echo "PASS: future approval, return-only approval, no financial effects, replay, due month, overlap, unknown coverage, changed rates and dates, linked invoices and added premises.\n";
} finally {
    $db->rollBack();
    foreach ($files as $file) if (is_file($file)) unlink($file);
}
