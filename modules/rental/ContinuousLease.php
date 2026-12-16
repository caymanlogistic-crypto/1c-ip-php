<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Audit, DB, PagePolicy, View};
use PDO;
use RuntimeException;

final class ContinuousLease
{
    public const SAVE = 'contract.link-continuation';
    private const MODE = 'retained';

    private static function draft(int $id): array
    {
        Service::roles(['manager']);
        PagePolicy::requireCommand(self::SAVE);
        $contract=Access::contract($id,2);
        $origin=ExpiryContinuation::origin($contract);
        if ($contract['status']!=='draft' || !ContractDraft::input($contract)
            || ($origin && ($origin['mode'] ?? '')!==self::MODE)
            || !empty(Importer::decodeExact($contract['source_json'])['imported'])) {
            throw new RuntimeException('Выберите редактируемый черновик договора.',409);
        }
        return $contract;
    }

    private static function objectIds(array $rows): array
    {
        $ids=array_values(array_unique(array_map('intval',$rows)));
        sort($ids,SORT_NUMERIC);
        return $ids;
    }

    private static function hold(PDO $db,int $id): bool
    {
        $q=$db->prepare('SELECT 1 FROM rental_object_holds h WHERE h.contract_id=? AND h.return_confirmed=0 AND '
            .\App\ContractOccupancy::physicalPredicate('h').' LIMIT 1');
        $q->execute([$id]);
        return (bool)$q->fetchColumn();
    }

    private static function exact(PDO $db,array $prior,int $party,string $start,array $ids): bool
    {
        if (!$prior['end_date'] || $party!==(int)$prior['party_id'] || $start!==ExpiryNotice::nextDay($prior['end_date'])
            || !in_array($prior['status'],['active','reconciling'],true) || $prior['return_confirmed']!==null
            || ($prior['status']==='reconciling' && $prior['finish_date']!==$prior['end_date'])
            || ContractDraft::deleted($prior) || self::hold($db,(int)$prior['id'])) return false;
        $periods=CustomerBookings::periods($db,(int)$prior['id']);
        foreach ($periods as $term) if ($term['end_date']!==$prior['end_date']) return false;
        return $ids!==[] && $ids===self::objectIds(array_keys($periods));
    }

    private static function choices(PDO $db,array $draft): array
    {
        $input=ContractDraft::input($draft);
        if (empty($draft['start_date']) || empty($draft['party_id']) || !empty($input['booking_id'])) return [];
        $end=(new \DateTimeImmutable($draft['start_date']))->modify('-1 day')->format('Y-m-d');
        $query=$db->prepare("SELECT * FROM contracts WHERE id<>? AND party_id=? AND end_date=? AND status IN ('active','reconciling')");
        $query->execute([$draft['id'],$draft['party_id'],$end]);
        $choices=[];
        foreach ($query as $prior) {
            try { Access::contract((int)$prior['id']); }
            catch (RuntimeException $error) {if ($error->getCode()===403) continue; throw $error;}
            if (!self::exact($db,$prior,(int)$draft['party_id'],$draft['start_date'],self::objectIds($input['objects'] ?? []))) continue;
            $link=ExpiryContinuation::link($db,(int)$prior['id'],$end);
            if ($link && ($link['id']!== (int)$draft['id'] || ($link['mode'] ?? '')!==self::MODE)) continue;
            $choices[(int)$prior['id']]=$prior;
        }
        return $choices;
    }

    public static function form(): string
    {
        $draft=self::draft((int)($_GET['id'] ?? 0));
        $origin=ExpiryContinuation::origin($draft);
        $choices=[];
        foreach (self::choices(DB::pdo(),$draft) as $id=>$item) {
            $choices[$id]='Договор №'.$item['number'].' до '.Documents::dateText($item['end_date']);
        }
        if (!$choices && !$origin) {
            return RentalUI::reviewModal('Продолжение аренды',
                RentalUI::alert('Подходящего договора нет','Проверьте арендатора, состав помещений и даты в сохранённом черновике.','info'),
                '','contracts',closeLabel:'Вернуться');
        }
        $fields=DirectoryUi::select('predecessor','Прежний договор',[''=>'Выберите прежний договор']+$choices+($origin?[0=>'Снять связь']:[]),$origin['contract_id'] ?? '',true);
        $fields.='<p class="registry-ui-modal-help">Подходит для того же арендатора и тех же помещений, если новый договор начинается сразу после прежнего. Расчёты за прежний срок остаются в старом договоре.</p>';
        $fields.=DirectoryUi::checkbox('continuous_confirmed','Подтверждаю, что арендатор продолжает пользоваться помещениями',false);
        [$form,$button]=DirectoryUi::form(self::SAVE,$draft,$fields);
        return RentalUI::reviewModal('Продолжение аренды',$form,$button,'contracts',closeLabel:'Вернуться');
    }

    public static function save(PDO $db,array $actor,array $input): array
    {
        $draft=self::draft((int)$input['id']);
        Service::version($draft,$input);
        $id=(int)$draft['id'];
        $previous=ExpiryContinuation::origin($draft);
        if (!isset($input['predecessor']) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D',(string)$input['predecessor'])) {
            throw new RuntimeException('Выберите прежний договор.',422);
        }
        $priorId=(int)$input['predecessor'];
        $source=Importer::decodeExact($draft['source_json']);
        if (!$priorId && $previous) {
            self::release($db,$draft);
            unset($source['expiry_origin']);
        } else {
            if (($input['continuous_confirmed'] ?? '')!=='1') throw new RuntimeException('Подтвердите продолжение аренды.',422);
            $prior=self::choices($db,$draft)[$priorId] ?? null;
            if (!$prior || ($previous && $previous['contract_id']!==$priorId)) {
                throw new RuntimeException('Выбранный договор не подходит. Проверьте арендатора, помещения и даты.',409);
            }
            if ($previous) return ['id'=>$id,'message'=>'Связь уже сохранена.'];
            $source['expiry_origin']=['contract_id'=>$priorId,'end'=>$prior['end_date'],'mode'=>self::MODE];
            // The checkbox used for concurrent billing was never applied: remove it only from this draft.
            unset($source['draft_input']['billing_exception'],$source['draft_input']['billing_exception_present']);
            $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
                ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')
                ->execute([ExpiryContinuation::NS,ExpiryNotice::key($priorId,$prior['end_date']),
                    Importer::json(['kind'=>'contract','id'=>$id,'mode'=>self::MODE,'actor_id'=>(int)$actor['id']])]);
        }
        ContractHistory::remember($db,$draft,$actor,(string)$input['command_key']);
        $db->prepare('UPDATE contracts SET source_json=?,version=version+1 WHERE id=?')
            ->execute([Importer::json($source),$id]);
        Audit::record(self::SAVE,'contract',$id,$previous,$source['expiry_origin'] ?? []);
        return ['id'=>$id,'message'=>$priorId?'Связь с прежним договором сохранена.':'Связь с прежним договором снята.'];
    }

    public static function context(PDO $db,array $record,array $origin): array
    {
        $prior=Service::get($db,'contracts',(int)$origin['contract_id']);
        $link=ExpiryContinuation::link($db,(int)$prior['id'],$origin['end']);
        if (($link['mode'] ?? '')!==self::MODE || ($link['kind'] ?? '')!=='contract' || ($link['id'] ?? null)!==(int)$record['id']) {
            throw new RuntimeException('Связь прежнего и нового договора требует сверки.',409);
        }
        return ['retained'=>true,'contract_id'=>(int)$prior['id'],'end'=>$origin['end'],'prior'=>$prior,'link'=>$link];
    }

    public static function assertTerms(PDO $db,array $context,array $input): void
    {
        $prior=$context['prior'];
        $start=(string)($input['start_date'] ?? '');
        $ids=self::objectIds((array)($input['objects'] ?? []));
        if ($prior['end_date']!==$context['end'] || !empty($input['booking_id']) || OccupiedBilling::draftRows($input)
            || !self::exact($db,$prior,(int)($input['party_id'] ?? 0),$start,$ids)) {
            throw new RuntimeException('Для продолжения нужны тот же арендатор, те же помещения и начало на следующий день.',409);
        }
        foreach ($ids as $id) {
            if (($input['term_start'][$id] ?? $start)!==$start) {
                throw new RuntimeException('Укажите первый день нового договора для каждого помещения.',409);
            }
        }
    }

    public static function beforeActivation(PDO $db,array $record,array $origin): void
    {
        $periods=CustomerBookings::periods($db,(int)$record['id']);
        self::assertTerms($db,self::context($db,$record,$origin),[
            'party_id'=>$record['party_id'],'start_date'=>$record['start_date'],
            'objects'=>array_keys($periods),'term_start'=>array_column($periods,'start_date','object_id'),
        ]);
    }

    public static function retained(array $origin): bool
    {
        return ($origin['mode'] ?? '')===self::MODE;
    }

    public static function physicalProof(PDO $db,array $prior): ?array
    {
        if (in_array($prior['status'],['ended','closed'],true)
            && ($record=FinalSettlement::read($db,(int)$prior['id'])['continuation'] ?? [])) {
            return self::archiveProof($db,$prior,$record);
        }
        $end=$prior['finish_date'] ?? null;
        if (!$end || $end!==$prior['end_date'] || $prior['return_confirmed']!==null
            || !in_array($prior['status'],['reconciling','closed'],true)
            || $end>=date('Y-m-d')) return null;
        $link=ExpiryContinuation::link($db,(int)$prior['id'],$end);
        if (($link['mode'] ?? '')!==self::MODE || ($link['kind'] ?? '')!=='contract') return null;
        $q=$db->prepare('SELECT * FROM contracts WHERE id=?');
        $q->execute([$link['id']]);
        $next=$q->fetch();
        if (!$next) return null;
        $origin=ExpiryContinuation::origin($next);
        $start=ExpiryNotice::nextDay($end);
        if (!self::retained($origin) || ($origin['contract_id'] ?? null)!==(int)$prior['id']
            || ($origin['end'] ?? null)!==$end || !$next['signed'] || $next['start_date']!==$start
            || (int)$next['party_id']!==(int)$prior['party_id']
            || !in_array($next['status'],['active','reconciling','ended','closed'],true)) return null;
        $ids=array_keys(CustomerBookings::periods($db,(int)$prior['id']));
        if (!$ids || self::hold($db,(int)$prior['id'])) return null;
        $q=$db->prepare('SELECT DISTINCT object_id FROM contract_terms WHERE contract_id=? AND start_date=? ORDER BY object_id');
        $q->execute([$next['id'],$start]);
        if (self::objectIds($q->fetchAll(PDO::FETCH_COLUMN))!==self::objectIds($ids)) return null;
        try {
            $file=Evidence::latest($db,'contract',(int)$next['id'],'signed-contract');
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            return null;
        }
        return ['contract_id'=>(int)$next['id'],'number'=>$next['number'],'start_date'=>$start,
            'file_id'=>$file['id'],'sha256'=>$file['sha256']];
    }

    public static function archiveOptions(PDO $db,array $prior): array
    {
        $end=$prior['finish_date'] ?? null;
        if (!$end || $end>=date('Y-m-d') || $prior['return_confirmed']!==null
            || !in_array($prior['status'],['ended','closed'],true) || self::hold($db,(int)$prior['id'])) return [];
        $rooms=CustomerBookings::periods($db,(int)$prior['id']);
        if (!$rooms || array_unique(array_column($rooms,'end_date'))!==[$end]) return [];
        $start=ExpiryNotice::nextDay($end);
        $q=$db->prepare("SELECT * FROM contracts WHERE id<>? AND party_id=? AND start_date=?
            AND status IN ('active','reconciling','ended','closed') ORDER BY id");
        $q->execute([$prior['id'],$prior['party_id'],$start]);
        $options=[];
        foreach ($q->fetchAll() as $next) {
            if (ContractDraft::deleted($next)) continue;
            $nextRooms=CustomerBookings::periods($db,(int)$next['id']);
            if (array_keys($nextRooms)!==array_keys($rooms) || array_unique(array_column($nextRooms,'start_date'))!==[$start]) {
                continue;
            }
            $origin=ExpiryContinuation::origin($next);
            if ($origin && (int)($origin['contract_id'] ?? 0)!==(int)$prior['id']) continue;
            $options[(int)$next['id']]=$next;
        }
        return $options;
    }

    public static function archiveDecision(PDO $db,array $prior,array $input): array
    {
        if ($prior['status']!=='ended') throw new RuntimeException('Выберите архивный договор на финальной сверке.',409);
        if (($input['successor_id'] ?? '')==='none') return [];
        $nextId=(int)($input['successor_id'] ?? 0);
        if (!$nextId || ($input['confirmed'] ?? null)!=='1')
            throw new RuntimeException('Выберите следующий договор и подтвердите, что арендатор остался в помещениях.',422);
        Access::contract($nextId);
        $next=self::archiveOptions($db,$prior)[$nextId] ?? null;
        if (!$next) throw new RuntimeException('Выберите договор того же арендатора на те же помещения со следующего дня.',409);
        $record=['contract_id'=>$nextId,'number'=>$next['number'],'start_date'=>$next['start_date']];
        $priorRecord=FinalSettlement::read($db,(int)$prior['id'])['continuation'] ?? [];
        if ((int)($priorRecord['contract_id'] ?? 0)===$nextId && self::archiveProof($db,$prior,$priorRecord)) return $priorRecord;
        $file=Evidence::findLatest($db,'contract',$nextId,'signed-contract');
        if (!$file) return $record;
        Evidence::integrity($file);
        return $record+['file_id'=>$file['id'],'sha256'=>$file['sha256']];
    }

    private static function archiveProof(PDO $db,array $prior,array $record): ?array
    {
        $nextId=(int)($record['contract_id'] ?? 0);
        $next=self::archiveOptions($db,$prior)[$nextId] ?? null;
        if (!$next || empty($record['file_id']) || ($record['number'] ?? null)!==$next['number']
            || ($record['start_date'] ?? null)!==$next['start_date']) return null;
        $q=$db->prepare("SELECT * FROM rental_files WHERE id=? AND entity_type='contract'
            AND entity_id=? AND kind='signed-contract'");
        $q->execute([$record['file_id'],$nextId]);
        $file=$q->fetch();
        if (!$file || !hash_equals((string)($record['sha256'] ?? ''),$file['sha256'])) return null;
        try {
            Evidence::integrity($file);
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            return null;
        }
        return $record;
    }

    public static function release(PDO $db,array $draft): void
    {
        $origin=ExpiryContinuation::origin($draft);
        if (!self::retained($origin)) return;
        $link=ExpiryContinuation::link($db,$origin['contract_id'],$origin['end']);
        if (($link['mode'] ?? '')!==self::MODE || ($link['id'] ?? null)!==(int)$draft['id']) return;
        $db->prepare('UPDATE rental_facts SET operative=0 WHERE namespace=? AND source_key=?')
            ->execute([ExpiryContinuation::NS,ExpiryNotice::key($origin['contract_id'],$origin['end'])]);
    }
}
