<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit,Auth,DB,SafeErrors};
use Modules\Integrations\{Support,YakovlevClosingDocuments,YakovlevDiadocApi,YakovlevDiadocHttpError,YakovlevOnecHttpError,YakovlevSandbox,YakovlevTestProgress};
use PDO;
use RuntimeException;

final class UpdClosing
{
    public const TRIAL='upd.closing-trial';
    public const BATCH='upd.closing-batch';
    public const NEXT='upd.closing-next';
    public const RETRY='upd.closing-retry';
    public const ROLLBACK='upd.closing-rollback';
    public const ACTIONS=[self::TRIAL,self::BATCH,self::NEXT,self::RETRY,self::ROLLBACK];
    private const FACT='rental_upd_closing';

    public static function date(string $month): ?string
    {
        $settings=YakovlevSandbox::closingSettings($month);
        if (!$settings) return null;
        $date=PaymentDayCalendar::lastWorkdayOfMonth($month,forSchedule:true)['date'] ?? null;
        return $date===$settings['date'] && $date<=date('Y-m-d') ? $date : null;
    }

    public static function journal(PDO $db,string $month): array
    {
        $query=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key LIKE ? AND operative=1 ORDER BY id');
        $query->execute([self::FACT,$month.':%']);
        $rows=[];
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $intent=Importer::decodeExact($raw);
            $rows[(int)$intent['invoice_id']]=$intent;
        }
        return $rows;
    }

    public static function reviewed(array $journal): bool
    {
        foreach ($journal as $row) if ($row['mode']==='trial' && !empty($row['was_saved'])) return true;
        return false;
    }

    public static function save(PDO $db,array $actor,string $action,array $input): array
    {
        if (!UpdAmountDecision::canDecide()) throw new RuntimeException('Выпуск УПД доступен бухгалтеру или администратору.',403);
        $month=UpdRegister::month($input['month'] ?? null);
        $date=self::date($month);
        if ($date===null) throw new RuntimeException('На сервере не подтверждена дата выпуска УПД за этот месяц.',409);
        $journal=self::journal($db,$month);
        $invoiceId=(int)($input['id'] ?? 0);
        if ($action===self::NEXT) {
            foreach ($journal as $id=>$row) {
                if ($row['mode']==='batch' && $row['state']==='queued' && self::readable($db,$month,$id)) {
                    return ['next'=>$id,'operation'=>$row['operation'],'message'=>'Запущена следующая строка.'];
                }
            }
            return ['message'=>'Обработка очереди завершилась. Проверьте статусы строк.'];
        }
        if (in_array($action,[self::RETRY,self::ROLLBACK],true)) {
            if (!self::readable($db,$month,$invoiceId) || !isset($journal[$invoiceId])) throw new RuntimeException('Запись выпуска недоступна.',404);
            $row=$journal[$invoiceId];
            if ($action===self::ROLLBACK && ($row['mode']!=='trial' || $row['state']==='rolled_back')) {
                throw new RuntimeException('Откат доступен для пробного документа.',409);
            }
            if ($action===self::RETRY && !in_array($row['state'],['queued','error','running'],true)) {
                throw new RuntimeException('Строка уже обработана. Обновите журнал.',409);
            }
            if (($input['operation'] ?? null)!==$row['operation']) throw new RuntimeException('Строка изменилась. Обновите журнал.',409);
            return ['next'=>$invoiceId,'operation'=>$row['operation'],'message'=>'Запрошена повторная проверка строки.'];
        }

        if (($input['confirmed'] ?? null)!=='1') throw new RuntimeException('Подтвердите выпуск документов.',422);
        if ($action===self::TRIAL) {
            foreach ($journal as $existing) {
                if ($existing['mode']==='trial' && $existing['state']!=='rolled_back') {
                    throw new RuntimeException('В журнале уже есть пробный выпуск за этот месяц.',409);
                }
            }
            if (!$invoiceId) throw new RuntimeException('Выберите один счёт для пробного УПД.',422);
        } elseif (!self::reviewed($journal)) {
            throw new RuntimeException('Сначала проверьте пробный УПД в черновиках Диадока.',409);
        }
        $invoices=UpdRegister::invoices($db,$month,$action===self::TRIAL ? $invoiceId : 0);
        $checks=UpdOnecCheck::load($db,$month);
        $count=0;
        foreach ($invoices as $invoice) {
            $id=(int)$invoice['id'];
            if (isset($journal[$id]) && $journal[$id]['state']!=='rolled_back') continue;
            $proof=self::eligible($db,$invoice,$checks[$id] ?? [],$month);
            if (isset($proof['reason'])) continue;
            $intent=['month'=>$month,'date'=>$date,'invoice_id'=>$id,'actor'=>(int)$actor['id'],'basis'=>$proof,
                'mode'=>$action===self::TRIAL ? 'trial' : 'batch','state'=>'queued','sale'=>Support::uuid(),'upd'=>Support::uuid(),
                'operation'=>Support::uuid(),'stage'=>'preflight'];
            self::write($db,$intent,$journal[$id] ?? null);
            if (++$count>=UpdRegister::MAX_DRAFTS) break;
        }
        if ($action===self::TRIAL) {
            if (!$count) throw new RuntimeException('Этот счёт пока не готов к пробному выпуску. Проверьте его статус.',409);
            return ['next'=>$invoiceId,'operation'=>$intent['operation'],'message'=>'Пробный УПД поставлен в очередь.'];
        }
        return ['message'=>$count ? 'Документы поставлены в очередь.' : 'Новых готовых документов нет. Продолжается сохранённая очередь.'];
    }

    public static function eligible(PDO $db,array $invoice,array $check,string $month): array
    {
        if (!in_array($invoice['kind'],['Аренда','Первый период'],true) || ($check['party_type'] ?? null)!=='company') {
            return ['reason'=>'Выпуск доступен для проверенной аренды организаций.'];
        }
        $amounts=[];
        $row=UpdRegister::row($db,$invoice,$month,$amounts,$check['party_type']);
        $decision=UpdAmountDecision::current($db,$invoice,$month,$check);
        $payment=UpdAmountDecision::current($db,$invoice,$month,$check,payment:true);
        $basisDecision=UpdAmountDecision::basisDecision($db,$invoice,$month,UpdAmountDecision::basisToken($invoice,$row,$check));
        if ($row['status']==='Исключён' || ($payment['source'] ?? null)==='skip' || ($basisDecision['source'] ?? null)==='skip') {
            return ['reason'=>'По этому счёту принято решение не выпускать УПД.'];
        }
        if (isset($row['original'])) return ['reason'=>'По этому счёту есть подтверждённый УПД 1С.'];
        return UpdReleaseBasis::inspect($db,$invoice,$check,$decision,$month);
    }

    private static function readable(PDO $db,string $month,int $id): bool
    {
        return (bool)UpdRegister::invoices($db,$month,$id);
    }

    public static function run(string $month,int $id,?string $operation,bool $rollback=false,?YakovlevTestProgress $progress=null): array
    {
        $db=DB::pdo();
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');
        $lockName='rental-upd-closing:'.$month;
        $lock->execute([$lockName]);
        if (!(int)$lock->fetchColumn()) throw new RuntimeException('Выполняется другая операция по УПД. Повторите проверку после её завершения.',409);
        try {
            $actor=Auth::user();
            if (!UpdAmountDecision::canDecide() || !$actor) throw new RuntimeException('Нет доступа к выпуску УПД.',403);
            $key=$month.':'.$id;
            $old=UpdEvidence::fact($db,self::FACT,$key);
            $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? null;
            if (!$invoice || !$old || ($operation!==null && $operation!==$old['operation'])) throw new RuntimeException('Запись выпуска изменилась.',409);
            if (($rollback && $old['mode']!=='trial') || (!$rollback && in_array($old['state'],['saved','rolled_back'],true))) {
                return ['message'=>'Строка уже обработана.'];
            }
            if (!$rollback && !empty($old['rollback_started'])) throw new RuntimeException('Сначала завершите откат пробного документа.',409);
            $intent=$old;
            $stored=$old;
            $persist=static function(array $data)use($db,&$stored):void {
                self::write($db,$data,$stored);
                $stored=$data;
            };
            try {
                $intent['state']='running';
                $intent['last_actor']=(int)$actor['id'];
                if ($rollback) $intent['rollback_started']=true;
                unset($intent['error']);
                $persist($intent);
                if (!$rollback) {
                    $check=UpdOnecCheck::load($db,$month)[$id] ?? [];
                    $proof=self::eligible($db,$invoice,$check,$month);
                    if (Importer::canonicalJson($proof)!==Importer::canonicalJson($intent['basis'])) {
                        if (!isset($intent['case']) && !isset($proof['reason'])) {
                            $intent['basis']=$proof;
                            $persist($intent);
                        } else {
                            throw new RuntimeException($proof['reason'] ?? 'Сверка счёта изменилась после начала выпуска.',409);
                        }
                    }
                }
                $client=YakovlevSandbox::configuredClosing($intent);
                if (!$client) throw new RuntimeException('Подключение 1С для выпуска УПД не настроено.',409);
                if ($progress) $client->reportProgress($progress);
                $provider=new YakovlevClosingDocuments($client,progress:$progress);
                if ($rollback) $provider->rollback($intent,$persist);
                else $provider->issue($intent,$invoice,$persist);
                return ['message'=>$rollback ? 'Пробный выпуск откачен.' : 'УПД создан и сохранён в черновиках Диадока.'];
            } catch (\Throwable $error) {
                $failed=$intent;
                $failed['state']='error';
                $failed['error']=self::error($error);
                $persist($failed);
                return ['message'=>$failed['error'],'failed'=>true];
            }
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    public static function error(\Throwable $error): string
    {
        if ($error instanceof YakovlevOnecHttpError) {
            return '1С вернула HTTP '.$error->details['http'].'. '.implode(' ',$error->details['messages']);
        }
        if ($error instanceof YakovlevDiadocHttpError) {
            return YakovlevDiadocApi::describe($error).' HTTP '.$error->getCode().'.'
                .($error->providerDetail!==null ? ' '.$error->providerDetail : '');
        }
        if ($error instanceof RuntimeException && $error->getCode()===409) return $error->getMessage();
        if (str_starts_with($error->getMessage(),'DIADOC_') && $error instanceof RuntimeException) return YakovlevDiadocApi::describe($error);
        if (preg_match('/^ONEC_SANDBOX_(?:CREATE|POSTING|UPD_[A-Z_]+)_HTTP_(\d{3})$/D',$error->getMessage(),$part)) {
            return '1С вернула HTTP '.$part[1].'. Проверьте статус этого шага.';
        }
        if (str_starts_with($error->getMessage(),'ONEC_')) return '1С не подтвердила результат шага. Проверьте документ перед повтором.';
        return 'Не удалось завершить операцию. Код обращения '.SafeErrors::record($error).'.';
    }

    private static function write(PDO $db,array $intent,?array $prior): void
    {
        DB::transaction(static function(PDO $db)use($intent,$prior):void {
            $json=Importer::json($intent);
            $key=$intent['month'].':'.$intent['invoice_id'];
            $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
                ON DUPLICATE KEY UPDATE fact_json=?,operative=1')->execute([self::FACT,$key,$json,$json]);
            $summary=static fn(array $row): array=>array_intersect_key($row,array_flip(['month','invoice_id','actor','last_actor','mode',
                'state','sale','upd','operation','stage','number','error','draft','rollback_started']));
            Audit::record('upd.closing','invoice',$intent['invoice_id'],$prior ? $summary($prior) : null,$summary($intent));
        });
    }
}
