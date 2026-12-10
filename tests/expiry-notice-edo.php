<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\YakovlevDiadocApi;
use Modules\Rental\{ExpiryNotice,ExpiryNoticeCard,ExpiryNoticeDelivery,Importer,Service,WordRenderer};

set_exception_handler(static function(Throwable $error): never {
    fwrite(STDERR,$error.PHP_EOL);
    exit(1);
});
$db=DB::pdo();
if (PHP_SAPI!=='cli' || getenv('APP_STAND') || getenv('IPPHP_ALLOW_EXTERNAL') || getenv('APP_CONTRACT_DRAFT_TEST')!=='1'
    || !preg_match('/^ipphp_task_[a-z0-9_]+$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn())) {
    throw new RuntimeException('An explicit isolated task database is required.');
}

$check=static function(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$renderer=new WordRenderer(Importer::decodeExact(file_get_contents($argv[1])));
$db->beginTransaction();
try {
    $party=(int)$db->query('SELECT MAX(id)+1 FROM parties')->fetchColumn();
    $contract=(int)$db->query('SELECT MAX(id)+1 FROM contracts')->fetchColumn();
    $end='2026-12-31';
    $buyer='beef0000-beef-0000-beef-0000beef0000';
    $sender=YakovlevDiadocApi::SELLER_BOX;
    $identity=['Inn'=>'7701234560','Kpp'=>'770101001','FnsParticipantId'=>'2BE-7701234560-770101001'];
    $db->prepare("INSERT INTO parties(id,name,inn,kpp,edo,edo_id,source_json) VALUES(?, 'Учебный арендатор',?,?,'Диадок',?,'{}')")
        ->execute([$party,...array_values($identity)]);
    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,source_json)
        VALUES(?,?,?,'2026-01-01','2026-01-01',?,100,'active',1,'{}')")
        ->execute([$contract,'LOCAL-EXPIRY-'.$contract,$party,$end]);
    $actors=[];
    foreach (['accountant','manager'] as $role) {
        $query=$db->prepare('SELECT u.id user_id,u.auth_version,u.role FROM users u JOIN role_profiles p ON p.role_id=u.role
            WHERE u.active=1 AND p.kind=? ORDER BY u.id LIMIT 1');
        $query->execute([$role]);
        $actors[$role]=$query->fetch();
        $grant=$db->prepare('INSERT INTO role_page_grants(role_id,page_key,level) VALUES(?,?,2)
            AS wanted ON DUPLICATE KEY UPDATE level=wanted.level');
        foreach (['rental.approvals','rental.contracts-active'] as $page) $grant->execute([$actors[$role]['role'],$page]);
    }

    $offer=['template'=>'D26','party_id'=>$party,'party'=>'Учебный арендатор','channel'=>'edo','recipient'=>'Учебный получатель',
        'landlord'=>'ИП Учебный','landlord_address'=>'Москва','number'=>'УЧ-1','signer'=>'Учебный Подписант','notice_date'=>'2026-12-10',
        'contract_number'=>'QA-1','contract_date'=>'2026-01-01','old_end'=>$end,'new_start'=>'2027-01-01',
        'new_end'=>'2027-12-31','response_due'=>'2026-12-25','old_amount'=>'100.00','new_amount'=>'100.00'];
    $fact=['contract_id'=>$contract,'old_end'=>$end,'state'=>'draft','version'=>3,'offer_revision'=>1,
        'offer'=>$offer,'review'=>['stage'=>'accounting']];
    $write=$db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
        ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)');
    $key=ExpiryNotice::key($contract,$end);
    $write->execute([ExpiryNotice::NS,$key,Importer::json($fact)]);
    $command=['id'=>$contract,'version'=>1,'notice_end'=>$end,'notice_version'=>3,'command_key'=>bin2hex(random_bytes(16))];
    $_SESSION=$actors['manager'];
    try {
        Service::command(ExpiryNotice::FINANCE,$command);
        throw new LogicException('Manager must not approve or create an EDO draft.');
    } catch (RuntimeException $error) {
        $check($error->getCode()===403,'Denied approval must be a permission error.');
    }
    $_SESSION=$actors['accountant'];
    $result=Service::command(ExpiryNotice::FINANCE,$command);
    $id=$result['expiry_edo_intent'];
    $notice=ExpiryNotice::read($db,$contract,$end);
    $check(ExpiryNotice::reviewStage($notice)==='approved','Approval is saved before creating an external draft.');
    $check(ExpiryNoticeDelivery::find($db,$notice)['status']==='prepared','Fresh EDO approval reserves one operation.');
    $check(Service::command(ExpiryNotice::FINANCE,$command)['expiry_edo_intent']===$id,'Approval retry must reuse the same operation.');

    $count=0;
    $readFails=false;
    $message=[];
    $transport=static function(Closure $work) use ($identity,$buyer,$sender,$check,&$count,&$readFails,&$message): mixed {
        $exchange=static function(string $method,string $url,array $headers,?string $body) use
            ($identity,$buyer,$sender,$check,&$count,&$readFails,&$message): array {
            switch (parse_url($url,PHP_URL_PATH)) {
                case '/connect/token':
                    return [200,['token_type'=>'Bearer','access_token'=>'training']];
                case '/GetMyOrganizations':
                    return [200,['Organizations'=>[['Inn'=>'390613939405','FnsParticipantId'=>'2BM-390613939405-20260827001234567',
                        'Boxes'=>[['BoxIdGuid'=>$sender]]]]]];
                case '/V3/GetCounteragents':
                    return [200,['TotalCount'=>1,'Counteragents'=>[['CurrentStatus'=>'IsMyCounteragent',
                        'Organization'=>$identity+['IsActive'=>true,'Boxes'=>[['BoxIdGuid'=>$buyer]]]]]]];
                case '/V3/PostMessage':
                    $draft=Importer::decodeExact($body);
                    $check($method==='POST' && $draft['IsDraft']===true && $draft['ToBoxId']===$buyer,'Only create a draft for the verified recipient.');
                    $files=$draft['DocumentAttachments'];
                    $file=$files[0];
                    $check(count($files)===1 && $file['NeedRecipientSignature']===false
                        && str_starts_with(base64_decode($file['SignedContent']['Content']),'%PDF-'),'One notice PDF, no recipient signature request.');
                    $messageId=sprintf('12345678-0000-0000-0000-%012d',++$count);
                    $message=['IsDraft'=>true,'FromBoxId'=>$sender,'ToBoxId'=>$buyer,'MessageId'=>$messageId,'Entities'=>[
                        ['EntityType'=>'Attachment','FileName'=>$file['Metadata'][0]['Value'],'NeedRecipientSignature'=>false,
                            'Content'=>['Data'=>$file['SignedContent']['Content']]]]];
                    return [200,$message];
                case '/V6/GetMessage':
                    return $readFails ? [503,[]] : [200,$message];
            }
            throw new LogicException('Unexpected provider request');
        };
        $class=new ReflectionClass(YakovlevDiadocApi::class);
        $api=$class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($api,['refresh_token'=>'training'],
            APP_ROOT.'/private/integrations/yakovlev-rental-drafts.json',$exchange,true);
        $class->getMethod('authorize')->invoke($api);
        return $work($api);
    };
    $failBeforePost=static fn(Closure $work)=>throw new RuntimeException('Проверка соединения до записи.',409);
    $failure=ExpiryNoticeDelivery::run($id,false,$failBeforePost,$renderer);
    $check($failure==='Проверка соединения до записи.' && ExpiryNoticeDelivery::find($db,$notice)['status']==='failed',
        'Only pre-POST errors can be retried: '.$failure);
    $_GET=['id'=>$contract,'end'=>$end];
    $check(str_contains(ExpiryNoticeCard::page(),'Подготовить черновик в Диадоке'),'Accountant can retry from the card.');
    $retry=array_replace($command,['notice_version'=>4,'command_key'=>bin2hex(random_bytes(16))]);
    $result=Service::command(ExpiryNoticeDelivery::RETRY,$retry);
    $outcome=ExpiryNoticeDelivery::run($result['expiry_edo_intent'],true,$transport,$renderer);
    ExpiryNoticeDelivery::run($id,true,$transport,$renderer);
    $check($count===1 && ExpiryNoticeDelivery::find($db,$notice)['status']==='draft','One confirmed draft despite retries: '.$outcome);
    $check(str_contains(ExpiryNoticeCard::page(),'Уведомление в черновиках Диадока'),'Card displays draft status.');
    $check(ExpiryNotice::read($db,$contract,$end)['state']==='draft','Preparing a draft must not record a sending.');
    $readFails=true;
    $fact['offer']['template']='D27';
    $fact['offer_revision']=2;
    $fact['version']=5;
    $write->execute([ExpiryNotice::NS,$key,Importer::json($fact)]);
    $result=Service::command(ExpiryNotice::FINANCE,array_replace($command,['notice_version'=>5,'command_key'=>bin2hex(random_bytes(16))]));
    ExpiryNoticeDelivery::run($result['expiry_edo_intent'],false,$transport,$renderer);
    ExpiryNoticeDelivery::run($result['expiry_edo_intent'],true,$transport,$renderer);
    $unknown=ExpiryNoticeDelivery::find($db,ExpiryNotice::read($db,$contract,$end));
    $check($count===2 && $unknown['status']==='unknown' && isset(Importer::decodeExact($unknown['receipt_json'])['draft_id']),
        'Never POST twice when a returned draft cannot be read back.');

    $fact['offer']['channel']='email';
    $fact['offer_revision']=3;
    $fact['version']=7;
    $write->execute([ExpiryNotice::NS,$key,Importer::json($fact)]);
    $result=Service::command(ExpiryNotice::FINANCE,array_replace($command,['notice_version'=>7,'command_key'=>bin2hex(random_bytes(16))]));
    $check(!isset($result['expiry_edo_intent']),'Email approvals never create a Diadoc draft.');
    echo "PASS: expiry approval, PDF, draft only, roles, safe retry, no duplicate, email path\n";
} finally {
    $db->rollBack();
}
