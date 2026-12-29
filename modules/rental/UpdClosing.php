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
    public const BATCH_ROLLBACK='upd.closing-batch-rollback';
    public const SAMPLE='upd.closing-sample';
    public const SAMPLE_ROLLBACK='upd.closing-sample-rollback';
    public const NEXT='upd.closing-next';
    public const RETRY='upd.closing-retry';
    public const ROLLBACK='upd.closing-rollback';
    public const RECONCILE='upd.closing-reconcile';
    public const BACKGROUND=[self::BATCH,self::SAMPLE,self::SAMPLE_ROLLBACK,self::BATCH_ROLLBACK];
    public const ACTIONS=[self::TRIAL,self::NEXT,self::RETRY,self::ROLLBACK,self::RECONCILE,...self::BACKGROUND];
    public const SAMPLE_SIZE=5;
    private const FACT='rental_upd_closing';

    public static function date(string $month): ?string
    {
        return self::availability($month)['date'];
    }

    public static function availability(string $month): array
    {
        $planned=PaymentDayCalendar::lastWorkdayOfMonth($month,forSchedule:true)['date'] ?? null;
        if (!YakovlevSandbox::closingSettings($month)) return ['date'=>null,'planned'=>$planned,
            'problem'=>'Администратору ERP нужно настроить выпуск в 1С и Диадоке за этот месяц.'];
        return ['date'=>date('Y-m-d'),'planned'=>$planned,'problem'=>null];
    }

    public static function availabilityText(array $availability): string
    {
        return $availability['problem'] ?? 'Дата УПД · '.Documents::dateText($availability['date']);
    }

    public static function validDocumentDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D',$value,$parts)
            && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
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
        foreach ($journal as $row) {
            if (!empty($row['trial_proof']) || (in_array($row['mode'],['trial','sample'],true) && !empty($row['was_saved']))) return true;
        }
        return false;
    }

    public static function hasReservedInvoice(PDO $db,string $month,int $id): bool
    {
        $row=UpdEvidence::fact($db,self::FACT,$month.':'.$id);
        return $row && $row['state']!=='rolled_back';
    }

    public static function save(PDO $db,array $actor,string $action,array $input): array
    {
        if (!UpdAmountDecision::canDecide()) throw new RuntimeException('Выпуск УПД доступен бухгалтеру или администратору.',403);
        $month=UpdRegister::month($input['month'] ?? null);
        $invoiceId=(int)($input['id'] ?? 0);
        if ($action===self::RECONCILE) {
            $row=self::entry($db,$month,$invoiceId);
            if (!self::readable($db,$month,$invoiceId) || !self::canReconcile($row)) {
                throw new RuntimeException('Запись о черновике Диадока недоступна.',404);
            }
            if (($input['operation'] ?? null)!==$row['operation']) {
                throw new RuntimeException('Строка изменилась. Откройте основание УПД заново.',409);
            }
            return ['next'=>$invoiceId,'operation'=>$row['operation'],'message'=>'Запрошена сверка статуса Диадока.'];
        }
        $availability=self::availability($month);
        $date=$availability['date'];
        if ($date===null) throw new RuntimeException(self::availabilityText($availability),409);
        $journal=self::journal($db,$month);
        if ($action===self::NEXT) {
            $batch=UpdClosingBatch::current($db,$month);
            if (PHP_SAPI!=='cli' || ($batch['state'] ?? null)!=='running' || $batch['actor']!==(int)$actor['id']
                || ($input['batch'] ?? null)!==$batch['key']) throw new RuntimeException('Нет действующего массового выпуска.',409);
            $unreadable=false;
            foreach ($journal as $id=>$row) {
                if (!self::jobPending($row,$batch) || ($batch['items'][$id] ?? null)!==$row['operation']) continue;
                if (self::readable($db,$month,$id)) {
                    return ['next'=>$id,'operation'=>$row['operation'],'rollback'=>self::rollbackMode($batch)!==null,
                        'message'=>'Запущена следующая строка.'];
                }
                $unreadable=true;
            }
            if ($unreadable) throw new RuntimeException('Остались счета, к которым у автора выпуска больше нет доступа.',403);
            return ['message'=>'Обработка очереди завершилась. Проверьте статусы строк.'];
        }
        if (in_array($action,[self::RETRY,self::ROLLBACK],true)) {
            if (!self::readable($db,$month,$invoiceId) || !isset($journal[$invoiceId])) throw new RuntimeException('Запись выпуска недоступна.',404);
            $row=$journal[$invoiceId];
            if ($action===self::ROLLBACK && self::sent($row)) {
                throw new RuntimeException('Исходящий УПД уже отправлен. Откат пробного выпуска недоступен.',409);
            }
            if ($action===self::ROLLBACK && ($row['mode']!=='trial' || $row['state']==='rolled_back')) {
                throw new RuntimeException('Откат доступен для пробного документа.',409);
            }
            if ($action===self::RETRY && !in_array($row['state'],['queued','error','running'],true)) {
                throw new RuntimeException('Строка уже обработана. Обновите журнал.',409);
            }
            if ($action===self::RETRY && in_array($row['mode'],['batch','sample'],true) && self::batchActive($db,$month)) {
                throw new RuntimeException('Дождитесь завершения массового выпуска.',409);
            }
            if (($input['operation'] ?? null)!==$row['operation']) throw new RuntimeException('Строка изменилась. Обновите журнал.',409);
            return ['next'=>$invoiceId,'operation'=>$row['operation'],'message'=>'Запрошена повторная проверка строки.'];
        }

        if (($input['confirmed'] ?? null)!=='1') throw new RuntimeException('Подтвердите операцию с документами.',422);
        if (self::batchActive($db,$month)) {
            throw new RuntimeException('Дождитесь завершения текущей очереди УПД.',409);
        }
        if ($action===self::BATCH_ROLLBACK) {
            $selection=self::batchRollbackSelection($journal);
            if (!$selection['items']) throw new RuntimeException('Документов массового выпуска для отката нет.',409);
            foreach (array_keys($selection['items']) as $id) {
                if (!self::readable($db,$month,$id)) throw new RuntimeException('Один из счетов массового выпуска недоступен.',403);
            }
            if (($input['rollback_token'] ?? null)!==$selection['token']) {
                throw new RuntimeException('Состав массового выпуска изменился. Откройте подтверждение заново.',409);
            }
            return UpdClosingBatch::reserve($db,$month,$actor,$selection['items'],'batch-rollback');
        }
        $sampleRows=self::sampleRows($journal);
        $items=[];
        if ($action===self::SAMPLE_ROLLBACK || ($action===self::SAMPLE && $sampleRows)) {
            foreach ($sampleRows as $id=>$row) {
                if ($action===self::SAMPLE && !self::issuePending($row,'sample')) continue;
                if ($action===self::SAMPLE_ROLLBACK && self::sent($row)) continue;
                if (!self::readable($db,$month,$id)) throw new RuntimeException('Один из пробных счетов недоступен.',403);
                $items[$id]=$row['operation'];
            }
            if (!$items) throw new RuntimeException($action===self::SAMPLE
                ? 'Сначала откатите предыдущий пробный выпуск на пять компаний.' : 'Пробные документы для отката не найдены.',409);
            return UpdClosingBatch::reserve($db,$month,$actor,$items,$action===self::SAMPLE ? 'sample' : 'sample-rollback');
        }
        if ($action===self::TRIAL) {
            foreach ($journal as $existing) {
                if ($existing['mode']==='trial' && $existing['state']!=='rolled_back') {
                    throw new RuntimeException('В журнале уже есть пробный выпуск за этот месяц.',409);
                }
            }
            if (!$invoiceId) throw new RuntimeException('Выберите один счёт для пробного УПД.',422);
        }
        $selected=self::selectedIds($action,$input);
        if ($action===self::BATCH) {
            $readable=array_column(UpdRegister::invoices($db,$month),null,'id');
            foreach ($journal as $id=>$row) {
                if (isset($readable[$id]) && self::issuePending($row,'batch')) $items[$id]=$row['operation'];
            }
            if ($items) {
                if ($selected) throw new RuntimeException('Сначала завершите предыдущую очередь УПД.',409);
                return UpdClosingBatch::reserve($db,$month,$actor,$items);
            }
        }
        if (array_key_exists('document_date',$input)) {
            $date=$input['document_date'];
            if (!self::validDocumentDate($date)) throw new RuntimeException('Укажите корректную дату УПД.',422);
        }
        $parties=[];
        $onecParties=[];
        $invoices=UpdRegister::invoices($db,$month,$action===self::TRIAL ? $invoiceId : 0);
        $checks=UpdOnecCheck::load($db,$month);
        $count=0;
        foreach ($invoices as $invoice) {
            $id=(int)$invoice['id'];
            if ($selected && !isset($selected[$id])) continue;
            if (isset($journal[$id]) && $journal[$id]['state']!=='rolled_back') continue;
            $proof=self::eligible($db,$invoice,$checks[$id] ?? [],$month);
            if (isset($proof['reason'])) continue;
            if ($action===self::SAMPLE) {
                if (isset($parties[$invoice['party_id']]) || isset($onecParties[$proof['party']])) continue;
                $parties[$invoice['party_id']]=true;
                $onecParties[$proof['party']]=true;
            }
            $intent=['month'=>$month,'date'=>$date,'invoice_id'=>$id,'actor'=>(int)$actor['id'],'basis'=>$proof,
                'mode'=>match ($action) {self::TRIAL=>'trial',self::SAMPLE=>'sample',default=>'batch'},
                'state'=>'queued','sale'=>Support::uuid(),'upd'=>Support::uuid(),
                'operation'=>Support::uuid(),'stage'=>'preflight'];
            if (isset($journal[$id]) && self::reviewed([$journal[$id]])) $intent['trial_proof']=true;
            self::write($db,$intent,$journal[$id] ?? null);
            $items[$id]=$intent['operation'];
            ++$count;
            if ($action!==self::BATCH && $count>=UpdRegister::MAX_DRAFTS) break;
        }
        if ($action===self::TRIAL) {
            if (!$count) throw new RuntimeException('Этот счёт пока не готов к пробному выпуску. Проверьте его статус.',409);
            return ['next'=>$invoiceId,'operation'=>$intent['operation'],'message'=>'Пробный УПД поставлен в очередь.'];
        }
        if ($selected && count($items)!==count($selected)) {
            throw new RuntimeException($action===self::SAMPLE
                ? 'Для пробы нужны пять готовых счетов пяти разных компаний. Откройте окно выпуска заново.'
                : 'Один или несколько выбранных счетов больше не готовы к выпуску. Обновите список.',409);
        }
        return UpdClosingBatch::reserve($db,$month,$actor,$items,$action===self::SAMPLE ? 'sample' : 'batch');
    }

    public static function sampleRows(array $journal): array
    {
        return array_filter($journal,static fn(array $row): bool=>$row['mode']==='sample' && $row['state']!=='rolled_back');
    }

    public static function batchRollbackSelection(array $journal): array
    {
        $items=[];
        foreach ($journal as $id=>$entry) {
            if (self::canRollback($entry,'batch')) $items[$id]=$entry['operation'];
        }
        return ['items'=>$items,'token'=>$items ? hash('sha256',Importer::canonicalJson($items)) : null];
    }

    private static function canRollback(array $entry,string $mode): bool
    {
        return $entry['mode']===$mode && $entry['state']!=='rolled_back' && !self::sent($entry);
    }

    private static function rollbackMode(array $job): ?string
    {
        return match ($job['kind'] ?? null) {
            'sample-rollback'=>'sample',
            'batch-rollback'=>'batch',
            default=>null,
        };
    }

    private static function sampleIds(mixed $raw): array
    {
        if (!is_string($raw) || !preg_match('/\A[1-9]\d{0,17}(?:,[1-9]\d{0,17}){'.(self::SAMPLE_SIZE-1).'}\z/D',$raw)) {
            throw new RuntimeException('Выберите пять готовых счетов для пробы.',422);
        }
        $ids=array_fill_keys(explode(',',$raw),true);
        if (count($ids)!==self::SAMPLE_SIZE) throw new RuntimeException('Выберите счета пяти разных компаний.',422);
        return $ids;
    }

    private static function selectedIds(string $action,array $input): array
    {
        if ($action===self::SAMPLE) return self::sampleIds($input['sample_ids'] ?? null);
        if ($action!==self::BATCH || !array_key_exists('selected_ids',$input)) return [];
        $raw=$input['selected_ids'];
        if (!is_string($raw) || !preg_match('/\A[1-9]\d{0,17}(?:,[1-9]\d{0,17}){0,'.(UpdRegister::MAX_DRAFTS-1).'}\z/D',$raw)) {
            throw new RuntimeException('Выберите от одного до '.UpdRegister::MAX_DRAFTS.' готовых счетов для выпуска УПД.',422);
        }
        $numbers=explode(',',$raw);
        $ids=array_fill_keys($numbers,true);
        if (count($ids)!==count($numbers)) throw new RuntimeException('Проверьте список выбранных счетов.',422);
        return $ids;
    }

    private static function batchActive(PDO $db,string $month): bool
    {
        return in_array(UpdClosingBatch::state($db,$month,UpdClosingBatch::current($db,$month)),['starting','running'],true);
    }

    public static function scheduleCounts(PDO $db,string $month): array
    {
        $checks=UpdOnecCheck::load($db,$month);
        $journal=self::journal($db,$month);
        $counts=['issued'=>0,'ready'=>0,'discrepancies'=>0,'pending'=>0,'failed'=>0,'samples'=>0];
        $issued=[];
        $rentAmounts=[];
        foreach (UpdRegister::invoices($db,$month) as $invoice) {
            if (!in_array($invoice['kind'],['Аренда','Первый период'],true)) continue;
            $id=(int)$invoice['id'];
            $entry=$journal[$id] ?? [];
            $state=$entry['state'] ?? null;
            if ($state!==null && $state!=='rolled_back') {
                if ($state==='saved' || $state==='onec_only') {
                    if ($entry['mode']==='sample') $counts['samples']++;
                    else $issued[$entry['sale'] ?? 'invoice:'.$id]=[
                        'state'=>$state,'party'=>$invoice['party_name'],'reason'=>$entry['edo_reason'] ?? null,
                        'edo_status'=>$entry['edo']['status'] ?? null,
                    ];
                } elseif ($state==='running' || $state==='queued') $counts['pending']++;
                else $counts['failed']++;
                continue;
            }
            $check=$checks[$id] ?? [];
            $row=UpdRegister::row($db,$invoice,$month,$rentAmounts,$check['party_type'] ?? null);
            if (isset($row['original'])) {
                $original=$row['original']['record'];
                // A saved archive can lag behind a confirmed rollback.
                if ($state==='rolled_back' && ($entry['sale'] ?? null)===$original['source_key']) $counts['discrepancies']++;
                else $issued[$original['source_key']] ??= ['state'=>'unknown'];
                continue;
            }
            $proof=self::eligible($db,$invoice,$check,$month,$row);
            if (!empty($proof['excluded'])) continue;
            $counts[isset($proof['reason']) ? 'discrepancies' : 'ready']++;
        }
        $counts['issued']=count($issued);
        $counts['drafts']=$counts['sent']=$counts['signed']=$counts['onec_only']=$counts['edo_unknown']=0;
        $counts['no_exchange']=[];
        foreach ($issued as $document) {
            if ($document['state']==='saved') {
                $bucket=match ($document['edo_status']) {
                    'sent'=>'sent', 'signed'=>'signed', default=>'drafts',
                };
                $counts[$bucket]++;
            } elseif ($document['state']==='onec_only') {
                $counts['onec_only']++;
                if ($document['reason']===YakovlevClosingDocuments::NO_EXCHANGE) {
                    $counts['no_exchange'][$document['party']]=true;
                }
            } else $counts['edo_unknown']++;
        }
        $counts['no_exchange']=array_keys($counts['no_exchange']);
        $counts['remaining']=$counts['ready']+$counts['discrepancies']+$counts['pending']+$counts['failed']+$counts['samples'];
        return $counts;
    }

    public static function eligible(PDO $db,array $invoice,array $check,string $month,?array $row=null): array
    {
        try {
            RentInvoiceRelease::assertNotRollingBack($db,$invoice);
        } catch (RuntimeException $error) {
            if ($error->getCode()!==409) throw $error;
            return ['reason'=>$error->getMessage()];
        }
        if (!in_array($invoice['kind'],['Аренда','Первый период'],true)) {
            return ['reason'=>'Выпуск доступен для проверенной аренды организаций.'];
        }
        $amounts=[];
        $row ??= UpdRegister::row($db,$invoice,$month,$amounts,$check['party_type'] ?? null);
        if (!$check) $check=UpdOnecCheck::compare(UpdReconciliation::amounts($db,$invoice,$row,$month,$amounts)['charge'],null,null);
        $decision=UpdAmountDecision::current($db,$invoice,$month,$check);
        $payment=UpdAmountDecision::current($db,$invoice,$month,$check,payment:true);
        $basisDecision=UpdAmountDecision::basisDecision($db,$invoice,$month,UpdAmountDecision::basisToken($invoice,$row,$check));
        if ($row['status']==='Исключён' || ($payment['source'] ?? null)==='skip' || ($basisDecision['source'] ?? null)==='skip') {
            return ['reason'=>'По этому счёту принято решение не выпускать УПД.','excluded'=>true];
        }
        if (($check['party_type'] ?? null)!=='company') return ['reason'=>'Выпуск доступен для проверенной аренды организаций.'];
        if (isset($row['original'])) return ['reason'=>'По этому счёту есть подтверждённый УПД 1С.'];
        return UpdReleaseBasis::forDecision($db,$invoice,$check,$decision,$month,$payment);
    }

    private static function readable(PDO $db,string $month,int $id): bool
    {
        return (bool)UpdRegister::invoices($db,$month,$id);
    }

    public static function issuePending(array $row,string $mode): bool
    {
        return $row['mode']===$mode && in_array($row['state'],['queued','running'],true) && empty($row['rollback_started']);
    }

    public static function jobPending(array $row,array $job): bool
    {
        $mode=self::rollbackMode($job);
        if ($mode===null) return self::issuePending($row,$job['kind'] ?? 'batch');
        return self::canRollback($row,$mode)
            && ($row['state']!=='error' || ($row['rollback_run'] ?? null)!==$job['key']);
    }

    public static function entry(PDO $db,string $month,int $id): array
    {
        return UpdEvidence::fact($db,self::FACT,$month.':'.$id);
    }

    public static function canReconcile(array $entry): bool
    {
        return ($entry['state'] ?? null)==='saved'
            && isset($entry['draft']['message'],$entry['draft']['entity'],$entry['draft']['date'],$entry['draft']['number'],
                $entry['case']['boxes'][0]['box'],$entry['case']['boxes'][1]['box'])
            && is_string($entry['basis']['amount'] ?? null);
    }

    public static function sent(array $entry): bool
    {
        return in_array($entry['edo']['status'] ?? null,['sent','signed'],true);
    }

    public static function run(string $month,int $id,?string $operation,bool $rollback=false,
        ?YakovlevTestProgress $progress=null,bool $batchStep=false,bool $willRetry=false,?string $rollbackRun=null,
        bool $reconcile=false): array
    {
        $db=DB::pdo();
        $lock=$db->prepare($batchStep ? 'SELECT GET_LOCK(?,20)' : 'SELECT GET_LOCK(?,0)');
        $lockName='rental-upd-closing:'.$month;
        $lock->execute([$lockName]);
        if (!(int)$lock->fetchColumn()) {
            $message='Выполняется другая операция по УПД. Повторите проверку после её завершения.';
            if ($batchStep) return ['message'=>$message,'processed'=>false,'retryable'=>true];
            throw new RuntimeException($message,409);
        }
        try {
            $actor=Auth::user();
            if (!UpdAmountDecision::canDecide() || !$actor) throw new RuntimeException('Нет доступа к выпуску УПД.',403);
            $old=self::entry($db,$month,$id);
            $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? null;
            if (!$invoice || !$old || ($operation!==null && $operation!==$old['operation'])) throw new RuntimeException('Запись выпуска изменилась.',409);
            if ($reconcile) return self::reconcileDiadoc($db,$old,(int)$actor['id'],$progress);
            if (self::sent($old)) return ['message'=>'Исходящий УПД уже отправлен.'];
            $rollbackMode='trial';
            if ($rollbackRun!==null) {
                $job=UpdClosingBatch::current($db,$month);
                $rollbackMode=self::rollbackMode($job ?? []);
                if (!$rollback || $rollbackMode===null || ($job['key'] ?? null)!==$rollbackRun
                    || ($job['state'] ?? null)!=='running' || $job['actor']!==(int)$actor['id']
                    || ($job['items'][$id] ?? null)!==$old['operation']) {
                    throw new RuntimeException('Нет действующей очереди отката по этому счёту.',409);
                }
            }
            if (($rollback && !self::canRollback($old,$rollbackMode))
                || (!$rollback && in_array($old['state'],['saved','onec_only','rolled_back'],true))) {
                return ['message'=>'Строка уже обработана.'];
            }
            if (!$rollback && !empty($old['rollback_started'])) throw new RuntimeException('Сначала завершите откат УПД.',409);
            if ($batchStep && !$rollback && $old['state']==='error') {
                return ['message'=>$old['error'],'failed'=>true];
            }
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
                if ($rollbackRun!==null) $intent['rollback_run']=$rollbackRun;
                unset($intent['error']);
                $persist($intent);
                if (!$rollback) {
                    $check=UpdOnecCheck::load($db,$month)[$id] ?? [];
                    $proof=self::eligible($db,$invoice,$check,$month);
                    if (Importer::canonicalJson($proof)!==Importer::canonicalJson($intent['basis'])) {
                        if (!isset($intent['case']) && !isset($proof['reason'])
                            && !array_intersect_key($intent['basis'],['billed_amount'=>true,'received_amount'=>true,'erp_amount'=>true])
                            && !array_intersect_key($proof,['billed_amount'=>true,'received_amount'=>true,'erp_amount'=>true])) {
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
                return ['message'=>$rollback ? 'Счёт снова на сверке.' : ($intent['state']==='onec_only'
                    ? 'УПД создан в 1С. В ЭДО не отправлено. '.$intent['edo_reason']
                    : 'УПД создан и сохранён в черновиках Диадока.')];
            } catch (\Throwable $error) {
                $failed=$intent;
                $retryable=$batchStep && self::temporary($error);
                $failed['state']=$retryable && $willRetry ? 'running' : 'error';
                $failed['error']=self::error($error);
                $persist($failed);
                return ['message'=>$failed['error'],'failed'=>true,'retryable'=>$retryable];
            }
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    private static function reconcileDiadoc(PDO $db,array $entry,int $actor,?YakovlevTestProgress $progress): array
    {
        if (!self::canReconcile($entry)) throw new RuntimeException('Запись о черновике Диадока изменилась.',409);
        [$seller,$buyer]=$entry['case']['boxes'];
        try {
            $edo=YakovlevDiadocApi::closing($entry['month'],static fn(YakovlevDiadocApi $api): array=>
                $api->closingDocumentStatus($seller,$buyer,$entry['draft'],$entry['basis']['amount']),$progress);
            if (self::sent($entry) && $edo['status']==='draft') {
                throw new RuntimeException('Диадок больше не подтверждает ранее найденный исходящий УПД. Требуется сверка.',409);
            }
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            return ['message'=>self::error($error),'failed'=>true];
        }

        if (($entry['edo'] ?? null)!==$edo) {
            self::write($db,array_replace($entry,['edo'=>$edo,'last_actor'=>$actor]),$entry);
        }
        return ['message'=>match ($edo['status']) {
            'signed'=>'УПД подписан контрагентом.',
            'sent'=>'УПД отправлен.',
            default=>'В Диадоке сохранён черновик.',
        }];
    }

    private static function temporary(\Throwable $error): bool
    {
        if ($error instanceof YakovlevOnecHttpError || $error instanceof YakovlevDiadocHttpError) {
            $status=$error instanceof YakovlevOnecHttpError ? (int)$error->details['http'] : $error->getCode();
            return in_array($status,[408,429,502,503,504],true);
        }
        return str_starts_with($error->getMessage(),'ONEC_SANDBOX_NETWORK_')
            || in_array($error->getMessage(),['DIADOC_LOCAL_BUSY','DIADOC_LOCAL_NETWORK','DIADOC_LOCAL_RECEIPT'],true);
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
                'state','sale','upd','operation','stage','number','error','draft','edo','edo_reason','rollback_started']));
            Audit::record('upd.closing','invoice',$intent['invoice_id'],$prior ? $summary($prior) : null,$summary($intent));
        });
    }
}
