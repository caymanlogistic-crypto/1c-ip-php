<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth, PagePolicy};
use PDO;
use RuntimeException;

final class ManagerPacketReview
{
    public const TARGET = 'manager-review';
    public const STAGE = 'Проверка менеджером';
    public const ACTIONS = ['contract.manager-review','contract.manager-return','document.manager-review','document.manager-return'];

    public static function pending(array $record): bool
    {
        return $record['status']==='returned' && ($record['return_to']??null)===self::TARGET;
    }

    public static function request(array $input): bool
    {
        return ($input['review_by_manager']??'')==='1';
    }

    public static function can(array $user): bool
    {
        return in_array($user['role'],['manager','admin'],true) && Auth::canFor($user,'rental.write')
            && PagePolicy::level('rental.approvals',$user)>=2;
    }

    private static function approval(PDO $db,string $kind,int $id,string $role): ?array
    {
        $query=$db->prepare("SELECT f.*,a.baseline_hash approval_hash FROM rental_approvals a JOIN rental_files f ON f.id=a.file_id
            AND f.entity_type=a.entity_type AND f.entity_id=a.entity_id AND f.kind='lawyer-file'
            WHERE a.entity_type=? AND a.entity_id=? AND a.role=?");
        $query->execute([$kind,$id,$role]);
        return $query->fetch() ?: null;
    }

    public static function confirmedContractRevision(PDO $db,int $id,int $version): bool
    {
        $approval=self::approval($db,'contract',$id,'manager');
        return $approval!==null && (int)$approval['version']===$version;
    }

    public static function packet(PDO $db,string $kind,array $record): array
    {
        if (!self::pending($record)) throw new RuntimeException('Документ уже на другом этапе согласования.',409);
        $id=(int)$record['id'];
        $file=self::approval($db,$kind,$id,'lawyer');
        if ($file===null || (int)$file['version']!==(int)$record['version']-1) {
            throw new RuntimeException('Редакция изменилась. Верните документ юристу для повторной проверки.',409);
        }
        $signature=$kind==='document'
            ? Evidence::documentSignature($db,$record,$file['id'])
            : Evidence::approvalSignature($db,$id,$file['id']);
        if (!hash_equals($file['approval_hash'],$signature)) {
            throw new RuntimeException('Условия или файл изменились. Верните документ юристу для повторной проверки.',409);
        }
        if ($kind==='document' && !hash_equals($record['base_hash'],Evidence::documentBase($db,(int)$record['contract_id']))) {
            throw new RuntimeException('Условия основного договора изменились. Верните документ юристу.',409);
        }
        $files=$kind==='contract'
            ? LegalHandoff::managerReviewFiles($db,$record,$file)
            : (WordPack::evidence($db,$file['id'])['files']??[$file]);
        return ['signature'=>$signature,'primary'=>$file,'files'=>$files];
    }

    public static function verify(PDO $db,array $actor,string $kind,array $record,string $action,array $input): ?string
    {
        if (!self::can($actor)) throw new RuntimeException('Действие доступно менеджеру.',403);
        if (!self::pending($record)) throw new RuntimeException('Документ уже на другом этапе согласования.',409);
        if (str_ends_with($action,'-return')) {
            $reason=trim((string)($input['reason']??''));
            if ($reason==='' || mb_strlen($reason)>1000) throw new RuntimeException('Укажите замечание для юриста.',422);
            return $reason;
        }
        $packet=self::packet($db,$kind,$record);
        if (($input['review_confirmed']??'')!=='1' || ($input['approval_file_id']??null)!==$packet['primary']['id']) {
            throw new RuntimeException('Подтвердите проверку условий и актуальной редакции.',409);
        }
        $db->prepare("INSERT INTO rental_approvals(entity_type,entity_id,role,baseline_hash,file_id,actor_id)
            VALUES(?,?,'manager',?,?,?) ON DUPLICATE KEY UPDATE baseline_hash=VALUES(baseline_hash),file_id=VALUES(file_id),
            actor_id=VALUES(actor_id),confirmed_at=CURRENT_TIMESTAMP")
            ->execute([$kind,$record['id'],$packet['signature'],$packet['primary']['id'],$actor['id']]);
        return null;
    }
}
