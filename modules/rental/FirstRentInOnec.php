<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB};
use Modules\Integrations\{OnecMapping,Support,YakovlevSandbox};
use PDO;
use RuntimeException;
use Throwable;

final class FirstRentInOnec
{
    public const ACTION='contract.first-rent-onec';
    private const NS='rental_first_rent_onec';

    public static function eligible(array $contract): bool
    {
        return empty($contract['signed']) && in_array($contract['status'],['approved','sent','active'],true)
            && InitialInvoice::available($contract) && PhysicalRentScope::contract($contract);
    }

    public static function job(PDO $db,int $id): ?array
    {
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? AND operative=1');
        $q->execute([self::NS,(string)$id]);
        $raw=$q->fetchColumn();
        return $raw===false ? null : Importer::decodeExact($raw);
    }

    private static function store(PDO $db,int $id,array $job): void
    {
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)')->execute([self::NS,(string)$id,Importer::json($job)]);
    }

    public static function assertNoPending(PDO $db,int $id,array $periods,?string $ownKey=null): void
    {
        $job=self::job($db,$id);
        if ($job && !isset($job['invoice_id']) && $job['key']!==$ownKey && in_array($job['period'],$periods,true)) {
            throw new RuntimeException('Сначала проверьте результат выставления первого счёта в 1С из карточки договора.',409);
        }
    }

    private static function requireAccountant(array $contract): void
    {
        if (!InitialInvoice::can($contract,InitialInvoice::ISSUE)) {
            throw new RuntimeException('Выставить первый счёт может только бухгалтер.',403);
        }
        if (!self::eligible($contract)) throw new RuntimeException('Договор должен быть согласован и ожидать подписи.',409);
    }

    public static function confirmedPlan(PDO $db,array $contract,string $issued): array
    {
        $id=(int)$contract['id'];
        InitialInvoice::assertIssueParty($db,$contract);
        $q=$db->prepare("SELECT * FROM rental_approvals WHERE entity_type='contract' AND entity_id=? AND role='lawyer'");
        $q->execute([$id]);
        $approval=$q->fetch();
        if (!$approval || $approval['baseline_hash']!==Evidence::approvalSignature($db,$id,$approval['file_id'])) {
            throw new RuntimeException('Юрист должен подтвердить актуальный файл и условия договора.',409);
        }
        if ($issued>date('Y-m-d')) throw new RuntimeException('Укажите сегодняшнюю или прошедшую дату счёта.',422);
        return InitialInvoice::preview($db,$contract,$issued);
    }

    public static function details(PDO $db,array $contract,array $plan,?array $settings=null): array
    {
        $row=array_values(array_filter($plan['rows'],static fn(array $line): bool=>$line['due_part']==='rent'))[0] ?? null;
        if (!$row || $row['due']===null) throw new RuntimeException($plan['questions'][0] ?? 'Нет подтверждённого начисления за первый период аренды.',409);
        $id=(int)$contract['id'];
        $bindings=InvoiceContractAssignment::contractBindings($db);
        $linked=array_filter($bindings,static fn(array $ids): bool=>in_array($id,array_map('intval',$ids),true));
        $ref=array_key_first($linked);
        if (!$ref || count($linked)!==1 || array_map('intval',$linked[$ref])!==[$id]) {
            throw new RuntimeException('Нужна однозначная связь именно с этим договором в 1С.',409);
        }
        $settings ??= YakovlevSandbox::firstRentInvoiceSettings($row['period']);
        $rule=$settings['contracts'][$id] ?? [];
        try {
            foreach (['sample','item','contract'] as $field) OnecMapping::guid($rule[$field] ?? null);
            if (isset($rule['sample_contract'])) OnecMapping::guid($rule['sample_contract']);
            if (isset($settings['bank_account'])) $rule['bank_account']=OnecMapping::guid($settings['bank_account']);
        } catch (\InvalidArgumentException $error) {
            throw new RuntimeException('Для этого договора и месяца нужен настроенный образец счёта аренды в 1С.',409,$error);
        }
        if ($rule['contract']!==$ref) throw new RuntimeException('Образец 1С настроен на другой договор.',409);
        $party=Service::get($db,'parties',(int)$contract['party_id']);
        $partyRef=InvoiceContractAssignment::partyRef(['party_source'=>$party['source_json']]);
        if (!$partyRef || $party['blocked'] || empty($row['objects']) || empty($row['coverage'])
            || array_filter($row['coverage'],static fn(array $line): bool =>
                $line['start_date']!==$row['from'] || $line['end_date']!==$row['to'])) {
            throw new RuntimeException('Сверьте арендатора в 1С и период начисления по помещениям.',409);
        }
        $payee=Billing::invoicePayee($db);
        $purpose='Арендная плата по договору № '.$contract['number'].' от '.Documents::dateText($contract['document_date'])
            .' за период с '.Documents::dateText($row['from']).' по '.Documents::dateText($row['to']);
        $invoice=['contract_id'=>$id,'number'=>'ERP','kind'=>'Аренда','period'=>$row['period'],'issued'=>$plan['issued'],
            'due'=>$row['due'],'amount'=>$row['amount'],'vat'=>$payee['vat'],'purpose'=>$purpose,
            'payer_snapshot'=>Importer::json(array_intersect_key($party,array_flip(['name','inn','kpp','legal_address','address']))),
            'payee_snapshot'=>Importer::json($payee)];
        $print=InvoiceDocument::data($db,$invoice);
        if ($print['missing']) throw new RuntimeException('Для счёта проверьте '.implode(', ',$print['missing']).'.',409);
        $identity=['name'=>$party['name'],'inn'=>trim((string)$party['inn']),'kpp'=>trim((string)$party['kpp'])];
        $context=['contract_number'=>$contract['number'],'contract_date'=>$contract['document_date'],
            'coverage'=>['start_date'=>$row['from'],'end_date'=>$row['to']],'identity'=>$identity,
            'individual'=>(DirectoryDetails::read($db,'parties',(int)$party['id'])['party_type'] ?? '')==='person','party_ref'=>$partyRef];
        return compact('row','rule','invoice','print','context')+['profile'=>$settings['profile'] ?? ''];
    }

    public static function reserve(PDO $db,array $actor,array $contract,array $input,?array $settings=null): array
    {
        if ($settings!==null) self::localOnly();
        self::requireAccountant($contract);
        Service::version($contract,$input);
        if (($input['confirmed'] ?? null)!=='1') throw new RuntimeException('Подтвердите сумму и период первого счёта.',422);
        $id=(int)$contract['id'];
        $existing=self::job($db,$id);
        if ($existing) return ['id'=>$id,'first_rent_key'=>$existing['key']];
        $issued=Service::date((string)($input['issued'] ?? ''));
        $plan=self::confirmedPlan($db,$contract,$issued);
        $details=self::details($db,$contract,$plan,$settings);
        $period=$details['row']['period'];
        if ($period===JanuaryRentBilling::PERIOD && ($january=(new RentInvoiceRelease($db))->job($id))
            && $january['state']!=='rolled_back') {
            throw new RuntimeException('По договору уже есть операция выпуска январского счёта.',409);
        }
        HandoverQuestion::assertBillingReady($db,$id,$period);
        if (!hash_equals($plan['token'],(string)($input['plan_token'] ?? ''))) {
            throw new RuntimeException('Расчёт изменился. Откройте расчёт заново.',409);
        }
        $job=['key'=>Support::uuid(),'version'=>(int)$contract['version'],'state'=>'queued',
            'period'=>$period,'issued'=>$issued,'plan_token'=>$plan['token'],
            'basis'=>self::hash($details),'actor_id'=>(int)$actor['id']];
        self::store($db,$id,$job);
        Service::event($db,$actor,self::ACTION,'Подтверждён первый счёт за аренду.',$id);
        return ['id'=>$id,'first_rent_key'=>$job['key']];
    }

    private static function hash(array $value): string
    {
        return hash('sha256',Importer::canonicalJson($value));
    }

    private static function localOnly(): void
    {
        if (PHP_SAPI!=='cli' || getenv('APP_STAND')) throw new RuntimeException('Учебный транспорт недоступен.',403);
    }

    public static function run(int $id,string $key,?array $local=null): string
    {
        if ($local!==null) self::localOnly();
        $db=DB::pdo();
        if ($db->inTransaction()) throw new RuntimeException('Сначала сохраните подтверждение первого счёта.',409);
        $actor=Auth::user();
        $contract=Access::contract($id,2);
        self::requireAccountant($contract);
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');
        $lockName='january-rent:'.$id; // Same per-contract lock as the January release.
        $lock->execute([$lockName]);
        if (!(int)$lock->fetchColumn()) throw new RuntimeException('По договору уже идёт выпуск счёта.',409);
        try {
            $job=self::job($db,$id);
            if (!$job || $job['key']!==$key) throw new RuntimeException('Подтверждение первого счёта изменилось.',409);
            if (isset($job['invoice_id'])) return 'Первый счёт уже сохранён в 1С.';
            $details=self::current($db,$id,$job,$local['settings'] ?? null);
            $client=$local['transport'] ?? new RentInvoiceOnec(
                YakovlevSandbox::configuredFirstRentInvoice($job['period'],$id,$key,(int)$actor['id']));
            $body=$client->body(['key'=>$key]+$details['context'],$details['invoice'],$details['print'],$details['rule']);
            $checkpoint=static function(string $state) use ($id,&$job,$local): void {
                DB::transaction(static function(PDO $db) use ($id,&$job,$local,$state): void {
                    $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE')->fetchColumn();
                    self::current($db,$id,$job,$local['settings'] ?? null);
                    $job['state']=$state;
                    self::store($db,$id,$job);
                });
            };
            $readCurrent=$local['assert_available'] ?? FixedRentInvoiceHistory::assertCurrent(...);
            $readCurrent($db,$contract,[$job['period']],$job['key']);
            $verified=$client->invoice($body,$job['state'],fn()=>$checkpoint('creating'),fn()=>$checkpoint('posting'));
            return DB::transaction(static function(PDO $db) use ($actor,$id,&$job,$verified,$local): string {
                $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE')->fetchColumn();
                $current=self::current($db,$id,$job,$local['settings'] ?? null);
                $job['invoice_id']=self::record($db,$actor,$current,$job,$verified['number']);
                self::store($db,$id,$job);
                return 'Счёт № '.$verified['number'].' сохранён в 1С.';
            });
        } catch (Throwable $error) {
            if ($error instanceof RuntimeException && in_array($error->getCode(),[403,409,422],true)) throw $error;
            throw new RuntimeException('1С не подтвердила результат. Проверьте прежнюю попытку из карточки договора.',409,$error);
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    private static function current(PDO $db,int $id,array $job,?array $settings): array
    {
        $contract=Service::get($db,'contracts',$id);
        self::requireAccountant($contract);
        if ((int)$contract['version']!==$job['version']) throw new RuntimeException('Договор изменился после подтверждения счёта.',409);
        if (RegularInvoice::existing($db,$id,$job['period'])) throw new RuntimeException('За этот период уже есть счёт в ERP.',409);
        HandoverQuestion::assertBillingReady($db,$id,$job['period']);
        $plan=self::confirmedPlan($db,$contract,$job['issued']);
        $details=self::details($db,$contract,$plan,$settings);
        if ($plan['token']!==$job['plan_token'] || self::hash($details)!==$job['basis']) {
            throw new RuntimeException('Расчёт или реквизиты изменились после подтверждения счёта.',409);
        }
        return $details+['contract'=>$contract];
    }

    private static function record(PDO $db,array $actor,array $details,array $job,string $number): int
    {
        $row=$details['row'];
        $invoice=$details['invoice'];
        $contract=$details['contract'];
        $category=match($contract['template_type']) {
            'parking','parking-person'=>'parking',
            'apartment-person'=>'apartment',
            default=>'office',
        };
        $quote=['source'=>['label'=>'Первый счёт по согласованному договору','from'=>$row['from'],'to'=>$row['to']],
            'delivery'=>[], 'billing'=>['key'=>'first-rent-onec:'.$contract['id'].':'.$row['period']]+$row,
            'vat_rate'=>$invoice['vat'],'issued'=>$invoice['issued'],'due'=>$invoice['due'],'purpose'=>$invoice['purpose'],
            'report_charges'=>[['period'=>$row['period'],'category'=>$category,'gross'=>$row['amount']]],
            'verified_onec'=>['number'=>$number,'reference'=>$job['key']]];
        return RegularInvoice::issue($db,$actor,$contract,$quote,[$row['period']],$job['key']);
    }
}
