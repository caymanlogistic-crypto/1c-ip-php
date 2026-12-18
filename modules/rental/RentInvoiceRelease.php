<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth,DB,SafeErrors};
use Modules\Integrations\{Config,OnecMapping,Support,YakovlevDiadocApi,YakovlevSandbox};
use PDO;
use RuntimeException;

final class RentInvoiceRelease
{
    public const RESUME = 'invoice.resume-january-release';
    private const NS = 'rental_january_invoice_release';

    public function __construct(private readonly PDO $db,private readonly ?array $local=null)
    {
        if ($local!==null && (PHP_SAPI!=='cli' || getenv('APP_STAND'))) {
            throw new RuntimeException('Учебный транспорт доступен только в локальном тесте.',403);
        }
    }

    private function settings(): array
    {
        return $this->local['settings'] ?? YakovlevSandbox::rentInvoiceSettings(JanuaryRentBilling::PERIOD);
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
            || (isset($quote['source']['reference']) && $quote['source']['reference']!==$rule['sample'])) {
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
        if (!$this->db->inTransaction()) throw new RuntimeException('Резервирование счёта требует транзакции.',409);
        $contract=$row['contract'];
        $id=(int)$contract['id'];
        $quote=$row['documents'][0]['quote'];
        $details=$this->details($contract,$quote);
        $job=['key'=>Support::uuid(),'state'=>'queued','quote'=>$quote,'version'=>(int)$contract['version'],
            'epoch'=>$this->epoch(),'basis'=>self::fingerprint($details)];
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

    public function job(int $id): ?array
    {
        $q=$this->db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? AND operative=1');
        $q->execute([self::NS,(string)$id]);
        $data=$q->fetchColumn();
        return $data===false ? null : Importer::decodeExact($data);
    }

    public static function resume(PDO $db,array $actor,array $input): array
    {
        self::requireOperator();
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
        return self::commandResult(array_values($ids),$actor);
    }

    public static function commandResult(array $ids,array $actor): array
    {
        return ['release_contracts'=>$ids,'release_actor'=>(int)$actor['id'],'auth_version'=>(int)$actor['auth_version'],
            'message'=>'','invoice_ids'=>[]];
    }

    public static function launch(string $command): void
    {
        if (!preg_match('/\A[a-zA-Z0-9-]{16,100}\z/D',$command) || getenv('APP_STAND')!=='ui') return;
        $php=PHP_BINDIR.'/php';
        $script=APP_ROOT.'/bin/january-rent-release.php';
        if (!is_executable($php) || !is_readable($script) || !function_exists('proc_open')) {
            throw new RuntimeException('Выпуск сохранён в очереди. Повторите запуск из строки договора.',409);
        }
        $process=proc_open(['/bin/sh','-c','"$@" </dev/null >/dev/null 2>&1 &','january-rent',$php,$script,$command],[],$pipes,APP_ROOT);
        if (!is_resource($process) || proc_close($process)!==0) {
            throw new RuntimeException('Выпуск сохранён в очереди. Повторите запуск из строки договора.',409);
        }
    }

    public static function work(string $command): void
    {
        $db=DB::pdo();
        $q=$db->prepare('SELECT result_json FROM rental_commands WHERE command_key=? AND action IN (?,?)');
        $q->execute([$command,InvoiceBatch::SAVE,self::RESUME]);
        $result=Importer::decodeExact($q->fetchColumn() ?: '{}');
        if (empty($result['release_contracts'])) return;
        $_SESSION=['user_id'=>$result['release_actor'],'auth_version'=>$result['auth_version']];
        try {
            $release=new self($db);
            foreach ($result['release_contracts'] as $id) $release->run((int)$id);
        } finally {
            unset($_SESSION);
        }
    }

    public function run(int $id): ?array
    {
        $actor=self::requireOperator();
        if ($this->db->inTransaction()) throw new RuntimeException('Внешний выпуск требует зафиксированной очереди.',409);
        $key='january-rent:'.$id;
        $lock=$this->db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$key]);
        if (!(int)$lock->fetchColumn()) return $this->job($id);
        try {
            $job=$this->job($id);
            if (!$job || self::complete($job)) return $job;
            try {
                $this->process($id,$job,$actor);
                unset($job['question']);
            } catch (\Throwable $error) {
                if ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) {
                    if ($this->local===null) SafeErrors::record($error);
                    $job['question']='Проверьте результат последнего шага через «Продолжить выпуск».';
                } else {
                    $job['question']=$error->getMessage();
                }
            }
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
        $details=$this->details($contract,$job['quote']);
        if ((int)$contract['version']!==$job['version'] || $job['basis']!==self::fingerprint($details)) {
            throw new RuntimeException('Договор, реквизиты или получатель изменились после запуска.',409);
        }
        return [$contract,$details];
    }

    private function process(int $id,array &$job,array $actor): void
    {
        [$contract,$details]=$this->current($id,$job);
        $onec=$this->local['onec'] ?? static fn(int $id,string $key,int $actor): RentInvoiceOnec=>
            new RentInvoiceOnec(YakovlevSandbox::configuredRentInvoice(JanuaryRentBilling::PERIOD,$id,$key,$actor));
        $diadoc=$this->local['diadoc'] ?? YakovlevDiadocApi::januaryRentDrafts(...);
        $transport=$onec($id,$job['key'],(int)$actor['id']);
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
                    $api->rentalInvoiceExchange($details['identity']));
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
            $this->recordInvoice($id,$job,$actor);
        }
        $invoice=Service::get($this->db,'invoices',$job['invoice_id']);
        $source=Importer::decodeExact($invoice['source_json']);
        if ($invoice['status']==='revoked' || $invoice['number']!==$verified['number'] || $invoice['due']!==$job['quote']['due']
            || $invoice['issued']!==$job['quote']['issued'] || bccomp($invoice['amount'],$job['quote']['amount'],2)!==0
            || ($source['Ref_Key'] ?? null)!==$job['key']) {
            throw new RuntimeException('Карточка проведённого счёта в ERP была изменена.',409);
        }
        if (!isset($job['pdf'])) {
            $html=InvoiceDocument::html($this->db,$invoice,$body['Товары'][0]['Содержание']);
            $job['pdf']=Config::store()->put('rent-invoice-pdf',Documents::renderPdf($html));
            $job['filename']=InvoiceDocument::filename($invoice);
            $this->store($id,$job);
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
        });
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
        return match($job['state']) {
            'queued'=>'Ожидает выпуска в 1С.',
            'creating'=>'Создание или сверка счёта в 1С.',
            'posting'=>'Проведение или сверка проведения в 1С.',
            'invoice'=>'Счёт проведён в 1С. Готовится PDF.',
            'drafting'=>'Создание или сверка черновика Диадока.',
            'draft'=>'PDF сохранён в черновиках Диадока.',
            'manual_pdf'=>'Счёт проведён в 1С. PDF для ручной передачи.',
            'sent'=>'Диадок подтвердил исходящий документ.',
        };
    }

    public static function complete(array $job): bool
    {
        return in_array($job['state'],['draft','sent','manual_pdf'],true);
    }

    public static function manualInvoicePdf(PDO $db,array $invoice): ?array
    {
        if ($invoice['period']!==JanuaryRentBilling::PERIOD) return null;
        $job=(new self($db))->job((int)$invoice['contract_id']);
        if (($job['state'] ?? '')!=='manual_pdf' || (int)$job['invoice_id']!==(int)$invoice['id']) return null;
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
