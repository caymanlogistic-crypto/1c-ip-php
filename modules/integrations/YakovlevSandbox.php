<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevSandbox
{
    public const BASE = 'https://1c.dltkmsk.ru/yakovlev_odata/odata/standard.odata/';
    public const PRODUCTION_BASE = 'https://1c.dltkmsk.ru/yakovlev/odata/standard.odata/';
    public const NETWORK_TIMEOUT = 'ONEC_SANDBOX_NETWORK_28';
    public const TIMEOUT_MESSAGE = 'Демобаза 1С не ответила за отведённое время.';
    public const ACCESS_DENIED = 'ONEC_SANDBOX_AUTH_DENIED';
    public const ACCESS_UNCONFIRMED = 'ONEC_SANDBOX_AUTH_UNCONFIRMED';
    private const COLLECTIONS = [
        'party'=>'Catalog_Контрагенты',
        'contract'=>'Catalog_ДоговорыКонтрагентов',
        'currency'=>'Catalog_Валюты',
        'item'=>'Catalog_Номенклатура',
        'unit'=>'Catalog_КлассификаторЕдиницИзмерения',
        'organization'=>'Catalog_Организации',
        'bank_account'=>'Catalog_БанковскиеСчета',
        'bank'=>'Catalog_Банки',
        'bank_in'=>'Document_ПоступлениеНаРасчетныйСчет',
        'invoice'=>'Document_СчетНаОплатуПокупателю',
        'invoice_header'=>'Catalog_ЗаголовкиСчетовПокупателям',
        'sale'=>'Document_РеализацияТоваровУслуг',
        'upd'=>'Document_СчетФактураВыданный',
        'upd_basis'=>'Document_СчетФактураВыданный_ДокументыОснования',
    ];
    private ?YakovlevTestProgress $progress = null;
    private ?\CurlHandle $handle = null;
    private ?YakovlevCorporateEndpoint $corporateEndpoint = null;

    public function __construct(
        private array $profile,
        public readonly string $item,
        public readonly int $actor,
        public readonly ?string $saleSample=null,
        private ?\Closure $exchange=null,
        public readonly ?array $reference=null,
        public readonly bool $production=false,
        private array $closing=[],
        private readonly ?int $trainingAccountant=null,
        private readonly bool $readOnly=false,
        private readonly bool $variableExpense=false
    ) {
        if ($production) $this->corporateEndpoint = YakovlevCorporateEndpoint::configured();
    }

    private static function productionBase(): string
    {
        return YakovlevCorporateEndpoint::configured()?->base ?? self::PRODUCTION_BASE;
    }

    public function isTrainingAccountant(?array $user): bool
    {
        return $this->production && $this->trainingAccountant!==null
            && ($user['role'] ?? null)==='accountant' && (int)($user['id'] ?? 0)===$this->trainingAccountant;
    }

    public function reportProgress(YakovlevTestProgress $progress): void
    {
        $this->progress = $progress;
    }

    public function checkAccess(): void
    {
        if (!$this->progress) return;
        $this->progress->measure('Подключение и авторизация в 1С',function (): void {
            [$status,$organization] = $this->request('GET','organization',OnecMapping::ORGANIZATION,['$select'=>'Ref_Key'],trace:false);
            if (in_array($status,[401,403],true)) throw new \RuntimeException(self::ACCESS_DENIED);
            if ($status!==200 || ($organization['Ref_Key']??null)!==OnecMapping::ORGANIZATION) {
                throw new \RuntimeException(self::ACCESS_UNCONFIRMED);
            }
        });
    }

    public static function accessFailure(string $code): ?string
    {
        return match ($code) {
            self::ACCESS_DENIED=>'Демобаза 1С отклонила авторизацию.',
            self::ACCESS_UNCONFIRMED=>'Демобаза 1С не подтвердила доступ.',
            default=>null,
        };
    }

    public function waitForConfirmation(int $seconds): void
    {
        if ($this->exchange!==null) return;
        if (!$this->progress) {
            sleep($seconds);
            return;
        }
        $this->progress->measure('Ожидание подтверждения от 1С',function () use ($seconds): void {
            for ($second=0; $second<$seconds; $second++) {
                sleep(1);
                $this->progress->heartbeat();
            }
        });
    }

    public static function configured(): ?self
    {
        if (getenv('APP_STAND')!=='ui') return null;
        $file = APP_ROOT.'/.local/onec-yakovlev-sandbox.json';
        if (!is_file($file)) return null;
        if (is_link($file) || filesize($file)>2048) throw new \RuntimeException('ONEC_SANDBOX_CONFIG');
        $data = json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
        if (($data['scope']??null)!=='yakovlev-demo-odata' || ($data['base']??null)!==self::BASE
            || ($data['profile']??null)!=='working-mounted-main-20261116-v1'
            || !is_int($data['actor']??null) || $data['actor']<1) {
            throw new \RuntimeException('ONEC_SANDBOX_CONFIG');
        }
        $profile = Config::profile('onec',$data['profile']);
        if (empty($profile['username']) || empty($profile['password'])) throw new \RuntimeException('ONEC_SANDBOX_PROFILE');
        $sale = isset($data['sale_sample']) ? OnecMapping::guid($data['sale_sample']) : null;
        $reference = ($data['rental_reference']??false)===true
            ? YakovlevRentalExample::load(APP_ROOT.'/.local/onec-yakovlev-reference.json') : null;
        if ($reference!==null && $sale===null) throw new \RuntimeException('ONEC_SANDBOX_CONFIG');
        return new self($profile,OnecMapping::guid($data['item']??null),$data['actor'],$sale,reference:$reference);
    }

    public static function configuredProduction(): ?self
    {
        return self::productionProfile(APP_ROOT.'/.local/onec-yakovlev-production-write.json');
    }

    private static function productionProfile(string $path,?string $rentUpdMonth=null): ?self
    {
        if (getenv('APP_STAND')!=='ui') return null;
        if (!file_exists($path) && !is_link($path)) return null;
        if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path)>2048) {
            throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_CONFIG');
        }
        $endpoint=null;
        if ($rentUpdMonth!==null) {
            $endpoint=YakovlevCorporateEndpoint::configured();
            $stat=lstat($path);
            if (!$endpoint || !$stat || $stat['uid']!==0 || ($stat['mode'] & 0022)!==0) {
                throw new \RuntimeException('YAKOVLEV_RENT_UPD_ADMISSION');
            }
        }
        $settings = json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
        $closingEndpoint=$endpoint?->rentalClosing($rentUpdMonth,$settings);
        $readPath = APP_ROOT.'/.local/onec-yakovlev-read.json';
        if (is_link($readPath) || !is_file($readPath) || filesize($readPath)>1024) {
            throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_CONFIG');
        }
        $read = json_decode(file_get_contents($readPath),true,8,JSON_THROW_ON_ERROR);
        $reference = YakovlevRentalExample::load(APP_ROOT.'/.local/onec-yakovlev-production-reference.json');
        $profileReference = self::assertProductionCase($settings,$read,$reference);
        $profile = Config::profile('onec',$profileReference);
        if (empty($profile['username']) || empty($profile['password'])) throw new \RuntimeException('ONEC_SANDBOX_PROFILE');
        $client=new self($profile,OnecMapping::guid($settings['item']??null),$settings['actor'],
            OnecMapping::guid($settings['sale_sample']??null),reference:$reference,production:true,
            trainingAccountant:$settings['accountant_actor'] ?? null);
        if ($closingEndpoint) $client->corporateEndpoint=$closingEndpoint;
        return $client;
    }

    public static function assertProductionCase(array $settings,array $read,array $reference): string
    {
        $rent = $reference['rent']??[];
        $profile = array_key_exists('training_profile',$settings) ? $settings['training_profile'] : ($settings['profile']??null);
        if (($settings['scope']??null)!=='yakovlev-production-planex-training'
            || ($settings['base']??null)!==self::productionBase()
            || ($read['scope']??null)!=='yakovlev-get-only'
            || ($read['organization']??null)!==OnecMapping::ORGANIZATION
            || !is_string($settings['profile']??null) || $settings['profile']!==($read['profile']??null)
            || !is_string($profile) || $profile===''
            || !is_int($settings['actor']??null) || $settings['actor']<1
            || (array_key_exists('accountant_actor',$settings)
                && (!is_int($settings['accountant_actor']) || $settings['accountant_actor']<1 || $settings['accountant_actor']===$settings['actor']))
            || ($reference['contract_number']??null)!=='Т-405-WEB-01'
            || ($reference['contract_date']??null)!=='2026-10-01'
            || ($rent['period']??null)!=='2026-10-01' || ($rent['office']??null)!=='405'
            || ($rent['gross']??null)!=='500000.00' || ($rent['item_code']??null)!=='00-00000060'
            || ($rent['seller']['inn']??null)!=='390613939405'
            || ($rent['buyer']['inn']??null)!==YakovlevTestRun::PARTY['inn']
            || ($rent['buyer']['kpp']??null)!==YakovlevTestRun::PARTY['kpp']
            || ($rent['buyer']['edo']??null)!==YakovlevDiadocApi::BUYER_EDO
            || !YakovlevRentalExample::hasUpdDetails($rent)) {
            throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_CONFIG');
        }
        try {
            return Config::reference($profile);
        } catch (\InvalidArgumentException $error) {
            throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_CONFIG',0,$error);
        }
    }

    public static function closingSettings(string $month): array
    {
        if (getenv('APP_STAND')!=='ui' || !preg_match('/\A[0-9]{4}-(?:0[1-9]|1[0-2])\z/D',$month)) return [];
        $path=APP_ROOT.'/.local/onec-yakovlev-monthly-closing-'.$month.'.json';
        if (!file_exists($path) && !is_link($path)) $path=APP_ROOT.'/.local/onec-yakovlev-monthly-closing.json';
        if (!is_file($path) && !is_link($path)) return [];
        if (is_link($path) || filesize($path)>8192) throw new \RuntimeException('ONEC_MONTHLY_CONFIG');
        $setting=json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
        if (($setting['scope'] ?? null)!=='yakovlev-monthly-rent-draft' || ($setting['month'] ?? null)!==$month
            || empty($setting['samples']) || !is_array($setting['samples'])) return [];
        foreach ($setting['samples'] as $item=>$sample) {
            OnecMapping::guid($item);
            OnecMapping::guid($sample);
        }
        return $setting;
    }

    public static function configuredClosing(array $intent): ?self
    {
        $month=$intent['month'];
        $settings=self::closingSettings($month);
        if (!$settings || !\Modules\Rental\UpdClosing::validDocumentDate($intent['date'] ?? null)) return null;
        $base=self::productionProfile(APP_ROOT.'/.local/onec-yakovlev-rent-upd-write-'.$month.'.json',$month)
            ?? self::configuredProduction();
        if (!$base) return null;
        $client=new self($base->profile,$base->item,$intent['actor'],reference:$base->reference,production:true,closing:[
            'sale'=>OnecMapping::guid($intent['sale']), 'upd'=>OnecMapping::guid($intent['upd']), 'samples'=>$settings['samples'],
        ]);
        $client->corporateEndpoint=$base->corporateEndpoint;
        return $client;
    }

    public static function expenseSettings(\Modules\Rental\VariableExpenseScope $scope=\Modules\Rental\VariableExpenseScope::First): array
    {
        return self::expenseProfile('onec-yakovlev-variable-expenses-2026-11.json','yakovlev-variable-expense-invoice-draft',$scope);
    }

    public static function expensePreviewSettings(\Modules\Rental\VariableExpenseScope $scope=\Modules\Rental\VariableExpenseScope::First): array
    {
        return self::expenseProfile('onec-yakovlev-variable-expenses-preview-2026-11.json','yakovlev-variable-expense-preview',$scope);
    }

    private static function expenseProfile(string $file,string $purpose,\Modules\Rental\VariableExpenseScope $scope): array
    {
        if (getenv('APP_STAND')!=='ui') return [];
        $partTwo=$scope===\Modules\Rental\VariableExpenseScope::Second;
        if ($partTwo) $file=str_replace('.json','-part-2.json',$file);
        $path=APP_ROOT.'/.local/'.$file;
        if (!is_file($path) || is_link($path) || filesize($path)>524288) return [];
        $settings=json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
        if (($settings['scope'] ?? null)!==$purpose
            || ($partTwo && ($settings['type'] ?? null)!==$scope->value)
            || ($settings['month'] ?? null)!=='2026-11' || !is_array($settings['contracts'] ?? [])
            || !is_array($settings['billing'] ?? null) || !$settings['billing']) return [];
        if (array_key_exists('trial_contract',$settings)) {
            $contract=$settings['trial_contract'];
            if (!is_int($contract) || $contract<=0 || array_keys($settings['billing'])!==[$contract]
                || empty($settings['billing'][$contract]['sample_invoice'])
                || empty($settings['billing'][$contract]['sample_payment'])
                || !is_string($settings['billing'][$contract]['basis'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D',$settings['billing'][$contract]['basis'])
                || empty($settings['billing'][$contract]['lines'])) return [];
        }
        OnecMapping::guid($settings['invoice_header'] ?? null);
        foreach ($settings['contracts'] ?? [] as $contract) OnecMapping::guid($contract);
        return $settings;
    }

    public static function configuredExpense(array $settings,string $key,int $actor): self
    {
        if ($settings!==self::expenseSettings(\Modules\Rental\VariableExpenseScope::fromInput($settings['type'] ?? null)) || !$settings) {
            throw new \RuntimeException('Подключение для выставления счетов не настроено.',409);
        }
        $base=self::configuredProduction();
        if (!$base) throw new \RuntimeException('Подключение для записи в 1С не настроено.',409);
        return new self($base->profile,$base->item,$actor,production:true,
            closing:['invoice'=>OnecMapping::guid($key)],variableExpense:true);
    }

    public static function rentInvoiceSettings(string $period): array
    {
        if (getenv('APP_STAND')!=='ui' || $period!==\Modules\Rental\JanuaryRentBilling::PERIOD) return [];
        return self::readRentInvoiceSettings(APP_ROOT.'/.local/onec-yakovlev-rent-invoices-'.$period.'.json',$period);
    }

    public static function localRentInvoicePreview(string $period): array
    {
        if (getenv('APP_STAND') || getenv('APP_JANUARY_LOCAL_PREVIEW')!=='1'
            || $period!==\Modules\Rental\JanuaryRentBilling::PERIOD) return [];
        return self::readRentInvoiceSettings(APP_ROOT.'/.local/january-preview-profile.json',$period);
    }

    private static function readRentInvoiceSettings(string $path,string $period): array
    {
        if (!is_file($path) || is_link($path) || filesize($path)>65536) return [];
        $json=file_get_contents($path);
        $settings=$json===false ? null : json_decode($json,true,12);
        if (($settings['scope'] ?? null)!=='yakovlev-fixed-rent-invoice-draft'
            || ($settings['period'] ?? null)!==$period || ($settings['base'] ?? null)!==self::productionBase()
            || !is_string($settings['profile'] ?? null) || !is_array($settings['contracts'] ?? null)) return [];
        return $settings;
    }

    public static function firstRentInvoiceSettings(string $period): array
    {
        if (!getenv('APP_STAND')) return self::localRentInvoicePreview($period);
        if (getenv('APP_STAND')!=='ui' || !preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/D',$period)) return [];
        return self::readRentInvoiceSettings(APP_ROOT.'/.local/onec-yakovlev-rent-invoices-'.$period.'.json',$period);
    }

    public static function configuredFirstRentInvoice(string $period,int $contract,string $key,int $actor): self
    {
        if (getenv('APP_STAND')!=='ui') throw new \RuntimeException('Локальная копия доступна для просмотра расчёта.',409);
        return self::rentInvoiceClient(self::firstRentInvoiceSettings($period),$contract,$key,$actor,false);
    }

    public static function configuredRentInvoice(string $period,int $contract,string $key,int $actor,bool $rollback=false): self
    {
        return self::rentInvoiceClient(self::rentInvoiceSettings($period),$contract,$key,$actor,$rollback);
    }

    private static function rentInvoiceClient(array $settings,int $contract,string $key,int $actor,bool $rollback): self
    {
        $entry=$settings['contracts'][$contract] ?? [];
        if (!$entry) throw new \RuntimeException('Для договора не настроен выпуск счетов фиксированной аренды в 1С.',409);
        $profile=Config::profile('onec',Config::reference($settings['profile']));
        if (empty($profile['username']) || empty($profile['password'])) {
            throw new \RuntimeException('Подключение для выставления счетов за аренду не настроено.',409);
        }
        return new self($profile,OnecMapping::guid($entry['item'] ?? null),$actor,production:true,
            closing:['invoice'=>OnecMapping::guid($key),'rent_invoice'=>true,'rent_invoice_rollback'=>$rollback]);
    }

    public static function configuredJanuaryContractLink(int $id,int $actor): self
    {
        $path=APP_ROOT.'/.local/onec-yakovlev-rent-contract-links-2027-01.json';
        $operator=\App\Auth::user();
        if (PHP_SAPI!=='cli' || getenv('APP_STAND')!=='ui' || ($operator['role']??null)!=='admin'
            || (int)$operator['id']!==$actor || !is_file($path) || is_link($path) || filesize($path)>4096)
            throw new \RuntimeException('ONEC_JANUARY_CONTRACT_LINK_NOT_ADMITTED',403);
        $plan=Support::decode(file_get_contents($path));
        $settings=self::rentInvoiceSettings('2027-01');
        $entry=$plan['contracts'][$id]??[];
        if (($plan['scope']??null)!=='yakovlev-january-contract-links' || !$settings || !$entry
            || !in_array([$entry['number']??null,$entry['date']??null],[['181','2026-12-07'],['185','2026-12-11']],true))
            throw new \RuntimeException('ONEC_JANUARY_CONTRACT_LINK_NOT_ADMITTED',403);
        $profile=Config::profile('onec',Config::reference($settings['profile']));
        if (empty($profile['username']) || empty($profile['password'])) throw new \RuntimeException('ONEC_SANDBOX_PROFILE');
        return new self($profile,OnecMapping::guid($entry['item']??null),$actor,production:true,closing:[
            'contract'=>OnecMapping::guid($entry['reference']??null),'rent_contract_link'=>[
                'owner'=>OnecMapping::guid($entry['party']??null),'number'=>$entry['number'],'date'=>$entry['date'],
            ],
        ]);
    }

    public static function configuredExpensePreview(array $settings,string $key,int $actor): self
    {
        if (!$settings || ($settings!==self::expensePreviewSettings(\Modules\Rental\VariableExpenseScope::fromInput($settings['type'] ?? null)) && $settings!==self::expenseSettings(\Modules\Rental\VariableExpenseScope::fromInput($settings['type'] ?? null)))) {
            throw new \RuntimeException('Подключение для предпросмотра счетов не настроено.',409);
        }
        $base=self::configuredProduction();
        if (!$base) throw new \RuntimeException('Подключение для чтения реквизитов из 1С не настроено.',409);
        return new self($base->profile,$base->item,$actor,production:true,
            closing:['invoice'=>OnecMapping::guid($key)],readOnly:true);
    }

    public function closingSample(string $item): ?array
    {
        $sample=$this->closing['samples'][$item] ?? null;
        return $sample===null ? null : $this->get('sale',$sample);
    }

    public static function configuredExpenseUpd(array $intent): self
    {
        $profile=self::expenseSettings(\Modules\Rental\VariableExpenseScope::fromInput($intent['type'] ?? null));
        $billing=$profile['billing'][$intent['expense_contract']] ?? null;
        if (!$billing || ($profile['month'] ?? null)!==$intent['month']
            || !str_starts_with($intent['date'],$intent['month'].'-')) {
            throw new \RuntimeException('Для этого договора не настроен выпуск УПД по переменным расходам.',409);
        }
        $base=self::configuredProduction();
        if (!$base) throw new \RuntimeException('Подключение для записи в 1С не настроено.',409);
        return new self($base->profile,$base->item,$intent['actor'],reference:$base->reference,production:true,closing:[
            'sale'=>OnecMapping::guid($intent['sale']),'upd'=>OnecMapping::guid($intent['upd']),
            'samples'=>$billing['upd_samples'] ?? [],
        ],variableExpense:true);
    }

    public function closingDocuments(string $group,string $contract,string $month,?string $documentDate=null): array
    {
        $allowed=isset($this->closing['invoice']) ? ['invoice'] : ['sale','upd'];
        if (!$this->closing || !in_array($group,$allowed,true)) throw new \RuntimeException('ONEC_MONTHLY_SCOPE');
        $contract=OnecMapping::guid($contract);
        $first=$month.'-01';
        $until=(new \DateTimeImmutable($first))->modify('+2 months')->format('Y-m-d');
        $dates="Date ge datetime'{$first}T00:00:00' and Date lt datetime'{$until}T00:00:00'";
        if ($documentDate!==null && ($documentDate<$first || $documentDate>=$until)) {
            if (!\Modules\Rental\UpdClosing::validDocumentDate($documentDate)) throw new \RuntimeException('ONEC_MONTHLY_SCOPE');
            $dates="(($dates) or (Date ge datetime'{$documentDate}T00:00:00' and Date le datetime'{$documentDate}T23:59:59'))";
        }
        $filter="ДоговорКонтрагента_Key eq guid'$contract' and $dates and DeletionMark eq false";
        [$status,$result]=$this->request('GET',$group,null,['$filter'=>$filter,'$top'=>50,'$inlinecount'=>'allpages']);
        $rows=$result['value'] ?? null;
        $count=$result['odata.count'] ?? null;
        if ($status!==200 || !is_array($rows) || !array_is_list($rows) || !ctype_digit((string)$count)
            || count($rows)!==(int)$count || isset($result['odata.nextLink'])) throw new \RuntimeException('ONEC_MONTHLY_LOOKUP');
        return $rows;
    }

    public function lookup(string $group,string $filter,array $fields): array
    {
        [$status,$result] = $this->request('GET',$group,null,[
            '$top'=>2,'$filter'=>$filter,'$select'=>implode(',',$fields),
        ]);
        if ($status!==200 || !is_array($result['value']??null) || !array_is_list($result['value'])) {
            throw new \RuntimeException('ONEC_SANDBOX_LOOKUP');
        }
        return $result['value'];
    }

    public function get(string $group,string $id): ?array
    {
        [$status,$value] = $this->request('GET',$group,$id);
        if ($status===404) return null;
        if ($status!==200 || ($value['Ref_Key']??null)!==$id) throw new \RuntimeException('ONEC_SANDBOX_READBACK');
        return $value;
    }

    public function create(string $group,array $body): void
    {
        $create = function () use ($group,$body): void {
            $id = OnecMapping::guid($body['Ref_Key']??null);
            $sentAt = date(DATE_ATOM);
            $response = $this->request('POST',$group,null,[],$body,trace:false);
            [$status,$result] = $response;
            if ($group==='upd' && $status>=400 && $status<=599) {
                throw new YakovlevOnecHttpError('CREATE',$status,$result,$response[2]??null,$sentAt,$this->profile);
            }
            if ($status!==201 || ($result['Ref_Key']??null)!==$id) {
                throw new \RuntimeException('ONEC_SANDBOX_CREATE_HTTP_'.$status);
            }
        };
        if ($this->progress) {
            $this->progress->measure(self::stepLabel('POST',$group,null,null),$create);
        } else {
            $create();
        }
    }

    public function delete(string $group,string $id,string $version): void
    {
        $delete = function () use ($group,$id,$version): void {
            $sentAt = date(DATE_ATOM);
            $response = $this->request('DELETE',$group,$id,[],null,$version,trace:false);
            [$status,$result] = $response;
            if ($status!==204) {
                throw new YakovlevOnecHttpError('DELETE',$status,$result,$response[2]??null,$sentAt,$this->profile);
            }
        };
        if ($this->progress) {
            $this->progress->measure(self::stepLabel('DELETE',$group,$id,null),$delete);
        } else {
            $delete();
        }
        if ($this->get($group,$id)!==null) throw new \RuntimeException('ONEC_SANDBOX_DELETE_READBACK');
    }

    public function setSalePosted(string $id,bool $posted): void
    {
        [$status] = $this->request('POST','sale',$id,posting:$posted);
        if (!in_array($status,[200,204],true)) throw new \RuntimeException('ONEC_SANDBOX_POSTING_HTTP_'.$status);
    }

    public function setReferenceInvoicePosted(string $id,bool $posted): void
    {
        if ($this->reference===null && ($this->closing['invoice'] ?? null)!==$id) throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_DATA');
        $sentAt=date(DATE_ATOM);
        $response=$this->request('POST','invoice',$id,posting:$posted);
        [$status,$payload]=$response;
        if (!in_array($status,[200,204],true)) {
            throw new YakovlevOnecHttpError($posted?'POST_INVOICE':'UNPOST_INVOICE',$status,$payload,$response[2]??null,$sentAt,$this->profile);
        }
    }

    public function linkedIssued(string $saleId): array
    {
        $id = OnecMapping::guid($saleId);
        $fields = ['Ref_Key'];
        $header = $this->lookup('upd',"ДокументОснование eq '$id' and DeletionMark eq false",$fields);
        $details = $this->lookup('upd_basis',"ДокументОснование eq '$id'",$fields);
        if (count($header)>1 || count($details)>1) throw new \RuntimeException('ONEC_SANDBOX_UPD_LINK_NOT_UNIQUE');
        $links = [];
        foreach (array_merge($header,$details) as $link) {
            $key = OnecMapping::guid($link['Ref_Key']??null);
            if (isset($links[$key])) continue;
            $row = $this->get('upd',$key);
            if ($row && ($row['DeletionMark']??null)===false) $links[$key] = $row;
        }
        return array_values($links);
    }

    public function setUniversal(string $id,string $version,bool $enabled): void
    {
        [$status] = $this->request('PATCH','sale',$id,[],['ЭтоУниверсальныйДокумент'=>$enabled],$version);
        if (!in_array($status,[200,204],true)) throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_HTTP_'.$status);
    }

    public function unpostIssued(string $id): void
    {
        [$status] = $this->request('POST','upd',$id,posting:false);
        if (!in_array($status,[200,204],true)) throw new \RuntimeException('ONEC_SANDBOX_UPD_UNPOST_HTTP_'.$status);
    }

    public function postReferenceIssued(string $id): void
    {
        [$status] = $this->request('POST','upd',$id,posting:true);
        if (!in_array($status,[200,204],true)) throw new \RuntimeException('ONEC_SANDBOX_UPD_POST_HTTP_'.$status);
    }

    private function request(
        string $method,string $group,?string $id,array $query=[],?array $body=null,?string $version=null,?bool $posting=null,bool $trace=true
    ): array {
        if ($this->readOnly && $method!=='GET') throw new \RuntimeException('ONEC_PREVIEW_READ_ONLY');
        $collection = self::COLLECTIONS[$group]??throw new \InvalidArgumentException('ONEC_SANDBOX_COLLECTION');
        $closing=$this->closing!==[];
        $rentInvoice=($this->closing['rent_invoice'] ?? false)===true;
        $rentRollback=($this->closing['rent_invoice_rollback'] ?? false)===true;
        $rentContract=$this->closing['rent_contract_link']??null;
        if ($rentContract!==null && $method!=='GET' && ($group!=='contract' || $method!=='POST' || $id!==null || $posting!==null
            || ($body['Owner_Key']??null)!==$rentContract['owner'] || ($body['Номер']??null)!==$rentContract['number']
            || ($body['Дата']??null)!==$rentContract['date'].'T00:00:00' || ($body['Организация_Key']??null)!==OnecMapping::ORGANIZATION))
            throw new \RuntimeException('ONEC_JANUARY_CONTRACT_LINK_SCOPE',403);
        if ($rentInvoice && $method!=='GET' && ($group!=='invoice' || ($rentRollback
            ? !($id!==null && (($method==='POST' && $posting===false) || ($method==='DELETE' && $version!==null)))
            : ($method!=='POST' || $posting===false || ($id!==null && $posting!==true))))) {
            throw new \RuntimeException('ONEC_RENT_INVOICE_SCOPE');
        }
        if ($closing && $method!=='GET' && (!isset($this->closing[$group]) || ($id ?? $body['Ref_Key'] ?? null)!==$this->closing[$group])) {
            throw new \RuntimeException('ONEC_MONTHLY_SCOPE');
        }
        $saleScope=$this->saleSample!==null || $closing;
        $saleWrite = $group==='sale' && $method==='POST' && $saleScope;
        $saleDelete = $group==='sale' && $method==='DELETE' && $id!==null && $version!==null && $saleScope;
        $salePatch = $group==='sale' && $method==='PATCH' && $id!==null && $version!==null && $saleScope
            && array_keys($body??[])===['ЭтоУниверсальныйДокумент'] && is_bool($body['ЭтоУниверсальныйДокумент']);
        $issuedUndo = $group==='upd' && $id!==null && $saleScope
            && (($method==='POST' && $posting===false) || ($method==='DELETE' && $version!==null));
        $referenceIssue = $group==='upd' && $method==='POST' && $saleScope && $this->reference!==null
            && (($id===null && $posting===null && ($body['ВидСчетаФактуры']??null)==='НаРеализацию'
                && ($body['Организация_Key']??null)===OnecMapping::ORGANIZATION
                && (!$closing || ($body['ДокументОснование']??null)===$this->closing['sale'])
                && ($body['ДокументОснование_Type']??null)==='StandardODATA.Document_РеализацияТоваровУслуг')
                || ($id!==null && $posting===true && $body===null));
        $referenceInvoicePosting = $group==='invoice' && $method==='POST'
            && ($this->reference!==null || ($id!==null && ($this->closing['invoice'] ?? null)===$id)) && $body===null;
        if ($method!=='GET' && !$saleWrite && !$saleDelete && !$salePatch && !$issuedUndo && !$referenceIssue
            && !in_array($group,['party','invoice','contract'],true)) {
            throw new \InvalidArgumentException('ONEC_SANDBOX_READ_ONLY_COLLECTION');
        }
        $resource = rawurlencode($collection).($id!==null?"(guid'".OnecMapping::guid($id)."')":'');
        if ($posting!==null) {
            if ((!$saleWrite && !$issuedUndo && !$referenceIssue && !$referenceInvoicePosting) || $id===null) {
                throw new \InvalidArgumentException('ONEC_SANDBOX_POSTING_SCOPE');
            }
            $resource .= $posting ? '/Post' : '/Unpost';
            if ($posting) $query['PostingModeOperational'] = 'false';
        }
        $this->corporateEndpoint?->requireMethod($method,$group);
        $base = $this->corporateEndpoint?->base ?? ($this->production ? self::PRODUCTION_BASE : self::BASE);
        $url = $base.$resource.'?'.http_build_query(['$format'=>'json']+$query,'','&',PHP_QUERY_RFC3986);
        $headers = ['Accept: application/json'];
        if ($body!==null) $headers[] = 'Content-Type: application/json';
        if ($version!==null) {
            if (!preg_match('/\A[A-Za-z0-9+\/=]{1,100}\z/D',$version)) throw new \RuntimeException('ONEC_SANDBOX_VERSION');
            $headers[] = 'If-Match: '.$version;
        }
        $label = self::stepLabel($method,$group,$id,$posting);
        $timeout=match (true) {
            $method==='GET'=>90,
            ($this->variableExpense || $rentInvoice || $rentContract!==null) && isset($this->closing[$group])=>120,
            isset($this->closing[$group]) && in_array($group,['sale','upd'],true)=>60,
            default=>24,
        };
        $send = fn(): array=>$this->send($method,$url,$headers,$body,$posting,$timeout);
        return $trace && $this->progress ? $this->progress->measure($label,$send) : $send();
    }

    private static function stepLabel(string $method,string $group,?string $id,?bool $posting): string
    {
        $name = match ($group) {
            'party'=>'контрагента', 'contract'=>'договора', 'invoice'=>'счёта', 'sale'=>'реализации',
            'upd'=>'счёта-фактуры', 'upd_basis'=>'оснований счёта-фактуры',
            'currency'=>'валюты', 'item'=>'номенклатуры', 'unit'=>'единицы измерения', 'organization'=>'организации',
            'invoice_header'=>'заголовка счёта',
            'bank_account'=>'банковского счёта', 'bank'=>'банка',
            'bank_in'=>'поступления на расчётный счёт',
        };
        return match (true) {
            $posting===true=>'Проведение '.$name,
            $posting===false=>'Снятие проведения '.$name,
            $method==='GET'=>$id===null ? 'Поиск '.$name.' в 1С' : 'Чтение '.$name.' в 1С',
            $method==='DELETE'=>'Удаление '.$name.' из 1С',
            $method==='PATCH'=>'Запись признака УПД в 1С',
            default=>'Создание '.$name.' в 1С',
        };
    }

    private function send(string $method,string $url,array $headers,?array $body,?bool $posting,int $timeout): array
    {
        if ($this->exchange!==null) return ($this->exchange)($method,$url,$headers,$body);
        // Reset request options while keeping the connection opened by the access check.
        $ch = $this->handle ??= curl_init();
        curl_reset($ch);
        $bytes = '';
        $opts = [
            CURLOPT_URL=>$url,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
            CURLOPT_USERNAME=>$this->profile['username'],CURLOPT_PASSWORD=>$this->profile['password'],
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>$timeout,
            CURLOPT_WRITEFUNCTION=>static function($ch,string $data)use(&$bytes):int {
                if (strlen($bytes)+strlen($data)>1048576) return 0;
                $bytes .= $data;
                return strlen($data);
            },
        ];
        if ($this->progress) {
            $opts[CURLOPT_NOPROGRESS] = false;
            $opts[CURLOPT_XFERINFOFUNCTION] = fn(): int=>$this->progress->heartbeat();
        }
        if ($body!==null) $opts[CURLOPT_POSTFIELDS] = OnecMapping::json($body);
        if ($posting!==null) $opts[CURLOPT_POSTFIELDS] = '';
        if ($this->corporateEndpoint !== null) {
            $opts = $this->corporateEndpoint->curlOptions() + $opts;
        } else {
            $opts[CURLOPT_RESOLVE] = ['1c.dltkmsk.ru:443:89.208.213.32'];
            if ($ca=Support::caFile()) $opts[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($ch,$opts);
        if (curl_exec($ch)===false || ($this->corporateEndpoint === null
                ? curl_getinfo($ch,CURLINFO_PRIMARY_IP)!=='89.208.213.32'
                : curl_getinfo($ch,CURLINFO_SSL_VERIFYRESULT)!==0)) {
            throw new \RuntimeException('ONEC_SANDBOX_NETWORK_'.curl_errno($ch));
        }
        $status = curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $plain = in_array($method,['POST','DELETE'],true) && $status>=400 && $status<=599
            && str_starts_with(strtolower((string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE)),'text/plain');
        $reply=$this->closing && $status>=200 && $status<300 && $bytes!=='' ? Support::decode($bytes) : json_decode($bytes,true);
        return [$status,$reply,$plain?$bytes:null];
    }
}
