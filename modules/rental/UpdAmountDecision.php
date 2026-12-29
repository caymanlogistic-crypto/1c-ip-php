<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit,Auth,PagePolicy};
use PDO;
use RuntimeException;

final class UpdAmountDecision
{
    public const SAVE='upd.resolve-amount';
    public const REOPEN='upd.reopen-discrepancy';
    public const SOURCES=['erp'=>'ERP','onec'=>'1С'];
    public const SHORTFALL='accept-shortfall';
    public const PAID_AMOUNT='issue-paid-amount';
    public const BILLED_AMOUNT='issue-billed-amount';
    public const PAYMENT_CHOICES=['skip'=>'Не выставлять УПД','issue'=>'Выставить УПД',
        self::PAID_AMOUNT=>'Сумма оплаты принята для УПД',self::BILLED_AMOUNT=>'Сумма счёта 1С принята для УПД'];
    private const NS='rental_upd_amount_decision';
    private const PAYMENT_NS='rental_upd_payment_decision';
    private const BASIS_NS='rental_upd_basis_decision';

    public static function requireAccess(): void
    {
        RegularInvoice::requireAccess(2);
    }

    public static function canDecide(): bool
    {
        $user=Auth::user();
        return $user!==null && in_array($user['role'],['accountant','admin'],true)
            && PagePolicy::level(PagePolicy::commandPage(self::SAVE),$user)>=2;
    }

    public static function token(array $check): ?string
    {
        // A contract total cannot be assigned to one invoice while another source is missing.
        if (self::unlinkedBills($check)) return null;
        $erp=$check['calculated'];
        $onec=$check['billed'];
        if ($erp===null || $onec===null || bccomp($erp,'0',2)<=0 || bccomp($onec,'0',2)<=0
            || bccomp($erp,$onec,2)===0) return null;
        // Preserve the source document identity and the month portion of each invoice.
        $bills=[];
        foreach ($check['bills'] ?? [] as $id=>$bill) {
            $bills[$id]=array_intersect_key($bill,array_flip(['number','invoice_id','amount']));
        }
        return hash('sha256',Importer::canonicalJson(['erp'=>$erp,'onec'=>$onec,'bills'=>$bills]));
    }

    public static function unlinkedBills(array $check): array
    {
        if (isset($check['rent_supplement']) && !empty($check['all_linked'])) return [];
        return array_filter($check['bills'] ?? [],static fn(array $bill): bool=>empty($bill['invoice_id']));
    }

    public static function paymentToken(array $check): ?string
    {
        if (self::unlinkedBills($check)) return null;
        if ($check['calculated']===null || bccomp($check['calculated'],'0',2)<=0
            || empty($check['bills'])) return null;
        $type=match (true) {
            self::paymentIssue($check)==='Нет оплаты'=>'no_payment',
            self::shortfall($check)!==null=>'payment_shortfall',
            default=>null,
        };
        if ($type===null) return null;
        unset($check['party_type'],$check['payment_purpose_issue']);
        return hash('sha256',Importer::canonicalJson([$type=>true,'check'=>$check]));
    }

    public static function shortfall(array $check): ?string
    {
        $received=$check['received'];
        $billed=$check['billed'];
        if (empty($check['all_linked']) || $received===null || $billed===null || bccomp($received,'0',2)<=0
            || bccomp($received,$billed,2)>=0) return null;
        return bcsub($billed,$received,2);
    }

    public static function releaseChoice(array $decision): ?string
    {
        $source=$decision['source'] ?? null;
        return in_array($source,[self::PAID_AMOUNT,self::BILLED_AMOUNT],true) ? $source : null;
    }

    public static function current(PDO $db,array $invoice,string $month,array $check,bool $payment=false): array
    {
        $token=$payment ? self::paymentToken($check) : self::token($check);
        if ($token===null) return [];
        $decision=UpdEvidence::fact($db,$payment ? self::PAYMENT_NS : self::NS,self::key($invoice,$month));
        return ($decision['token'] ?? null)===$token ? $decision : [];
    }

    public static function paymentIssue(array $check): ?string
    {
        if ($check['billed']===null) return null;
        if ($check['received']===null) return 'Оплата не подтверждена';
        if (bccomp($check['received'],$check['billed'],2)===0) return null;
        return bccomp($check['received'],'0',2)===0 ? 'Нет оплаты' : 'Оплата расходится';
    }

    public static function basisToken(array $invoice,array $row,array $check): ?string
    {
        $rent=$row['kind']==='rent' || in_array($invoice['kind'],['Аренда','Первый период'],true);
        if (self::unlinkedBills($check)) return null;
        if (!$rent || $check['matched'] || $check['mismatch'] || $invoice['status']!=='active'
            || !empty($row['draft']) || isset($row['original']) || $row['status']==='Исключён') return null;
        unset($check['party_type'],$check['payment_purpose_issue']);
        return hash('sha256',Importer::canonicalJson([
            'invoice'=>array_intersect_key($invoice,array_flip(['id','version','contract_id','amount','paid','issued'])),
            'comparison'=>$check,'question'=>$row['question'] ?? null,
        ]));
    }

    public static function basisDecision(PDO $db,array $invoice,string $month,?string $token): array
    {
        if ($token===null) return [];
        $decision=UpdEvidence::fact($db,self::BASIS_NS,$invoice['id'].':'.$month);
        return ($decision['token'] ?? null)===$token ? $decision : [];
    }

    public static function save(PDO $db,array $actor,array $input): array
    {
        $month=UpdRegister::month($input['month'] ?? null);
        $id=filter_var($input['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id && isset($input['signed_reduction'])) {
            $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? throw new RuntimeException('Счёт недоступен за выбранный месяц.',404);
            return RentReturnAdjustment::record($db,$actor,$invoice,$month,$input);
        }
        $source=$input['source'] ?? null;
        $submitted=$input['token'] ?? null;
        $context=$input['context'] ?? null;
        if (!$id || !is_string($source) || !isset((self::SOURCES+self::PAYMENT_CHOICES)[$source]) || !is_string($submitted))
            throw new RuntimeException('Выберите решение.',422);
        $payment=isset(self::PAYMENT_CHOICES[$source]);
        $acceptShortfall=self::releaseChoice(['source'=>$source])!==null;
        if ($context!==null && ($context!=='basis' || !$payment || $acceptShortfall))
            throw new RuntimeException('Выберите решение.',422);
        $basis=$context==='basis';
        $namespace=$basis ? self::BASIS_NS : ($payment ? self::PAYMENT_NS : self::NS);
        $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? throw new RuntimeException('Счёт недоступен за выбранный месяц.',404);
        $amounts=[];
        $archived=UpdOnecCheck::load($db,$month)[$id] ?? null;
        $row=UpdRegister::row($db,$invoice,$month,$amounts,$archived['party_type'] ?? null);
        $review=$basis ? UpdReconciliation::amounts($db,$invoice,$row,$month,$amounts) : null;
        $check=$archived ?? UpdOnecCheck::compare($review['charge'] ?? null,null,null);
        $token=$basis ? self::basisToken($invoice,$row,$check) : ($payment ? self::paymentToken($check) : self::token($check));
        if ($token===null || !hash_equals($token,$submitted))
            throw new RuntimeException(match (true) {
                $basis=>'Основание изменилось. Откройте его заново.',
                $payment=>'Данные об оплате изменились. Откройте расхождение заново.',
                default=>'Суммы или счета изменились. Откройте расхождение заново.',
            },409);
        if ($payment && !$basis && self::token($check)!==null && !self::current($db,$invoice,$month,$check))
            throw new RuntimeException('Сначала примите решение по разнице в суммах.',409);
        $shortfall=$payment && !$basis ? self::shortfall($check) : null;
        if ($payment && !$basis && $acceptShortfall!==($shortfall!==null))
            throw new RuntimeException('Выберите решение для текущего расхождения по оплате.',422);
        $message=$payment ? 'Решение сохранено. '.self::PAYMENT_CHOICES[$source].'.'
            : 'Решение сохранено. Принята сумма из '.self::SOURCES[$source].'.';
        $key=$basis ? $id.':'.$month : self::key($invoice,$month);
        $previous=UpdEvidence::fact($db,$namespace,$key);
        if (($previous['token'] ?? null)===$token && $previous['source']!==self::SHORTFALL) {
            if ($previous['source']===$source) return compact('message');
            throw new RuntimeException('По этому вопросу уже принято решение. Обновите список.',409);
        }
        if ($invoice['status']!=='active' || !empty($row['draft']) || isset($row['original']) || $row['status']==='Исключён')
            throw new RuntimeException('Решение недоступно для этого счёта.',409);
        $amount=$payment ? null : $check[$source==='erp' ? 'calculated' : 'billed'];
        if ($acceptShortfall) {
            if (UpdClosing::hasReservedInvoice($db,$month,$id))
                throw new RuntimeException('Счёт уже в журнале выпуска. Сначала завершите текущую операцию.',409);
            $proof=UpdReleaseBasis::inspect($db,$invoice,$check,self::current($db,$invoice,$month,$check),$month,$source);
            if (isset($proof['reason'])) throw new RuntimeException($proof['reason'],409);
            $amount=$proof['amount'];
        }
        $record=['token'=>$token,'source'=>$source,'amount'=>$amount,
            'erp'=>$check['calculated'],'onec'=>$check['billed'],'received'=>$check['received'],
            'invoice_id'=>$id,'contract_id'=>(int)$invoice['contract_id'],'month'=>$month,'actor_id'=>(int)$actor['id'],
            'actor_role'=>$actor['role'],'decision_key'=>$input['command_key'],
            'created_at'=>(new \DateTimeImmutable())->format(DATE_ATOM)];
        if ($acceptShortfall) $record['shortfall']=$shortfall;
        $json=Importer::json($record);
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=?,operative=1')->execute([$namespace,$key,$json,$json]);
        Audit::record(self::SAVE,'contract',$record['contract_id'],$previous ?: null,$record);
        return compact('message');
    }

    public static function reopenToken(array ...$decisions): ?string
    {
        $current=array_filter($decisions);
        return $current ? hash('sha256',Importer::canonicalJson($current)) : null;
    }

    public static function reopen(PDO $db,array $actor,array $input): array
    {
        $month=UpdRegister::month($input['month'] ?? null);
        $id=filter_var($input['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $context=$input['context'] ?? null;
        $submitted=$input['token'] ?? null;
        if (!$id || !in_array($context,['basis','amount'],true) || !is_string($submitted))
            throw new RuntimeException('Откройте решение заново.',422);

        $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? throw new RuntimeException('Счёт недоступен за выбранный месяц.',404);
        $amounts=[];
        $archived=UpdOnecCheck::load($db,$month)[$id] ?? null;
        $row=UpdRegister::row($db,$invoice,$month,$amounts,$archived['party_type'] ?? null);
        if ($invoice['status']!=='active' || !empty($row['draft']) || isset($row['original']) || $row['status']==='Исключён')
            throw new RuntimeException('По этому счёту решение уже нельзя вернуть на сверку.',409);

        if ($context==='basis') {
            $check=$archived ?? UpdOnecCheck::compare(UpdReconciliation::amounts($db,$invoice,$row,$month,$amounts)['charge'],null,null);
            $decisions=[self::BASIS_NS=>self::basisDecision($db,$invoice,$month,self::basisToken($invoice,$row,$check))];
            $key=$id.':'.$month;
        } else {
            $check=$archived ?? UpdOnecCheck::compare(null,null,null);
            $decisions=[self::NS=>self::current($db,$invoice,$month,$check),
                self::PAYMENT_NS=>self::current($db,$invoice,$month,$check,payment:true)];
            $key=self::key($invoice,$month);
        }
        $token=self::reopenToken(...array_values($decisions));
        if ($token===null || !hash_equals($token,$submitted))
            throw new RuntimeException('Решение изменилось. Откройте его заново.',409);
        $payment=$decisions[self::PAYMENT_NS] ?? [];
        if ((self::releaseChoice($payment)!==null || ($payment['source'] ?? null)==='issue'
                || ($decisions[self::NS]['source'] ?? null)==='erp')
            && UpdClosing::hasReservedInvoice($db,$month,$id))
            throw new RuntimeException('Счёт уже в журнале выпуска. Сначала завершите текущую операцию.',409);

        $disable=$db->prepare('UPDATE rental_facts SET operative=0 WHERE namespace=? AND source_key=? AND operative=1');
        foreach (array_filter($decisions) as $namespace=>$decision) {
            $disable->execute([$namespace,$key]);
            Audit::record(self::REOPEN,'contract',(int)$invoice['contract_id'],$decision,[
                'namespace'=>$namespace,'month'=>$month,'invoice_id'=>$id,'actor_id'=>(int)$actor['id'],
            ]);
        }
        return ['message'=>'Решение отменено. Строка возвращена в расхождения.'];
    }

    private static function key(array $invoice,string $month): string
    {
        return $invoice['contract_id'].':'.$month;
    }
}
