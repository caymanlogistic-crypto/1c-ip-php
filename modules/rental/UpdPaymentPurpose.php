<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\Audit;
use Modules\Integrations\Config;
use PDO;
use RuntimeException;

final class UpdPaymentPurpose
{
    public const SAVE='upd.resolve-payment-purpose';
    public const FACT='rental_upd_payment_purpose';
    public const ISSUE='В назначении платежа указан другой счёт';

    public static function eligible(array $invoice,array $check,array $row): bool
    {
        return $invoice['status']==='active' && ($check['party_type'] ?? null)==='company'
            && !empty($check['all_linked']) && in_array($invoice['kind'],['Аренда','Первый период'],true)
            && !isset($row['original']) && empty($row['draft']);
    }

    public static function read(PDO $db,array $invoice,array $check): array
    {
        $bank=new MonthlyBankEvidence($db,Config::store());
        $results=[];
        foreach ($check['bills'] ?? [] as $bill) {
            if ((int)$bill['invoice_id']!==(int)$invoice['id']) continue;
            foreach ($bank->purposeConflicts($bill['reference'],date('Y-m-d')) as $conflict) {
                if (empty($bill['bank_confirmed']) || !empty($conflict['confirmed'])) $results[]=$conflict;
            }
        }
        return $results;
    }

    public static function save(PDO $db,array $actor,array $input): array
    {
        if (!UpdAmountDecision::canDecide()) throw new RuntimeException('Подтвердить привязку платежа может бухгалтер или администратор.',403);
        $month=UpdRegister::month($input['month'] ?? null);
        $id=filter_var($input['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $token=$input['token'] ?? null;
        $choice=$input['choice'] ?? null;
        $revision=$input['revision'] ?? '';
        if (!$id || !is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/D',$token) || !in_array($choice,['confirm','reopen'],true)) {
            throw new RuntimeException('Обновите карточку сверки платежа.',422);
        }
        $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? throw new RuntimeException('Счёт недоступен за выбранный месяц.',404);
        $check=UpdOnecCheck::load($db,$month)[$id] ?? [];
        $amounts=[];
        $row=UpdRegister::row($db,$invoice,$month,$amounts,$check['party_type'] ?? null);
        if (!self::eligible($invoice,$check,$row)) {
            throw new RuntimeException('Сверка платежа недоступна для этого счёта.',409);
        }
        foreach (self::read($db,$invoice,$check) as $conflict) {
            if (empty($conflict['token']) || !hash_equals($conflict['token'],$token)) continue;
            $key=$conflict['source_id'];
            $prior=UpdEvidence::fact($db,self::FACT,$key);
            if (($conflict['revision'] ?? '')!==$revision) throw new RuntimeException('Решение изменилось. Откройте сверку заново.',409);
            if ($choice==='reopen') {
                if (empty($conflict['confirmed'])) throw new RuntimeException('Подтверждение уже снято.',409);
                $proof=array_replace($prior,['state'=>'reopened','revision'=>$input['command_key'],'reopened_by'=>(int)$actor['id']]);
                self::record($db,$key,$id,$prior,$proof);
                return ['message'=>'Подтверждение снято. Платёж снова требует сверки.'];
            }
            if (!empty($conflict['confirmed'])) return ['message'=>'Привязка этого платежа уже подтверждена.'];
            $reason=$input['explanation'] ?? null;
            $reason=is_string($reason) ? trim($reason) : '';
            if (mb_strlen($reason)>300) {
                throw new RuntimeException('Пояснение к привязке платежа должно быть не длиннее 300 символов.',422);
            }
            $proof=array_replace($conflict,['invoice_id'=>$id,'month'=>$month,'explanation'=>$reason,'actor_id'=>(int)$actor['id'],
                'created_at'=>(new \DateTimeImmutable())->format(DATE_ATOM),'state'=>'confirmed','revision'=>$input['command_key']]);
            self::record($db,$key,$id,$prior,$proof);
            return ['message'=>'Привязка платежа подтверждена. Сумма оплаты пересчитана по выписке.'];
        }
        throw new RuntimeException('Документы сверки изменились. Откройте карточку заново.',409);
    }

    private static function record(PDO $db,string $key,int $invoice,array $prior,array $proof): void
    {
        $json=Importer::json($proof);
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=?,operative=1')->execute([self::FACT,$key,$json,$json]);
        Audit::record(self::SAVE,'invoice',$invoice,$prior ?: null,$proof);
    }
}
