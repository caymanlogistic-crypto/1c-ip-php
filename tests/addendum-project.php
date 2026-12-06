<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\Config;
use Modules\Rental\{AddendumChanges,AddendumController,Documents,Evidence,Importer,ManualAddendum,Service};

$db = DB::pdo();
if (PHP_SAPI!=='cli' || getenv('APP_STAND') || getenv('IPPHP_ALLOW_EXTERNAL')
    || $db->query('SELECT DATABASE()')->fetchColumn()!=='ip_ya_php_scratch_addendum_preview') {
    throw new RuntimeException('Run on the isolated addendum preview fixture database.');
}

function expect(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db->beginTransaction();
try {
    $db->exec("INSERT IGNORE INTO organization(id,name,inn,address,vat,source_json)
        VALUES(1,'Арендодатель для проверки','111111111111','Тестовый адрес',5,'{}')");
    $db->exec("INSERT IGNORE INTO rental_templates(id,name,version,body,source_json)
        VALUES(900002,'Допсоглашение о продлении',1,'','{}')");
    $actor = $db->prepare('INSERT INTO users(username,name,password_hash,role) VALUES(?,?,?,?)');
    $actor->execute(['addendum-test-manager','Менеджер для проверки','unused','manager']);
    $manager = (int)$db->lastInsertId();
    $actor->execute(['addendum-test-accountant','Бухгалтер для проверки','unused','accountant']);
    $accountant = (int)$db->lastInsertId();

    $db->exec("INSERT INTO parties(id,name,inn,source_json) VALUES(999991,'Арендатор для проверки','2222222222','{}')");
    $db->exec("INSERT INTO cadastre(id,number,area,source_json) VALUES(999991,'77:01:0000000:999991',20.5,'{}')");
    $db->exec("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES
        (999991,'1.47','Машиноместо',10.3,999991,'{}'),(999992,'1.48','Машиноместо',10.2,999991,'{}')");
    $db->exec("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,source_json)
        VALUES(999991,'TEST-35',999991,'2024-04-11','2026-02-01','2026-12-31',23100,'active',1,'{}')");
    $db->exec('INSERT INTO contract_objects(contract_id,object_id) VALUES(999991,999991)');
    $db->exec("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json)
        VALUES(999991,999991,'2026-02-01','2026-12-31',23100,'{}')");
    $_SESSION=['user_id'=>$manager,'auth_version'=>1];
    $raw = [
        'contract_id'=>999991,'number'=>'TEST-4','kind'=>'renewal','intent'=>'draft','base_version'=>1,
        'document_date'=>'2026-12-04','effective_date'=>'2027-01-01','start_date'=>'2027-01-01','end_date'=>'2027-11-30',
        'objects'=>[999991,999992],
        'term_start'=>[999991=>'2027-01-01',999992=>'2027-01-01'],
        'term_end'=>[999991=>'2027-11-30',999992=>'2027-11-30'],
        'term_amount'=>[999991=>'24717.00',999992=>'100.00'],
        'amount'=>'24817.00','command_key'=>bin2hex(random_bytes(16)),
    ];
    $id = (int)Service::command('document.create',$raw)['id'];
    $draft = Service::get($db,'rental_documents',$id);
    $baseline = Importer::decodeExact($draft['source_json'])['change_baseline'] ?? null;
    expect(isset($baseline['terms'][999991]),'Saving a draft preserves the original terms.');
    $_GET=['id'=>$id];
    $preview = AddendumController::preview();
    expect(str_contains($preview,'2027') && str_contains($preview,'1.47') && str_contains($preview,'Скачать проект Word'),
        'Manager sees rendered clauses of the saved project.');
    $download = Documents::draftAddendum($id,(int)$draft['version'],true);
    expect(str_starts_with($download,"PK\x03\x04"),'Manager can download the rendered DOCX.');
    $fileCount=$db->prepare("SELECT COUNT(*) FROM rental_files WHERE entity_type='document' AND entity_id=?");
    $fileCount->execute([$id]);
    expect((int)$fileCount->fetchColumn()===0 && Service::get($db,'rental_documents',$id)===$draft,
        'Preview and download leave the draft stage, versions and approval files alone.');
    $contract = Service::get($db,'contracts',999991);
    $changes = AddendumChanges::describe($db,$draft,$contract);
    expect(in_array('Срок продлён до 30.11.2027',$changes,true) && in_array('Добавлено: 1.48',$changes,true)
        && str_contains(implode(' ',$changes),'→'),'History describes the term, rate and newly added object.');
    $db->exec('SAVEPOINT before_manual_entry');
    $db->exec("INSERT INTO invoices(id,number,contract_id,kind,period,amount,issued,status,source_json)
        VALUES(999991,'TEST-INVOICE',999991,'Аренда','2026-12',23100,'2026-11-20','active','{}')");
    $invoice = Service::get($db,'invoices',999991);
    $manual = [
        'id'=>$id,'version'=>$draft['version'],'effective_date'=>'2026-12-01',
        'start_date'=>'2026-12-01','term_start'=>[999991=>'2026-12-01',999992=>'2026-12-01'],
        'manual_confirmed'=>'1','command_key'=>bin2hex(random_bytes(16)),
    ]+$raw;
    $blocked = Service::command(ManualAddendum::SAVE,$manual);
    $saved = Service::get($db,'rental_documents',$id);
    expect(ManualAddendum::stage($saved)==='Ручная сверка' && str_contains($blocked['message'],'TEST-INVOICE'),
        'Issued invoice covering the new effective date puts the addendum on manual review.');
    expect(Service::get($db,'contracts',999991)===$contract && Service::get($db,'invoices',999991)===$invoice,
        'Manual review preserves the existing contract and invoice.');
    try {
        Service::command('document.submit',['id'=>$id,'version'=>$saved['version'],'command_key'=>bin2hex(random_bytes(16))]);
        throw new RuntimeException('Manual review entered approval.');
    } catch (RuntimeException $error) {
        if ($error->getCode()!==409) throw $error;
    }

    $db->exec("UPDATE invoices SET status='revoked' WHERE id=999991");
    $beforeApplyInvoice = Service::get($db,'invoices',999991);
    $manual['version'] = $saved['version'];
    $manual['command_key'] = bin2hex(random_bytes(16));
    $db->exec('SAVEPOINT before_archived_invoice');
    $receipt = Importer::json(['fields'=>['record'=>[
        'Ref_Key'=>'fixture-archived-rent','ДоговорКонтрагента_Key'=>'fixture-archive-contract',
        'Контрагент_Key'=>'fixture-archive-party','СуммаВключаетНДС'=>true,
        'Услуги'=>[['Содержание'=>'Аренда машино-места 1.47 за декабрь 2026 г.','Сумма'=>'23100.00']],
    ]]]);
    $archive = $db->prepare("INSERT INTO external_documents(id,provider,source_id,account_id,document_date,number,title,amount,status,
        raw_sha256,raw_path,batch_id) VALUES('29800000-0000-0000-0000-000000000001','onec-yakovlev','fixture-archived-rent',
        'invoices','2026-11-20','TEST-ARCHIVE','Проверочный счёт','23100.00','Проведён',?,?,'fixture')");
    $archive->execute([hash('sha256',$receipt),Config::store()->put('raw',$receipt)]);
    $db->exec("INSERT INTO rental_source_bindings(namespace,collection,source_id,entity_type,entity_id,relation_kind,evidence_json,mapping_hash)
        VALUES('fixture','Catalog_ДоговорыКонтрагентов','fixture-archive-contract','contract',999991,'rental_contract','{}',REPEAT('0',64))");
    $archived = Service::command(ManualAddendum::SAVE,$manual);
    expect(str_contains($archived['message'],'TEST-ARCHIVE') && Service::get($db,'contracts',999991)===$contract,
        'A posted invoice present only in the 1C archive also requires manual review.');
    $db->exec('ROLLBACK TO SAVEPOINT before_archived_invoice');

    $applied = Service::command(ManualAddendum::SAVE,$manual);
    $saved = Service::get($db,'rental_documents',$id);
    $updated = Service::get($db,'contracts',999991);
    expect($saved['status']==='applied' && (bool)$saved['applied'] && $updated['amount']==='24817.00'
        && $updated['end_date']==='2027-11-30','Confirmed manual input applies through the regular contract terms service.');
    expect(Service::get($db,'invoices',999991)===$beforeApplyInvoice
        && Service::command(ManualAddendum::SAVE,$manual)===$applied
        && Service::get($db,'contracts',999991)===$updated,'Applying and replaying leave invoices and application version consistent.');
    $db->exec('ROLLBACK TO SAVEPOINT before_manual_entry');

    $db->exec("UPDATE contract_terms SET amount=99999 WHERE contract_id=999991");
    expect(!hash_equals($draft['base_hash'],Evidence::documentBase($db,999991))
        && AddendumChanges::describe($db,$draft,$contract)===$changes,'Later terms do not rewrite the saved comparison.');
    $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
    try {
        Documents::draftAddendum($id,(int)$draft['version'],true);
        throw new RuntimeException('An unauthorized accountant received a draft.');
    } catch (RuntimeException $error) {
        if ($error->getCode()!==403) throw $error;
    }
    echo "PASS: draft preview/download, permissions, stable history, manual review of issued invoices, and application without invoice writes.\n";
} catch (Throwable $failure) {
    fwrite(STDERR,$failure->getMessage().' at '.$failure->getLine().PHP_EOL);
    $failed = true;
} finally {
    $db->rollBack();
}
if (!empty($failed)) exit(1);
