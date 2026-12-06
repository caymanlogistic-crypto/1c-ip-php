<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Rental\{AddendumChanges,AddendumController,Documents,Evidence,Importer,Service};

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
    echo "PASS: draft preview/download, permissions, project unchanged, and stable addendum history.\n";
} catch (Throwable $failure) {
    fwrite(STDERR,$failure->getMessage().' at '.$failure->getLine().PHP_EOL);
    $failed = true;
} finally {
    $db->rollBack();
}
if (!empty($failed)) exit(1);
