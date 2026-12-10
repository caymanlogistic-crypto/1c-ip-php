<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB,PagePolicy};
use Closure;
use Modules\Integrations\YakovlevDiadocApi;
use PDO;
use RuntimeException;
use Throwable;

final class ExpiryNoticeDelivery
{
    public const RETRY='contract.expiry-edo-draft';
    private const OPERATION='rental-expiry-edo-draft';
    private const SELECT="SELECT * FROM rental_delivery_intents
        WHERE provider='diadoc' AND operation=? AND entity_type='expiry-notice' AND ";

    public static function canPrepare(?array $actor): bool
    {
        return ($actor['role'] ?? '')==='accountant' && Auth::canFor($actor,'finance.write');
    }

    public static function requireAccountant(): array
    {
        $actor=Auth::user();
        if (!self::canPrepare($actor)) throw new RuntimeException('Черновик Диадока готовит бухгалтер.',403);
        PagePolicy::requireCommand(self::RETRY);
        return $actor;
    }

    private static function key(array $notice): string
    {
        return 'expiry-edo:'.ExpiryNotice::key((int)$notice['contract_id'],$notice['old_end'])
            .':'.(int)$notice['offer_revision'];
    }

    public static function find(PDO $db,array $notice): ?array
    {
        if (!$notice || ($notice['offer']['channel'] ?? '')!=='edo') return null;
        $query=$db->prepare(self::SELECT.'request_key=?');
        $query->execute([self::OPERATION,self::key($notice)]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function reserve(PDO $db,array $contract,array $notice,array $actor): string
    {
        $party=Service::get($db,'parties',(int)$contract['party_id']);
        try {
            $recipient=PartyDeliveryChannel::edoRecipient($party);
        } catch (RuntimeException $error) {
            if ($error->getCode()!==422) throw $error;
            $recipient=null;
        }
        $id=bin2hex(random_bytes(16));
        $payload=['end'=>$notice['old_end'],'contract_version'=>(int)$contract['version'],'recipient'=>$recipient];
        $db->prepare("INSERT INTO rental_delivery_intents
            (id,request_key,provider,operation,entity_type,entity_id,entity_version,baseline_hash,actor_id,payload_json,status)
            VALUES (?,?,'diadoc',?,'expiry-notice',?,?,?,?,?,'prepared')")
            ->execute([$id,self::key($notice),self::OPERATION,$contract['id'],$notice['version'],
                ExpiryNotice::fingerprint($notice),$actor['id'],Importer::json($payload)]);
        return $id;
    }

    public static function message(array $intent): string
    {
        return match($intent['status']) {
            'draft'=>'Уведомление в черновиках Диадока. Бухгалтер проверяет, подписывает и отправляет его в Диадоке.',
            'claimed','unknown'=>'Проверьте черновики Диадока. Результат подготовки пока не подтверждён.',
            'failed'=>Importer::decodeExact($intent['receipt_json'] ?? '{}')['message'] ?? 'Не удалось подготовить черновик.',
            default=>'Черновик в Диадоке ещё не подготовлен.',
        };
    }

    private static function lock(PDO $db,string $id): array
    {
        $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE')->fetchColumn();
        $query=$db->prepare(self::SELECT.'id=? FOR UPDATE');
        $query->execute([self::OPERATION,$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Подготовка черновика не найдена.',404);
    }

    private static function current(PDO $db,array $intent): array
    {
        ExpiryNotice::access((int)$intent['entity_id']);
        $contract=Service::get($db,'contracts',(int)$intent['entity_id']);
        $payload=Importer::decodeExact($intent['payload_json']);
        $notice=ExpiryNotice::read($db,(int)$contract['id'],$payload['end'],true);
        if (!$notice || $notice['state']!=='draft' || ExpiryNotice::reviewStage($notice)!=='approved'
            || ($notice['offer']['channel'] ?? '')!=='edo' || $contract['status']!=='active'
            || $contract['end_date']!==$notice['old_end'] || (int)$contract['party_id']!==(int)$notice['offer']['party_id']
            || (int)$notice['version']!==(int)$intent['entity_version']
            || (int)$contract['version']!==(int)$payload['contract_version']
            || !hash_equals($intent['baseline_hash'],ExpiryNotice::fingerprint($notice))) {
            throw new RuntimeException('Уведомление или договор изменились. Проверьте согласованный проект.',409);
        }
        return [$notice,$payload];
    }

    private static function store(PDO $db,string $id,string $status,array $receipt): void
    {
        $db->prepare('UPDATE rental_delivery_intents SET status=?,receipt_json=? WHERE id=?')
            ->execute([$status,Importer::json($receipt),$id]);
    }

    public static function run(string $id,bool $retry=false,?Closure $transport=null,?WordRenderer $renderer=null): string
    {
        if (($transport!==null || $renderer!==null) && (PHP_SAPI!=='cli' || getenv('APP_STAND'))) {
            throw new RuntimeException('Внешний профиль фиксирован.',403);
        }
        $actor=self::requireAccountant();
        $intent=DB::transaction(static function(PDO $db) use ($id,$retry,$actor): array {
            $intent=self::lock($db,$id);
            ExpiryNotice::access((int)$intent['entity_id']);
            if (!$retry && (int)$intent['actor_id']!==(int)$actor['id']) {
                throw new RuntimeException('Откройте уведомление и подготовьте черновик отдельным действием.',403);
            }
            if ($intent['status']==='prepared' || ($retry && $intent['status']==='failed')) {
                self::store($db,$id,'claimed',[]);
                $intent['claimed_here']=true;
            }
            return $intent;
        });
        if (empty($intent['claimed_here'])) return self::message($intent);

        $db=DB::pdo();
        $posted=false;
        $receipt=[];
        try {
            [$notice,$payload]=DB::transaction(static function(PDO $db) use ($intent): array {
                self::lock($db,$intent['id']);
                return self::current($db,$intent);
            });
            $party=Service::get($db,'parties',(int)$notice['offer']['party_id']);
            $identity=PartyDeliveryChannel::edoRecipient($party);
            if ($payload['recipient']!==null
                && Importer::canonicalJson($payload['recipient'])!==Importer::canonicalJson($identity)) {
                throw new RuntimeException('Реквизиты ЭДО изменились. Сверьте получателя уведомления.',409);
            }
            $target=tempnam(APP_ROOT.'/runtime/tmp','expiry-edo-');
            if ($target===false) throw new RuntimeException('Не удалось подготовить Word уведомления.',409);
            try {
                ExpiryNoticeWord::build($db,$notice['offer'],$target);
                $pdf=($renderer ?? WordRenderer::configured())->render($target,hash_file('sha256',$target));
            } finally {
                unlink($target);
            }
            $files=[['filename'=>'Уведомление об окончании аренды.pdf','path'=>$pdf['path'],
                'sha256'=>$pdf['sha256'],'need_recipient_signature'=>false]];
            $beforePost=static function() use ($intent,$identity,&$posted): void {
                DB::transaction(static function(PDO $db) use ($intent,$identity): void {
                    $current=self::lock($db,$intent['id']);
                    [$notice]=self::current($db,$current);
                    $party=Service::get($db,'parties',(int)$notice['offer']['party_id']);
                    if ($current['status']!=='claimed' || PartyDeliveryChannel::edoRecipient($party)!==$identity) {
                        throw new RuntimeException('Получатель или состояние уведомления изменились.',409);
                    }
                });
                $posted=true;
            };
            $onDraft=static function(array $proof) use ($db,$id,$pdf,&$receipt): void {
                $receipt=$proof+['word_sha256'=>$pdf['receipt']['source_sha256'],'pdf_sha256'=>$pdf['sha256']];
                self::store($db,$id,'claimed',$receipt);
            };
            $execute=$transport ?? YakovlevDiadocApi::rentalDrafts(...);
            $execute(static fn(YakovlevDiadocApi $api): array=>
                $api->createRentalDraft($id,$identity,$files,$beforePost,$onDraft));
            if (empty($receipt['draft_id'])) throw new RuntimeException('Диадок не подтвердил черновик.',409);
            self::store($db,$id,'draft',$receipt);
            return self::message(['status'=>'draft']);
        } catch (Throwable $error) {
            $status=$posted?'unknown':'failed';
            $message=in_array($error->getCode(),[403,409,422],true) && !($error instanceof \PDOException)
                ? $error->getMessage() : 'Не удалось подготовить черновик уведомления в Диадоке.';
            $receipt['message']=$message;
            self::store($db,$id,$status,$receipt);
            return self::message(['status'=>$status,'receipt_json'=>Importer::json($receipt)]);
        }
    }
}
