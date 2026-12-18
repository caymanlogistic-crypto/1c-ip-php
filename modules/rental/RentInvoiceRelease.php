<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth,DB};
use Modules\Integrations\{Config,OnecMapping,Support,YakovlevDiadocApi,YakovlevSandbox,YakovlevTestProgress};
use PDO;
use RuntimeException;

final class RentInvoiceRelease
{
    public const RESUME = 'invoice.resume-january-release';
    public const ROLLBACK = 'invoice.rollback-january-release';
    private const NS = 'rental_january_invoice_release';
    private const HISTORY = 'rental_january_invoice_release_history';
    private const LOCK = 'january-rent-release';
    private const BATCH = 'rental_january_invoice_release_batch';

    public function __construct(private readonly PDO $db,private readonly ?array $local=null)
    {
        if ($local!==null && (PHP_SAPI!=='cli' || getenv('APP_STAND'))) {
            throw new RuntimeException('Учебный транспорт доступен только в локальном тесте.',403);
        }
    }

    private function settings(): array
    {
        return $this->local['settings'] ?? (YakovlevSandbox::rentInvoiceSettings(JanuaryRentBilling::PERIOD)
            ?:YakovlevSandbox::localRentInvoicePreview(JanuaryRentBilling::PERIOD));
    }

    public function issued(): string
    {
        return $this->local['issued'] ?? date('Y-m-d');
    }

    private function details(array $contract,array $quote): array
    {
        $settings=$this->settings();
        if (!$settings) throw new RuntimeException(JanuaryRentBilling::RELEASE_UNAVAILABLE,409);
        $rule=$settings['contracts'][$contract['id']] ?? [];
        if (isset($settings['bank_account'])) $rule['bank_account']=$settings['bank_account'];
        try {
            foreach (['sample','item','contract'] as $name) OnecMapping::guid($rule[$name] ?? null);
            if (isset($rule['bank_account'])) OnecMapping::guid($rule['bank_account']);
        } catch (\InvalidArgumentException $error) {
            throw new RuntimeException('Для договора не настроен образец счёта аренды в 1С.',409,$error);
        }
        $bindings=InvoiceContractAssignment::contractBindings($this->db);
        if (array_map('intval',$bindings[$rule['contract']] ?? [])!==[(int)$contract['id']]
            || (isset($quote['source']['reference']) && $quote['source']['reference']!==$rule['sample'])
            || ($quote['source']['sample_contract']??null)!==($rule['sample_contract']??null)) {
            throw new RuntimeException('Договор или образец счёта 1С отличается от основания январского расчёта.',409);
        }
        $query=$this->db->prepare('SELECT * FROM parties WHERE id=?');
        $query->execute([$contract['party_id']]);
        $party=$query->fetch();
        if (!$party || $party['blocked']) throw new RuntimeException('Карточка контрагента недоступна.',409);
        $partyRef=InvoiceContractAssignment::partyRef(['party_source'=>$party['source_json']]);
        $individual=(DirectoryDetails::read($this->db,'parties',(int)$party['id'])['party_type'] ?? '')==='person';
        $manual=$individual || ($rule['manual_pdf'] ?? false)===true;
        $identity=['inn'=>trim((string)$party['inn']),'kpp'=>trim((string)$party['kpp']),'edo_id'=>trim((string)$party['edo_id'])];
        if ($individual) $identity['name']=$party['name'];
        elseif (!$manual && $identity['edo_id']!=='') $identity=PartyDeliveryChannel::edoRecipient($party);
        elseif (!preg_match('/\A(?:\d{10}|\d{12})\z/D',$identity['inn'])
            || ($identity['kpp']==='' ? strlen($identity['inn'])!==12 : !preg_match('/\A\d{9}\z/D',$identity['kpp']))) {
            throw new RuntimeException('Не подтверждены ИНН и КПП покупателя.',409);
        }
        $delivery=InvoiceDeliveryPreference::read($this->db,$party);
        if (!$partyRef) throw new RuntimeException('У контрагента отсутствует связь с 1С.',409);
        if (!$manual && $delivery['mode']!=='' && (!in_array($delivery['mode'],['edo','both'],true)
            || strcasecmp($delivery['edo'],$identity['edo_id'])!==0)) {
            throw new RuntimeException('Настройка доставки счетов указывает другой канал или другого получателя.',409);
        }
        $coverage=$quote['billing']['coverage'];
        $first=$coverage[0] ?? [];
        if (!$first || array_filter($coverage,static fn(array $line): bool =>
            $line['start_date']!==$first['start_date'] || $line['end_date']!==$first['end_date'])) {
            throw new RuntimeException('У помещений договора разные интервалы январского начисления.',409);
        }
        $payee=Billing::invoicePayee($this->db);
        $invoice=['contract_id'=>(int)$contract['id'],'number'=>'ERP','kind'=>'Аренда','period'=>JanuaryRentBilling::PERIOD,
            'issued'=>$quote['issued'],'due'=>$quote['due'],'amount'=>$quote['amount'],'vat'=>$quote['vat_rate'],'purpose'=>$quote['purpose'],
            'payer_snapshot'=>Importer::json(array_intersect_key($party,array_flip(['name','inn','kpp','legal_address','address']))),
            'payee_snapshot'=>Importer::json($payee)];
        $print=InvoiceDocument::data($this->db,$invoice);
        if ($print['missing']) throw new RuntimeException('Для PDF счёта отсутствуют '.implode(', ',$print['missing']).'.',409);
        $coverage=['start_date'=>$first['start_date'],'end_date'=>$first['end_date']];
        return compact('rule','partyRef','identity','invoice','print','coverage')
            +($manual ? ['manual_pdf'=>true,'individual'=>$individual] : [])
            +['profile'=>$settings['profile'] ?? '','contract_number'=>$contract['number'],'contract_date'=>$contract['document_date']];
    }

    public function question(array $row): ?string
    {
        try {
            self::requireOperator();
            $this->details($row['contract'],$row['documents'][0]['quote']);
            return null;
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException || !in_array($error->getCode(),[403,409,422],true)) throw $error;
            return $error->getMessage();
        }
    }

    public function manualPdf(array $row): bool
    {
        return !empty($this->details($row['contract'],$row['documents'][0]['quote'])['manual_pdf']);
    }

    private static function requireOperator(): array
    {
        RegularInvoice::requireAccess(2);
        return Auth::user();
    }

    public function reserve(array $row): int
    {
        self::requireOperator();
        if ($this->local===null && getenv('APP_JANUARY_LOCAL_PREVIEW')==='1' && !getenv('APP_STAND')) {
            throw new RuntimeException('Локальная копия доступна для просмотра расчёта.',409);
        }
        if (!$this->db->inTransaction()) throw new RuntimeException('Резервирование счёта требует транзакции.',409);
        $contract=$row['contract'];
        $id=(int)$contract['id'];
        $quote=$row['documents'][0]['quote'];
        $details=$this->details($contract,$quote);
        $job=['key'=>Support::uuid(),'state'=>'queued','quote'=>$quote,'version'=>(int)$contract['version'],
            'epoch'=>$this->epoch(),'basis'=>self::fingerprint($details)];
        $previous=$this->job($id,true);
        if ($previous) {
            if ($previous['state']!=='rolled_back') throw new RuntimeException('По договору уже есть операция выпуска.',409);
            $this->db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
                ->execute([self::HISTORY,$previous['key'],Importer::json($previous)]);
            $this->store($id,$job);
            return $id;
        }
        $this->db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
            ->execute([self::NS,(string)$id,Importer::json($job)]);
        return $id;
    }

    public static function jobs(PDO $db): array
    {
        $q=$db->prepare('SELECT source_key,fact_json FROM rental_facts WHERE namespace=? AND operative=1');
        $q->execute([self::NS]);
        return array_map(Importer::decodeExact(...),$q->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function job(int $id,bool $lock=false): ?array
    {
        $q=$this->db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? AND operative=1'
            .($lock?' FOR UPDATE':''));
        $q->execute([self::NS,(string)$id]);
        $data=$q->fetchColumn();
        return $data===false ? null : Importer::decodeExact($data);
    }

    public static function selection(array $contracts,string $mode,int $party=0): array
    {
        if ($mode==='mass') return $contracts;
        if (!in_array($mode,['one','five'],true)) throw new RuntimeException('Выберите способ выпуска счетов.',422);
        $parties=$mode==='one' ? [$party] : array_slice(array_unique(array_map(
            static fn(array $contract): int=>(int)$contract['party_id'],$contracts)),0,5);
        if ($mode==='five' && count($parties)!==5) return [];
        return array_filter($contracts,static fn(array $contract): bool=>in_array((int)$contract['party_id'],$parties,true));
    }

    public static function busy(PDO $db): bool
    {
        $q=$db->prepare('SELECT IS_USED_LOCK(?)');
        $q->execute([self::LOCK]);
        if ($q->fetchColumn()!==null) return true;
        $batch=self::batch($db);
        return getenv('APP_STAND')==='ui' && ($batch['state'] ?? '')==='starting'
            && (int)(microtime(true)*1000)-$batch['requested_ms']<20000;
    }

    public static function batch(PDO $db): array
    {
        return UpdEvidence::fact($db,self::BATCH,JanuaryRentBilling::PERIOD);
    }

    public static function progress(PDO $db,array $batch,array $jobs,bool $busy): ?array
    {
        if (empty($batch['targets'])) return null;
        $events=[]; $done=0; $failed=0; $running=0; $last=0; $current=null;
        $numbers=$db->query('SELECT id,number FROM contracts')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($batch['order'] ?? array_keys($batch['targets']) as $id) {
            $key=$batch['targets'][$id];
            $job=$jobs[$id] ?? [];
            $progress=$job['progress'] ?? [];
            if (($job['key'] ?? '')!==$key || ($progress['batch'] ?? '')!==$batch['key']) continue;
            $offset=max(0,$progress['started_at']-$batch['requested_ms']);
            foreach ($progress['events'] ?? [] as $event) {
                $event['elapsedMs']=$offset+($event['elapsedMs'] ?? 0);
                $last=max($last,$event['elapsedMs']);
                if (isset($event['label'])) $event['label']='Договор № '.($numbers[$id]??$id).' · '.$event['label'];
                $events[]=$event;
                if ($event['type']==='step') $current=$event['label'];
            }
            if (isset($progress['finished_at'])) {
                $done++;
                if (!self::complete($job)) $failed++;
                $events[]=['type'=>'note','label'=>'Договор № '.($numbers[$id]??$id),
                    'result'=>self::status($job).' '.($job['question']??''),'failed'=>!self::complete($job)];
            } else $running++;
        }
        $total=count($batch['targets']);
        $failure=(!$busy && $done!==$total) || $failed>0;
        $message=$busy ? ($current ? 'Текущий шаг — '.$current : 'Ожидаем начала обработки…')
            : ($failure?'Есть незавершённые договоры. Смотрите состояние в списке.':(!empty($batch['rollback'])?'Откат завершён.':'Выпуск завершён.'));
        return ['batch'=>$batch['key'],'title'=>!empty($batch['rollback'])?'Откат счетов за январь':'Выпуск счетов за январь',
            'events'=>$events,'summary'=>'Обработано '.$done.' из '.$total.($failed?' · ошибок '.$failed:'')
                .' · в работе '.$running.' · в очереди '.max(0,$total-$done-$running),
            'elapsedMs'=>max($last,($busy?(int)(microtime(true)*1000):($batch['finished_ms']??$batch['requested_ms']))-$batch['requested_ms']),
            'running'=>$busy,'failed'=>$failure,'attention'=>false,'message'=>$message];
    }

    private static function writeBatch(PDO $db,array $batch): void
    {
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')
            ->execute([self::BATCH,JanuaryRentBilling::PERIOD,Importer::json($batch)]);
    }

    public static function rolledBackReferences(PDO $db): array
    {
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace IN (?,?) AND operative=1');
        $q->execute([self::NS,self::HISTORY]);
        $refs=[];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $job=Importer::decodeExact($raw);
            if ($job['state']==='rolled_back' && !empty($job['rollback_verified'])) $refs[$job['key']]=true;
        }
        return $refs;
    }

    public static function rollbackOptions(array $jobs): array
    {
        return array_filter($jobs,static fn(array $job): bool=>!in_array($job['state'],['sent','rolled_back'],true)
            && empty($job['rollback']));
    }

    public static function reserveRollback(PDO $db,array $actor,array $input): array
    {
        self::requireOperator();
        if (self::busy($db)) throw new RuntimeException('Выпуск или откат уже выполняется.',409);
        $ids=$input['contract_ids'] ?? [];
        if (!is_array($ids) || !$ids || count($ids)>250 || ($input['confirmed'] ?? '')!=='1') {
            throw new RuntimeException('Выберите счета для отката.',422);
        }
        $release=new self($db);
        $targets=[];
        foreach ($ids as $value) {
            if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value<1) throw new RuntimeException('Неверный договор.',422);
            $id=(int)$value;
            if (isset($targets[$id])) continue;
            RegularInvoice::contract($id);
            $job=$release->job($id,true);
            if (!$job || !self::rollbackOptions([$job]) || $job['epoch']!==$release->epoch()) {
                throw new RuntimeException('Откат этой операции недоступен.',409);
            }
            $release->assertRollbackInvoice($id,$job);
            $job['rollback']=['requested_at'=>date(DATE_ATOM),'actor'=>(int)$actor['id']];
            unset($job['question']);
            $release->store($id,$job);
            $targets[$id]=$id;
        }
        return self::commandResult(array_values($targets),$actor,$input['command_key'] ?? '',true);
    }

    public static function assertNotRollingBack(PDO $db,array $invoice): void
    {
        if (($invoice['period'] ?? '')!==JanuaryRentBilling::PERIOD) return;
        $job=(new self($db))->job((int)$invoice['contract_id']);
        if (!empty($job['rollback']) && (int)($job['invoice_id'] ?? 0)===(int)$invoice['id']) {
            throw new RuntimeException('По счёту выполняется откат.',409);
        }
    }

    private function assertRollbackInvoice(int $id,array $job): ?array
    {
        if (!isset($job['invoice_id'])) return null;
        $invoice=Service::get($this->db,'invoices',(int)$job['invoice_id']);
        $source=Importer::decodeExact($invoice['source_json']);
        $paid=$this->db->prepare('SELECT COUNT(*) FROM payment_allocations WHERE invoice_id=?');
        $paid->execute([$invoice['id']]);
        $delivery=$this->db->prepare("SELECT COUNT(*) FROM rental_delivery_intents WHERE entity_type='invoice' AND entity_id=?
            AND status IN ('prepared','claimed','unknown','accepted','manual')");
        $delivery->execute([$invoice['id']]);
        if ((int)$invoice['contract_id']!==$id || $invoice['status']!=='active' || $invoice['sent']
            || bccomp((string)$invoice['paid'],'0',2)!==0 || (int)$paid->fetchColumn()!==0
            || (int)$delivery->fetchColumn()!==0 || !empty(InvoiceDelivery::presentation($this->db,(int)$invoice['id'])['handed'])
            || UpdClosing::hasReservedInvoice($this->db,JanuaryRentBilling::PERIOD,(int)$invoice['id'])
            || ($source['Ref_Key'] ?? null)!==$job['key'] || $invoice['number']!==$job['onec']['number']
            || $invoice['issued']!==$job['quote']['issued'] || $invoice['due']!==$job['quote']['due']
            || bccomp($invoice['amount'],$job['quote']['amount'],2)!==0) {
            throw new RuntimeException('Счёт изменён, оплачен, отправлен или по нему начато оформление УПД. Откат недоступен.',409);
        }
        return $invoice;
    }

    private function rollback(int $id,array &$job,array $actor,YakovlevTestProgress $progress): void
    {
        $this->assertRollbackInvoice($id,$job);
        if ($job['state']!=='queued') {
            if ($job['state']==='drafting' && empty($job['draft'])) {
                throw new RuntimeException('Исход сохранения черновика в Диадоке не подтверждён. Требуется сверка.',409);
            }
            [, $details]=$this->current($id,$job);
            $onec=$this->local['onec'] ?? static fn(int $id,string $key,int $actor,bool $rollback): RentInvoiceOnec=>
                new RentInvoiceOnec(YakovlevSandbox::configuredRentInvoice(JanuaryRentBilling::PERIOD,$id,$key,$actor,$rollback));
            $transport=$onec($id,$job['key'],(int)$actor['id'],true);
            $transport->reportProgress($progress);
            $body=$transport->body(['key'=>$job['key'],'party_ref'=>$details['partyRef']]+$details,
                $details['invoice'],$details['print'],$details['rule']);
            $transport->rollbackSource($body,$job['onec'] ?? null);
            if (!empty($job['draft'])) {
                $diadoc=$this->local['diadoc'] ?? YakovlevDiadocApi::januaryRentDrafts(...);
                $files=[['path'=>Config::store()->verifiedPath($job['pdf']),'sha256'=>basename($job['pdf']),
                    'filename'=>$job['filename'],'need_recipient_signature'=>false]];
                $diadoc(static fn(YakovlevDiadocApi $api)=>$api->rollbackRentalDraft($job['draft'],$files),$progress);
                $progress->note('Черновик Диадока','Черновик удалён.');
            }
            $transport->rollback($body,$job['onec'] ?? null);
            $progress->note('Счёт в 1С','Счёт отсутствует.');
        }
        $job=DB::transaction(function(PDO $db) use ($id,$job,$actor): array {
            $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE')->fetchColumn();
            $invoice=$this->assertRollbackInvoice($id,$job);
            if ($invoice) {
                FinanceService::remember($db,$invoice,(int)$actor['id']);
                RegularInvoice::retireJanuaryResult($db,$id,(int)$invoice['id'],$job['key']);
                $db->prepare("UPDATE invoices SET status='revoked',coverage_key=?,version=version+1 WHERE id=?")
                    ->execute(['rolled-back:'.$job['key'],$invoice['id']]);
                Service::event($db,$actor,self::ROLLBACK,'Откат счёта '.$invoice['number'].' подтверждён в 1С и Диадоке.',$id,
                    ['invoice_id'=>(int)$invoice['id']]);
            }
            $job['rollback_verified']=date(DATE_ATOM);
            $job['state']='rolled_back';
            unset($job['rollback'],$job['question']);
            $this->store($id,$job);
            return $job;
        });
        $progress->note('ERP','Откат завершён.');
    }

    public static function resume(PDO $db,array $actor,array $input): array
    {
        self::requireOperator();
        if (self::busy($db)) throw new RuntimeException('Выпуск или откат уже выполняется.',409);
        $requested=$input['contract_ids'] ?? [$input['contract_id'] ?? 0];
        if (!is_array($requested) || !$requested) throw new RuntimeException('Выберите операции выпуска.',422);
        $release=new self($db);
        $ids=[];
        foreach ($requested as $value) {
            if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value<1) {
                throw new RuntimeException('Операция по договору недоступна.',409);
            }
            $id=(int)$value;
            RegularInvoice::contract($id);
            $job=$release->job($id);
            if (!$job || $job['epoch']!==$release->epoch()) throw new RuntimeException('Операция по договору недоступна.',409);
            if (!self::complete($job)) $ids[$id]=$id;
        }
        $rollback=$ids && !array_filter($ids,static fn(int $id): bool=>empty($release->job($id)['rollback']));
        return self::commandResult(array_values($ids),$actor,$input['command_key'] ?? '',(bool)$rollback);
    }

    public static function commandResult(array $ids,array $actor,string $command='',bool $rollback=false): array
    {
        $db=DB::pdo();
        $release=new self($db);
        $ids=array_values(array_unique(array_map('intval',$ids)));
        $ordered=array_column(InvoiceBatch::contracts($db,true),'id');
        $ids=array_values(array_unique([...array_intersect($ordered,$ids),...$ids]));
        $keys=[];
        foreach ($ids as $id) $keys[$id]=$release->job($id)['key'];
        if ($ids && preg_match('/\A[a-zA-Z0-9-]{16,100}\z/D',$command)) {
            self::writeBatch($db,['key'=>$command,'targets'=>$keys,'order'=>$ids,'state'=>'starting','rollback'=>$rollback,
                'requested_ms'=>(int)(microtime(true)*1000)]);
        }
        return ['release_contracts'=>$ids,'release_actor'=>(int)$actor['id'],'auth_version'=>(int)$actor['auth_version'],
            'release_keys'=>$keys,'message'=>'','invoice_ids'=>[]];
    }

    public static function launch(string $command): void
    {
        if (!preg_match('/\A[a-zA-Z0-9-]{16,100}\z/D',$command) || getenv('APP_STAND')!=='ui') return;
        $php=PHP_BINDIR.'/php';
        $script=APP_ROOT.'/bin/january-rent-release.php';
        if (!is_executable($php) || !is_readable($script) || !function_exists('proc_open')) {
            throw new RuntimeException('Операция сохранена в очереди. Нажмите «Продолжить выпуск».',409);
        }
        $process=proc_open(['/bin/sh','-c','"$@" </dev/null >/dev/null 2>&1 &','january-rent',$php,$script,$command],[],$pipes,APP_ROOT);
        if (!is_resource($process) || proc_close($process)!==0) {
            throw new RuntimeException('Операция сохранена в очереди. Нажмите «Продолжить выпуск».',409);
        }
    }

    public static function work(string $command,?self $training=null): void
    {
        if ($training!==null && (getenv('APP_STAND') || $training->local===null)) throw new RuntimeException('Учебный транспорт недоступен.',403);
        $db=DB::pdo();
        $q=$db->prepare('SELECT result_json FROM rental_commands WHERE command_key=? AND action IN (?,?,?)');
        $q->execute([$command,InvoiceBatch::SAVE,self::RESUME,self::ROLLBACK]);
        $result=Importer::decodeExact($q->fetchColumn() ?: '{}');
        if (empty($result['release_keys'])) return;
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([self::LOCK]);
        if (!(int)$lock->fetchColumn()) return;
        $_SESSION=['user_id'=>$result['release_actor'],'auth_version'=>$result['auth_version']];
        try {
            $batch=self::batch($db);
            if (($batch['key'] ?? '')!==$command || ($batch['state'] ?? '')!=='starting') return;
            $batch['state']='running';
            self::writeBatch($db,$batch);
            $release=$training ?? new self($db);
            foreach ($result['release_contracts'] ?? array_keys($result['release_keys']) as $id) {
                $release->run((int)$id,$command,$result['release_keys'][$id]);
            }
            $batch['state']='finished';
            $batch['finished_ms']=(int)(microtime(true)*1000);
            self::writeBatch($db,$batch);
        } finally {
            unset($_SESSION);
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK]);
        }
    }

    public function run(int $id,?string $batch=null,?string $expectedKey=null): ?array
    {
        $actor=self::requireOperator();
        if ($this->db->inTransaction()) throw new RuntimeException('Внешний выпуск требует зафиксированной очереди.',409);
        $key='january-rent:'.$id;
        $lock=$this->db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$key]);
        if (!(int)$lock->fetchColumn()) return $this->job($id);
        try {
            $job=DB::transaction(fn()=> $this->job($id,true));
            if (!$job || ($expectedKey!==null && $job['key']!==$expectedKey) || self::complete($job)) return $job;
            $job['progress']=['batch'=>$batch ?? $job['key'],'started_at'=>(int)(microtime(true)*1000),'events'=>[]];
            $this->store($id,$job);
            $progress=YakovlevTestProgress::recording(function(array $event) use ($id,&$job): void {
                if ($event['type']==='heartbeat') return;
                $job['progress']['events'][]=$event;
                $this->store($id,$job);
            });
            try {
                if (!empty($job['rollback'])) $this->rollback($id,$job,$actor,$progress);
                else $this->process($id,$job,$actor,$progress);
                unset($job['question']);
            } catch (\Throwable $error) {
                if ($this->local===null) {
                    $job['question']=VariableExpenseIssue::error($error);
                } elseif ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) {
                    $job['question']='Проверьте результат последнего шага через «Продолжить выпуск».';
                } else {
                    $job['question']=$error->getMessage();
                }
            }
            $job['progress']['finished_at']=(int)(microtime(true)*1000);
            $this->store($id,$job);
            return $job;
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }

    private function current(int $id,array $job): array
    {
        if ($job['epoch']!==$this->epoch()) throw new RuntimeException('Рабочие данные были восстановлены после запуска операции.',409);
        $contract=RegularInvoice::contract($id);
        if (empty($job['rollback']) && in_array($job['state'],['queued','creating','posting'],true)
            && JanuaryRentBilling::endedBeforeJanuary($contract))
            throw new RuntimeException('Договор расторгнут до января.',409);
        if (empty($job['rollback']) && in_array($job['state'],['queued','creating','posting'],true)
            && self::fingerprint(JanuaryRentBilling::adjustment($this->db,$contract,JanuaryRentBilling::PERIOD)['evidence']??[])
                !==self::fingerprint($job['quote']['january_adjustment']??[]))
            throw new RuntimeException('Условия январского начисления изменились после запуска.',409);
        $details=$this->details($contract,$job['quote']);
        if ((int)$contract['version']!==$job['version'] || $job['basis']!==self::fingerprint($details)) {
            throw new RuntimeException('Договор, реквизиты или получатель изменились после запуска.',409);
        }
        return [$contract,$details];
    }

    private function process(int $id,array &$job,array $actor,YakovlevTestProgress $progress): void
    {
        [$contract,$details]=$this->current($id,$job);
        $onec=$this->local['onec'] ?? static fn(int $id,string $key,int $actor): RentInvoiceOnec=>
            new RentInvoiceOnec(YakovlevSandbox::configuredRentInvoice(JanuaryRentBilling::PERIOD,$id,$key,$actor));
        $diadoc=$this->local['diadoc'] ?? YakovlevDiadocApi::januaryRentDrafts(...);
        $transport=$onec($id,$job['key'],(int)$actor['id']);
        $transport->reportProgress($progress);
        $body=$transport->body(['key'=>$job['key'],'party_ref'=>$details['partyRef']]+$details,
            $details['invoice'],$details['print'],$details['rule']);
        $saveState=function(string $state) use ($id,&$job): void {
            $job['state']=$state;
            $this->store($id,$job);
        };
        if ($job['state']==='queued') {
            $history=InvoiceBatch::archiveHistory($this->db,[$contract])[$id] ?? [];
            $quote=JanuaryRentBilling::quote($this->db,$contract,$job['quote']['issued'],$history,
                LeasePaymentTerms::facts($this->db,$id));
            if (self::fingerprint($quote)!==self::fingerprint($job['quote'])
                || $quote['issued']!==$this->issued()) {
                throw new RuntimeException('Дата или расчёт счёта изменились после запуска.',409);
            }
            if (!empty($details['manual_pdf'])) {
                $job['manual_pdf']=true;
            } else {
                $exchange=$diadoc(static fn(YakovlevDiadocApi $api): array=>
                    $api->rentalInvoiceExchange($details['identity']),$progress);
                $job['manual_pdf']=$exchange['recipient']===null;
                $job['recipient']=$exchange['recipient'];
                $job['edo_identity']=$exchange['identity'];
            }
            $this->store($id,$job);
        }
        $checkCurrent = function() use ($contract,$id,&$job): void {
            $this->current($id,$job);
            $check=$this->local['assert_available'] ?? FixedRentInvoiceHistory::assertCurrent(...);
            $check($this->db,$contract,[JanuaryRentBilling::PERIOD],$job['key']);
            if (RegularInvoice::existing($this->db,$id,JanuaryRentBilling::PERIOD)) {
                throw new RuntimeException('Счёт за январь уже появился в ERP.',409);
            }
        };
        $verified=$transport->invoice($body,$job['state'],static function() use ($checkCurrent,$saveState): void {
            $checkCurrent();
            $saveState('creating');
        },static function() use ($checkCurrent,$saveState): void {
            $checkCurrent();
            $saveState('posting');
        });
        if (isset($job['onec']) && $job['onec']['number']!==$verified['number']) {
            throw new RuntimeException('Номер проведённого счёта изменился в 1С.',409);
        }
        if (!isset($job['invoice_id'])) {
            $job['onec']=$verified;
            $progress->measure('Сохранение проведённого счёта в ERP',function() use ($id,&$job,$actor): void {
                $this->recordInvoice($id,$job,$actor);
            });
            $progress->note('Счёт в ERP','Сохранён номер '.$verified['number']);
        }
        $invoice=Service::get($this->db,'invoices',$job['invoice_id']);
        $source=Importer::decodeExact($invoice['source_json']);
        if ($invoice['status']==='revoked' || $invoice['number']!==$verified['number'] || $invoice['due']!==$job['quote']['due']
            || $invoice['issued']!==$job['quote']['issued'] || bccomp($invoice['amount'],$job['quote']['amount'],2)!==0
            || ($source['Ref_Key'] ?? null)!==$job['key']) {
            throw new RuntimeException('Карточка проведённого счёта в ERP была изменена.',409);
        }
        if (!isset($job['pdf'])) {
            $html=VariableExpensePrint::html($this->db,$invoice,rentDescription:$body['Товары'][0]['Содержание']);
            $job['pdf']=$progress->measure('Формирование PDF счёта',fn()=>Config::store()->put('rent-invoice-pdf',Documents::renderPdf($html)));
            $job['filename']=InvoiceDocument::filename($invoice);
            $this->store($id,$job);
            $progress->note('PDF счёта','Сформирован и сохранён.');
        }
        if (!empty($job['manual_pdf'])) {
            $saveState('manual_pdf');
            return;
        }
        $files=[['path'=>Config::store()->verifiedPath($job['pdf']),'sha256'=>basename($job['pdf']),
            'filename'=>$job['filename'],'need_recipient_signature'=>false]];
        $diadoc(function(YakovlevDiadocApi $api) use ($id,&$job,$details,$files,$saveState): void {
            if (isset($job['draft'])) {
                $outgoing=$api->rentalDraftStatus($job['draft'],$files);
                $saveState($outgoing===null ? 'draft' : 'sent');
                return;
            }
            $this->current($id,$job);
            $job['draft']=$api->createRentalDraft($job['key'],$job['edo_identity'] ?? $details['identity'],$files,
                static fn()=>$saveState('drafting'),function(array $receipt) use ($id,&$job): void {
                    $job['draft']=$receipt;
                    $this->store($id,$job);
                },$job['recipient']);
            $saveState('draft');
        },$progress);
    }

    private function recordInvoice(int $id,array &$job,array $actor): void
    {
        $job=DB::transaction(function(PDO $db) use ($id,$job,$actor): array {
            $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE')->fetchColumn();
            [$contract]=$this->current($id,$job);
            $existing=RegularInvoice::existing($db,$id,JanuaryRentBilling::PERIOD);
            if ($existing) {
                throw new RuntimeException('В ERP уже появился счёт за январь. Сверьте его с проведённым счётом 1С.',409);
            }
            $quote=$job['quote']+['verified_onec'=>['number'=>$job['onec']['number'],'reference'=>$job['key']]];
            $job['invoice_id']=RegularInvoice::issue($db,$actor,$contract,$quote,[JanuaryRentBilling::PERIOD],$job['key']);
            $job['state']='invoice';
            $this->store($id,$job);
            return $job;
        });
    }

    private function store(int $id,array $job): void
    {
        $this->db->prepare('UPDATE rental_facts SET fact_json=? WHERE namespace=? AND source_key=? AND operative=1')
            ->execute([Importer::json($job),self::NS,(string)$id]);
    }

    private function epoch(): string
    {
        return (string)$this->db->query('SELECT epoch FROM rental_runtime_context WHERE id=1')->fetchColumn();
    }

    private static function fingerprint(array $value): string
    {
        return hash('sha256',Importer::canonicalJson($value));
    }

    public static function status(array $job): string
    {
        if (!empty($job['rollback'])) return 'Откат счёта.';
        return match($job['state']) {
            'queued'=>'Ожидает выпуска в 1С.',
            'creating'=>'Создание или сверка счёта в 1С.',
            'posting'=>'Проведение или сверка проведения в 1С.',
            'invoice'=>'Счёт проведён в 1С. Готовится PDF.',
            'drafting'=>'Создание или сверка черновика Диадока.',
            'draft'=>'PDF сохранён в черновиках Диадока.',
            'manual_pdf'=>'Счёт проведён в 1С. PDF для ручной передачи.',
            'sent'=>'Диадок подтвердил исходящий документ.',
            'rolled_back'=>'Откат завершён.',
        };
    }

    public static function complete(array $job): bool
    {
        return empty($job['rollback']) && in_array($job['state'],['draft','sent','manual_pdf','rolled_back'],true);
    }

    public static function releasedInvoicePdf(PDO $db,array $invoice): ?array
    {
        if ($invoice['period']!==JanuaryRentBilling::PERIOD) return null;
        $job=(new self($db))->job((int)$invoice['contract_id']);
        if (!in_array($job['state'] ?? '',['draft','manual_pdf','sent'],true) || (int)$job['invoice_id']!==(int)$invoice['id']) return null;
        if ($job['onec']['number']!==$invoice['number'] || $invoice['status']==='revoked'
            || $invoice['issued']!==$job['quote']['issued'] || $invoice['due']!==$job['quote']['due']
            || bccomp($invoice['amount'],$job['quote']['amount'],2)!==0) {
            throw new RuntimeException('Карточка проведённого счёта была изменена.',409);
        }
        $path=Config::store()->verifiedPath($job['pdf']);
        $bytes=file_get_contents($path);
        if ($bytes===false || !str_starts_with($bytes,'%PDF-')) {
            throw new RuntimeException('Сохранённый PDF счёта недоступен.',409);
        }
        return ['bytes'=>$bytes,'filename'=>$job['filename']];
    }
}
