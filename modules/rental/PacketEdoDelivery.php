<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth, DB, PagePolicy};
use Closure;
use Modules\Integrations\YakovlevDiadocApi;
use PDO;
use RuntimeException;
use Throwable;

final class PacketEdoDelivery
{
    public const OPERATION = 'rental-edo-draft';
    public const ACTIONS = ['contract.edo-draft','document.edo-draft','contract.edo-status','document.edo-status',...TerminationAgreementEdo::ACTIONS];

    private static function record(string $kind,int $id): array
    {
        return match($kind) {
            'contract','termination'=>Access::contract($id,2),
            'document'=>Access::document($id,2),
            default=>throw new RuntimeException('Неизвестный вид пакета.',403),
        };
    }

    private static function party(PDO $db,string $kind,array $record): array
    {
        $contract=$kind==='contract'?$record:Service::get($db,'contracts',(int)$record['contract_id']);
        return Service::get($db,'parties',(int)$contract['party_id']);
    }

    public static function mode(PDO $db,string $kind,array $record): string
    {
        return PartyDeliveryChannel::read($db,(int)self::party($db,$kind,$record)['id'])['mode'];
    }

    public static function activeUnsignedContract(string $kind,array $record): bool
    {
        return $kind==='contract' && $record['status']==='active' && empty($record['signed']);
    }

    public static function afterEmail(PDO $db,string $kind,array $record): string
    {
        if ($record['status']!=='sent' || (Auth::user()['role'] ?? '')!=='accountant') return '';
        $action=$kind.'.edo-status';
        if (!Auth::can('finance.write') || PagePolicy::level(PagePolicy::commandPage($action),Auth::user())<2) return '';
        $edo=self::latest($db,$kind,(int)$record['id']);
        if (!self::canCheck($edo) || $edo['status']==='accepted') return '';
        return Controller::form($action,(int)$record['id'],(int)$record['version'],'','Проверить отправку в ЭДО');
    }

    public static function latest(PDO $db,string $kind,int $id,bool $lock=false): ?array
    {
        $q=$db->prepare("SELECT * FROM rental_delivery_intents WHERE provider='diadoc' AND operation=?
            AND entity_type=? AND entity_id=? ORDER BY entity_version DESC,created_at DESC LIMIT 1".($lock?' FOR UPDATE':''));
        $q->execute([self::OPERATION,$kind,$id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function forPacket(PDO $db,string $kind,array $record,bool $lock=false): ?array
    {
        $id=(int)$record['id'];
        $intent=self::latest($db,$kind,$id,$lock);
        if (!$intent || !self::activeUnsignedContract($kind,$record)
            || (int)$intent['entity_version']>=(int)$record['version']) return $intent;

        $revision=ContractRevision::state($db,$id);
        if (empty($revision['retain_occupancy'])
            || (int)($revision['from_version']??0)!==(int)$intent['entity_version']
            || (int)($revision['version']??0)!==(int)$intent['entity_version']+1
            || (int)($revision['version']??0)>(int)$record['version']) return $intent;

        return self::confirmedContractEnd($intent) ? null : $intent;
    }

    public static function payload(array $intent): array
    {
        return json_decode($intent['payload_json'],true,128,JSON_THROW_ON_ERROR);
    }

    public static function assertEmail(PDO $db,string $kind,int $id,int $partyId,array $packet): void
    {
        $mode=PartyDeliveryChannel::read($db,$partyId)['mode'];
        if ($mode==='edo') throw new RuntimeException('Для контрагента выбрана доставка через ЭДО.',409);
        if ($mode!=='both') return;
        $draft=self::latest($db,$kind,$id,true);
        if (!$draft || !in_array($draft['status'],['draft','accepted'],true)) {
            throw new RuntimeException('Сначала сохраните пакет в черновиках Диадока.',409);
        }
        $stored=self::payload($draft);
        if (Importer::canonicalJson($stored['binding'])!==Importer::canonicalJson($packet['b_packet'])
            || $stored['invoice_ids']!==array_map('intval',$packet['invoice_ids'])) {
            throw new RuntimeException('Для письма нужны те же счета, что в черновике Диадока.',409);
        }
    }

    public static function reserve(PDO $db,array $actor,string $action,array $input): array
    {
        Service::roles(['accountant']);
        [$kind,$step]=explode('.',$action,2);
        $id=(int)($input['id'] ?? 0);
        $record=self::record($kind,$id);
        Service::version($record,$input);
        if ($kind==='termination') return self::reserveTermination($db,$actor,$id,$record,$step,$input);
        $old=self::forPacket($db,$kind,$record,true);
        if ($step==='edo-status') {
            if (!self::canCheck($old)) throw new RuntimeException('Черновик Диадока ещё не подтверждён.',409);
            return ['id'=>$id,'edo_intent'=>$old['id'],'edo_check'=>true];
        }
        if ($record['status']!=='approved' && !self::activeUnsignedContract($kind,$record)) {
            throw new RuntimeException('Пакет ещё не подтверждён бухгалтером.',409);
        }
        $party=self::party($db,$kind,$record);
        if (PersonalDocumentHandoff::forParty($db,(int)$party['id']))
            throw new RuntimeException('Документы физлицу передаёт менеджер лично.',409);
        $channel=PartyDeliveryChannel::read($db,(int)$party['id']);
        if ($channel['mode']==='email') throw new RuntimeException('Выберите ЭДО в карточке контрагента.',409);
        $approved=NativePacket::current($db,$kind,$id,$actor,'prepare');
        if (($approved['state'] ?? '')!=='confirmed') throw new RuntimeException('Подтвердите актуальный пакет.',409);
        $packet=PacketInvoiceSelection::forCommand($approved,$input);
        $invoiceIds=array_map('intval',$packet['invoice_ids']);
        if (self::activeUnsignedContract($kind,$record) && $invoiceIds) {
            throw new RuntimeException('Счета по действующему договору отправляются отдельно из раздела «Счета и оплаты».',409);
        }
        if ($old && in_array($old['status'],['claimed','unknown'],true)) {
            throw new RuntimeException('Сначала проверьте результат прежней попытки в Диадоке.',409);
        }
        if ($old && self::activeUnsignedContract($kind,$record)
            && (int)$old['entity_version']!==(int)$record['version']
            && in_array($old['status'],['draft','accepted'],true)) {
            throw new RuntimeException('Сначала проверьте прежний пакет в Диадоке.',409);
        }
        if ($old && (int)$old['entity_version']===(int)$record['version']) {
            $payload=self::payload($old);
            if (Importer::canonicalJson($payload['binding'])!==Importer::canonicalJson($packet['b_packet'])
                || $payload['invoice_ids']!==$invoiceIds || Importer::canonicalJson($payload['channel'])!==Importer::canonicalJson($channel)) {
                throw new RuntimeException('Для этой версии уже подготовлен другой пакет ЭДО.',409);
            }
            if ($old['status']==='failed') {
                $db->prepare("UPDATE rental_delivery_intents SET status='prepared',receipt_json=NULL WHERE id=?")->execute([$old['id']]);
            }
            return ['id'=>$id,'edo_intent'=>$old['id']];
        }
        $recipient=PartyDeliveryChannel::edoRecipient($party);
        $file=WordDerivative::produce($db,$packet['file']['id']);
        $attachments=[PacketDeliveryProof::attachment($file)];
        foreach ($invoiceIds as $invoiceId) {
            $attachments[]=PacketDeliveryProof::attachment(InvoiceDelivery::packetAttachment($db,$invoiceId,$kind,$id,'manual-neutral'));
        }
        $payload=['binding'=>$packet['b_packet'],'invoice_ids'=>$invoiceIds,'channel'=>$channel,'recipient'=>$recipient,
            'invoice_versions'=>array_map(static fn(array $invoice):array=>['id'=>(int)$invoice['id'],'version'=>(int)$invoice['version']],$packet['invoices']),
            'attachments'=>$attachments];
        if (!empty($packet['invoice_selection'])) $payload['invoice_selection']=true;
        PacketDeliveryProof::validateEdo($db,$payload,$approved);
        $intent=bin2hex(random_bytes(16));
        $key='rental-edo:'.$kind.':'.$id.':'.$record['version'];
        $baseline=hash('sha256',Importer::canonicalJson($payload));
        $db->prepare("INSERT INTO rental_delivery_intents
            (id,request_key,provider,operation,entity_type,entity_id,entity_version,baseline_hash,actor_id,payload_json,status)
            VALUES (?,?,'diadoc',?,?,?,?,?,?,?,'prepared')")
            ->execute([$intent,$key,self::OPERATION,$kind,$id,$record['version'],$baseline,$actor['id'],Importer::json($payload)]);
        return ['id'=>$id,'edo_intent'=>$intent];
    }

    private static function reserveTermination(PDO $db,array $actor,int $id,array $record,string $step,array $input): array
    {
        if ($actor['role']!=='accountant') throw new RuntimeException('Черновик соглашения доступен бухгалтеру.',403);
        FileOrder::lock($db);
        $payload=TerminationAgreementEdo::payload($db,$record);
        $old=self::latest($db,'termination',$id,true);
        $same=$old && hash_equals($old['baseline_hash'],hash('sha256',Importer::canonicalJson($payload)));
        if ($step==='edo-status') {
            if (!$same || !self::canCheck($old)) throw new RuntimeException('Нет черновика для этой редакции соглашения.',409);
            return ['id'=>$id,'edo_intent'=>$old['id'],'edo_check'=>true];
        }
        if (TerminationAgreementEdo::archive($db,$payload['attachments'][0]['sha256'])) {
            throw new RuntimeException('Этот файл уже найден в исходящих Диадока. Откройте карточку соглашения.',409);
        }
        if ($old && in_array($old['status'],['claimed','unknown'],true)) {
            throw new RuntimeException('Сначала проверьте результат прежней попытки в Диадоке.',409);
        }
        if ($old && in_array($old['status'],['draft','accepted'],true) && !$same) {
            throw new RuntimeException('В Диадоке уже есть другая редакция. Проверьте прежний документ.',409);
        }
        if (($input['confirmed']??null)!=='1') {
            throw new RuntimeException('Подтвердите проверку черновиков и исходящих в Диадоке.',422);
        }
        if ($same) {
            if ($old['status']==='failed') self::store($db,$old['id'],'prepared',[]);
            return ['id'=>$id,'edo_intent'=>$old['id']];
        }
        $intent=bin2hex(random_bytes(16));
        $hash=hash('sha256',Importer::canonicalJson($payload));
        $key='rental-edo:termination:'.$id.':'.$hash;
        $db->prepare("INSERT INTO rental_delivery_intents
            (id,request_key,provider,operation,entity_type,entity_id,entity_version,baseline_hash,actor_id,payload_json,status)
            VALUES (?,?,'diadoc',?,'termination',?,?,?,?,?,'prepared')")
            ->execute([$intent,$key,self::OPERATION,$id,$record['version'],$hash,$actor['id'],Importer::json($payload)]);
        return ['id'=>$id,'edo_intent'=>$intent];
    }

    private static function intent(PDO $db,string $id): array
    {
        $q=$db->prepare("SELECT * FROM rental_delivery_intents WHERE id=? AND provider='diadoc' AND operation=? FOR UPDATE");
        $q->execute([$id,self::OPERATION]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Операция ЭДО не найдена.',404);
    }

    private static function verify(PDO $db,array $intent,array $record,array $payload,bool $check=false): void
    {
        $kind=$intent['entity_type'];
        if ($kind==='termination') {
            $current=TerminationAgreementEdo::payload($db,$record);
            if (!hash_equals($intent['baseline_hash'],hash('sha256',Importer::canonicalJson($current)))
                || Importer::canonicalJson($current)!==Importer::canonicalJson($payload)
                || (!$check && TerminationAgreementEdo::archive($db,$current['attachments'][0]['sha256']))) {
                throw new RuntimeException('Согласованное соглашение или его состояние в Диадоке изменилось.',409);
            }
            return;
        }
        if (!hash_equals($intent['baseline_hash'],hash('sha256',Importer::canonicalJson($payload)))
            || (int)$record['version']!==(int)$intent['entity_version']
            || ($record['status']!=='approved' && !self::activeUnsignedContract($kind,$record))) {
            throw new RuntimeException('Подтверждённый пакет изменился.',409);
        }
        $party=self::party($db,$kind,$record);
        if ((!$check && Importer::canonicalJson(PartyDeliveryChannel::read($db,(int)$party['id']))!==Importer::canonicalJson($payload['channel']))
            || Importer::canonicalJson(PartyDeliveryChannel::edoRecipient($party))!==Importer::canonicalJson($payload['recipient'])) {
            throw new RuntimeException('Канал доставки или получатель ЭДО изменился.',409);
        }
        $packet=PacketDeliveryProof::currentBusinessProof($db,$kind,(int)$record['id'],$payload['binding']);
        PacketDeliveryProof::validateEdo($db,$payload,$packet);
    }

    private static function store(PDO $db,string $id,string $status,array $receipt): void
    {
        $db->prepare('UPDATE rental_delivery_intents SET status=?,receipt_json=? WHERE id=?')
            ->execute([$status,Importer::json($receipt),$id]);
    }

    public static function notice(?array $intent): string
    {
        $observation=json_decode($intent['receipt_json'] ?? 'null',true)['observation']['status'] ?? null;
        if (in_array($intent['entity_type']??null,['contract','termination'],true)) {
            if ($observation==='rejected') return 'Контрагент отказал в подписи в Диадоке.';
            if ($observation==='revoked') return 'Пакет аннулирован в Диадоке.';
        }
        if (($intent['entity_type']??null)==='termination' && $observation==='signed') {
            return 'Диадок подтвердил подписи. Приложите подписанный файл к соглашению.';
        }
        return match($intent['status'] ?? '') {
            'draft'=>'Пакет в черновиках Диадока. Проверьте и отправьте его из Диадока.',
            'accepted'=>'Диадок подтвердил отправку пакета.',
            'claimed','unknown'=>'Результат сохранения требует сверки в Диадоке.',
            'failed'=>json_decode($intent['receipt_json'],true)['message'] ?? 'Не удалось сохранить черновик.',
            default=>'',
        };
    }

    public static function canCheck(?array $intent): bool
    {
        return $intent!==null && in_array($intent['status'],['draft','accepted','claimed','unknown'],true)
            && !empty(json_decode($intent['receipt_json'] ?? '[]',true)['draft_id']);
    }

    public static function endedForRevision(PDO $db,array $contract): bool
    {
        $intent=self::latest($db,'contract',(int)$contract['id']);
        return $intent && (int)$intent['entity_version']===(int)$contract['version'] && self::confirmedContractEnd($intent);
    }

    private static function confirmedContractEnd(array $intent): bool
    {
        if ($intent['status']!=='accepted') return false;
        $payload=self::payload($intent);
        $receipt=Importer::decodeExact($intent['receipt_json']??'{}');
        $observation=$receipt['observation']??[];
        return in_array($observation['status']??null,['rejected','revoked'],true)
            && !empty($observation['entity_id']) && !empty($observation['outgoing_id'])
            && $observation['outgoing_id']===($receipt['outgoing_id']??null)
            && hash_equals($intent['baseline_hash'],hash('sha256',Importer::canonicalJson($payload)));
    }

    /** External work is started only by the explicit post-commit controller action. */
    public static function run(string $id,bool $check=false,?Closure $transport=null): string
    {
        if ($transport!==null && (PHP_SAPI!=='cli'||getenv('APP_STAND'))) throw new RuntimeException('Внешний профиль фиксирован.',403);
        $user=Service::roles(['accountant']);
        Auth::requirePermission('finance.write');
        $intent=DB::transaction(function(PDO $db) use ($id,$check,$user): array {
            FileOrder::lock($db);
            $intent=self::intent($db,$id);
            $kind=$intent['entity_type'];
            PagePolicy::requireCommand($kind.($check?'.edo-status':'.edo-draft'));
            $record=self::record($kind,(int)$intent['entity_id']);
            if ($check) {
                if (!self::canCheck($intent)) throw new RuntimeException('Черновик Диадока ещё не подтверждён.',409);
                $intent['check_signature']=$kind==='termination' || self::activeUnsignedContract($kind,$record);
                if ($kind==='termination' || $record['status']==='approved' || self::activeUnsignedContract($kind,$record)) {
                    self::verify($db,$intent,$record,self::payload($intent),true);
                }
            } elseif ($intent['status']==='prepared') {
                if ((int)$intent['actor_id']!==(int)$user['id']) throw new RuntimeException('Черновик подготовил другой бухгалтер.',403);
                self::verify($db,$intent,$record,self::payload($intent));
                self::store($db,$id,'claimed',[]);
            }
            return $intent;
        });
        if (!$check && in_array($intent['status'],['draft','accepted'],true)) return 'Черновик уже сохранён в Диадоке.';
        if (!$check && $intent['status']!=='prepared') throw new RuntimeException('Сначала проверьте результат прежней попытки в Диадоке.',409);
        $payload=self::payload($intent);
        $beforePost=false;
        $mark=static function() use (&$beforePost):void {$beforePost=true;};
        $persist=static function(array $receipt) use ($id):void {
            DB::transaction(static function(PDO $db) use ($id,$receipt):void {
                self::intent($db,$id);
                self::store($db,$id,'claimed',$receipt);
            });
        };
        $receipt=json_decode($intent['receipt_json'] ?? '[]',true,32,JSON_THROW_ON_ERROR);
        $execute=$transport ?? static fn(Closure $work)=>YakovlevDiadocApi::rentalDrafts($work);
        try {
            $contractCheck=$intent['check_signature']??false;
            $termination=$intent['entity_type']==='termination';
            $result=$execute(static function(YakovlevDiadocApi $api) use ($check,$contractCheck,$termination,$id,$payload,$receipt,$mark,$persist): mixed {
                return $check?$api->rentalDraftStatus($receipt,$payload['attachments'],$contractCheck?'contract':null)
                    :$api->createRentalDraft($id,$payload['recipient'],$payload['attachments'],$mark,$persist,allowWord:$termination);
            });
        } catch (Throwable $error) {
            if ($check) throw $error;
            DB::transaction(static function(PDO $db) use ($id,$beforePost,$error):void {
                $current=self::intent($db,$id);
                if ($current['status']!=='claimed') return;
                $message=$beforePost?'Результат сохранения неизвестен. Проверьте черновики Диадока.'
                    :(in_array($error->getCode(),[403,409,422],true)?$error->getMessage():'Не удалось подготовить черновик Диадока.');
                self::store($db,$id,$beforePost?'unknown':'failed',json_decode($current['receipt_json'] ?? '[]',true)+['message'=>$message]);
            });
            throw new RuntimeException($beforePost?'Результат сохранения неизвестен. Проверьте черновики Диадока.'
                :(in_array($error->getCode(),[403,409,422],true)?$error->getMessage():'Не удалось подготовить черновик Диадока.'),409);
        }
        return DB::transaction(function(PDO $db) use ($id,$check,$contractCheck,$result,$user,$payload): string {
            FileOrder::lock($db);
            $current=self::intent($db,$id);
            if (!$check) {
                if ($current['status']==='claimed') self::store($db,$id,'draft',$result);
                return 'Пакет сохранён в черновиках Диадока.';
            }
            $receipt=json_decode($current['receipt_json'],true,32,JSON_THROW_ON_ERROR);
            if ($result===null) {
                if (in_array($current['status'],['claimed','unknown'],true)) self::store($db,$id,'draft',$receipt);
                return 'Пакет ещё в черновиках Диадока.';
            }
            if ($contractCheck) {
                $contract=self::record($current['entity_type'],(int)$current['entity_id']);
                self::verify($db,$current,$contract,$payload,true);
                $checked=AddendumEdoStatus::observed($receipt,$result);
                $checked['accepted']=true;
                $checked['outgoing_id']=$result['outgoing_id'];
                self::store($db,$id,'accepted',$checked);
                return self::notice(array_replace($current,['status'=>'accepted','receipt_json'=>Importer::json($checked)]));
            }
            if ($current['entity_type']==='document' && isset($receipt['observation']['outgoing_id'])
                && $receipt['observation']['outgoing_id']!==$result['outgoing_id']) {
                throw new RuntimeException('Исходящий пакет отличается от ранее проверенного. Сверьте его в Диадоке.',409);
            }
            if (in_array($receipt['observation']['status']??null,['review','rejected','revoked'],true)) {
                return 'Соглашение требует сверки в Диадоке.';
            }
            self::store($db,$id,'accepted',$receipt+['accepted'=>true,'outgoing_id'=>$result['outgoing_id']]);
            $record=self::record($current['entity_type'],(int)$current['entity_id']);
            $party=self::party($db,$current['entity_type'],$record);
            if (self::activeUnsignedContract($current['entity_type'],$record)) {
                self::verify($db,$current,$record,$payload,true);
            } elseif ($record['status']==='approved' && PartyDeliveryChannel::read($db,(int)$party['id'])['mode']==='edo') {
                self::verify($db,$current,$record,$payload,true);
                DeliveryRetry::completeEdoAccepted($db,$current,$payload,$user);
            }
            return 'Диадок подтвердил отправку пакета.';
        });
    }
}
