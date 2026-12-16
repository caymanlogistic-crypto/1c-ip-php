<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit,Auth,DB,PagePolicy};
use PDO;
use RuntimeException;

/** Records the two credits already agreed by the parties in the signed D20. */
final class RusSteelD20
{
    public const ACTION='closing.rus-steel-d20';
    public const TOTAL='279067.95';
    public const SECURITY='260000.00';
    public const MONTH='2027-01';
    private const AGREEMENT_SHA='0a0fcae2eb703146f36546513091e6a5e3693932a281c3c4639ec95e488cbb5c';
    private const TITLE='Учесть зачёт по подписанному соглашению';

    public static function canRecord(array $contract): bool
    {
        $user=Auth::user();
        return (int)$contract['id']===RusSteelLeaseLink::PRIOR && in_array($user['role'] ?? '',['admin','accountant'],true)
            && Auth::can('finance.write') && PagePolicy::level('rental.reconciliation',$user)>=2;
    }

    public static function entry(PDO $db): array
    {
        return FinalSettlement::fact($db,SecurityDeposit::LEDGER,self::key());
    }

    public static function rentAmount(): string
    {
        return bcsub(self::TOTAL,self::SECURITY,2);
    }

    public static function button(array $contract,array $ledger): string
    {
        if (!self::canRecord($contract) || $ledger['moves'] || ($ledger['statement']['amount'] ?? '')!==self::TOTAL) return '';
        $target=Controller::query('SELECT status,source_json FROM contracts WHERE id=?',[RusSteelLeaseLink::ID])[0] ?? [];
        if (($target['status'] ?? '')!=='active' || empty(Importer::decodeExact($target['source_json'])[RusSteelLeaseLink::FACT])) return '';
        return '<div class="demo-row">'.RentalUI::button(self::TITLE,
            '/rental/action-form?id='.RusSteelLeaseLink::PRIOR.'&action='.self::ACTION).'</div>';
    }

    public static function form(array $contract): string
    {
        self::authorize($contract);
        $db=DB::pdo();
        $target=Access::contract(RusSteelLeaseLink::ID);
        $agreement=self::agreement($db,$contract);
        $signed=RusSteelLeaseLink::signed($db);
        $fields=RentalUI::pairs([['Прежний договор','№133'],['Новый договор','№163 · помещение 264Н/22'],
            ['В обеспечение',Controller::money(self::SECURITY)],['В аренду за январь 2027',Controller::money(self::rentAmount())]])
            .'<div class="demo-row">'.Controller::link('/rental/download?id='.$agreement['id'],'Подписанное соглашение').' '
            .Controller::link('/rental/download?id='.$signed['id'],'Подписанный договор №163').'</div>'
            .'<p class="registry-ui-modal-help">В ERP сохраняется зачёт по соглашению. Поступление из банка и новые счета не создаются.</p>'
            .PremisesActsCard::hidden('target_version',(string)$target['version'])
            .'<label class="registry-ui-checkbox"><input type="checkbox" name="confirmed" value="1" required><span>Сверил ведомость 1С, условия №163 и подписанное соглашение</span></label>';
        return RentalUI::modal(self::TITLE,Controller::form(self::ACTION,RusSteelLeaseLink::PRIOR,(int)$contract['version'],$fields,'Учесть зачёт'),
            '', 'reconciliation');
    }

    public static function execute(PDO $db,array $actor,array $input): array
    {
        $old=Access::contract((int)($input['id'] ?? 0),2);
        self::authorize($old);
        if (($input['confirmed'] ?? null)!=='1') throw new RuntimeException('Подтвердите сверку оснований зачёта.',422);
        Access::contract(RusSteelLeaseLink::ID,2);
        $old=Service::get($db,'contracts',RusSteelLeaseLink::PRIOR);
        $new=Service::get($db,'contracts',RusSteelLeaseLink::ID);
        if (self::entry($db)) return ['id'=>RusSteelLeaseLink::PRIOR,'message'=>'Зачёт по соглашению уже учтён.'];
        Service::version($old,$input);
        Service::version($new,['version'=>$input['target_version'] ?? null]);
        $basis=Importer::decodeExact($new['source_json'])[RusSteelLeaseLink::FACT] ?? [];
        if ($old['number']!=='133' || $new['number']!=='163' || $old['party_id']!==$new['party_id']
            || !in_array($old['status'],['reconciling','ended'],true) || $new['status']!=='active' || !$new['signed']
            || ($basis['object_id'] ?? null)!==RusSteelLeaseLink::OBJECT || $new['amount']!==self::SECURITY
            || array_map('intval',array_keys(Occupancy::objects($db,RusSteelLeaseLink::ID)))!==[RusSteelLeaseLink::OBJECT])
            throw new RuntimeException('Проверьте связанный подписанный договор №163 по помещению 264Н/22.',409);
        $agreement=self::agreement($db,$old);
        $signed=RusSteelLeaseLink::signed($db);
        $statement=SecurityDeposit::statement($db,RusSteelLeaseLink::PRIOR);
        if (($statement['amount'] ?? '')!==self::TOTAL || ($statement['confirmed_on'] ?? '')!=='2026-12-15'
            || SecurityDeposit::obligation($db,RusSteelLeaseLink::PRIOR)
            || SecurityDeposit::movements($db,RusSteelLeaseLink::PRIOR) || SecurityDeposit::movements($db,RusSteelLeaseLink::ID))
            throw new RuntimeException('Остаток обеспечения или учтённые операции изменились. Сверьте ведомость 1С.',409);
        self::assertTargetInvoices($db);
        $event=['kind'=>self::ACTION,'contract'=>RusSteelLeaseLink::PRIOR,'target'=>RusSteelLeaseLink::ID,
            'amount'=>self::TOTAL,'security_amount'=>self::SECURITY,'rent_amount'=>self::rentAmount(),'rent_month'=>self::MONTH,
            'document'=>$agreement,'signed_target'=>['id'=>$signed['id'],'sha256'=>$signed['sha256']],
            'statement'=>$statement,'actor_id'=>(int)$actor['id'],'actor'=>$actor['name'],'role'=>$actor['role'],
            'date'=>$agreement['date'],'recorded_at'=>date(DATE_ATOM),'reason'=>'Пункт 3 подписанного соглашения по договору №133'];
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
            ->execute([SecurityDeposit::LEDGER,self::key(),Importer::json($event)]);
        $db->prepare('UPDATE contracts SET version=version+1 WHERE id IN (?,?)')
            ->execute([RusSteelLeaseLink::PRIOR,RusSteelLeaseLink::ID]);
        Audit::record(self::ACTION,'contract',RusSteelLeaseLink::PRIOR,null,$event);
        Audit::record(self::ACTION,'contract',RusSteelLeaseLink::ID,null,$event);
        return ['id'=>RusSteelLeaseLink::PRIOR,'message'=>'Зачёт по договору №163 учтён раздельно в обеспечение и аренду за январь.'];
    }

    /** Apply a credit only to one unambiguous active obligation for the intended purpose. */
    public static function invoiceCredit(PDO $db,array $invoice): string
    {
        if ((int)($invoice['contract_id'] ?? 0)!==RusSteelLeaseLink::ID || ($invoice['status'] ?? '')!=='active') return '0.00';
        $security=$invoice['kind']===SecurityDeposit::KIND && $invoice['period']==='Обеспечение';
        if (!$security && ($invoice['kind']!=='Аренда' || $invoice['period']!==self::MONTH)) return '0.00';
        $move=self::entry($db);
        if (!$move) return '0.00';
        $q=$db->prepare("SELECT id FROM invoices WHERE contract_id=? AND kind=? AND period=? AND status='active' ORDER BY id");
        $q->execute([RusSteelLeaseLink::ID,$invoice['kind'],$invoice['period']]);
        if (array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))!==[(int)$invoice['id']]) return '0.00';
        $amount=$security?$move['security_amount']:$move['rent_amount'];
        return $invoice['amount']!==null && bccomp($invoice['amount'],$amount,2)>=0?$amount:'0.00';
    }

    private static function assertTargetInvoices(PDO $db): void
    {
        $q=$db->prepare("SELECT kind,period,amount,paid,status FROM invoices WHERE contract_id=? AND status<>'revoked'
            AND (kind=? OR (kind='Аренда' AND period=?)) FOR UPDATE");
        $q->execute([RusSteelLeaseLink::ID,SecurityDeposit::KIND,self::MONTH]);
        $seen=[];
        foreach ($q->fetchAll() as $invoice) {
            $kind=$invoice['kind'];
            $isSecurity=$kind===SecurityDeposit::KIND;
            $due=$isSecurity?self::SECURITY:self::rentAmount();
            if (isset($seen[$kind]) || $invoice['status']!=='active' || $invoice['amount']===null || $invoice['paid']===null
                || ($isSecurity && ($invoice['period']!=='Обеспечение' || $invoice['amount']!==self::SECURITY))
                || bccomp(bcsub($invoice['amount'],$invoice['paid'],2),$due,2)<0)
                throw new RuntimeException('Обязательство или оплата по новому договору изменились. Сверьте остаток до зачёта.',409);
            $seen[$kind]=true;
        }
    }

    private static function agreement(PDO $db,array $contract): array
    {
        $file=SecurityDepositEvidence::agreement($db,$contract);
        if (!hash_equals(self::AGREEMENT_SHA,$file['sha256']))
            throw new RuntimeException('Нужна проверенная подписанная редакция соглашения по №133.',409);
        return $file;
    }

    private static function authorize(array $contract): void
    {
        if (!self::canRecord($contract)) throw new RuntimeException('Зачёт доступен бухгалтеру в карточке договора №133.',403);
        PagePolicy::requireCommand(self::ACTION);
    }

    private static function key(): string
    {
        return 'transfer:'.RusSteelLeaseLink::PRIOR.':'.self::AGREEMENT_SHA;
    }
}
