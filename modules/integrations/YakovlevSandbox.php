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
        'organization'=>'Catalog_Организации',
        'invoice'=>'Document_СчетНаОплатуПокупателю',
        'invoice_header'=>'Catalog_ЗаголовкиСчетовПокупателям',
        'sale'=>'Document_РеализацияТоваровУслуг',
        'upd'=>'Document_СчетФактураВыданный',
        'upd_basis'=>'Document_СчетФактураВыданный_ДокументыОснования',
    ];
    private ?YakovlevTestProgress $progress = null;
    private ?\CurlHandle $handle = null;

    public function __construct(
        private array $profile,
        public readonly string $item,
        public readonly int $actor,
        public readonly ?string $saleSample=null,
        private ?\Closure $exchange=null,
        public readonly ?array $reference=null,
        public readonly bool $production=false
    ) {}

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
        if (getenv('APP_STAND')!=='ui') return null;
        $path = APP_ROOT.'/.local/onec-yakovlev-production-write.json';
        if (!is_file($path)) return null;
        if (is_link($path) || filesize($path)>2048) throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_CONFIG');
        $settings = json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
        $readPath = APP_ROOT.'/.local/onec-yakovlev-read.json';
        if (is_link($readPath) || !is_file($readPath) || filesize($readPath)>1024) {
            throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_CONFIG');
        }
        $read = json_decode(file_get_contents($readPath),true,8,JSON_THROW_ON_ERROR);
        $reference = YakovlevRentalExample::load(APP_ROOT.'/.local/onec-yakovlev-production-reference.json');
        $profileReference = self::assertProductionCase($settings,$read,$reference);
        $profile = Config::profile('onec',$profileReference);
        if (empty($profile['username']) || empty($profile['password'])) throw new \RuntimeException('ONEC_SANDBOX_PROFILE');
        return new self($profile,OnecMapping::guid($settings['item']??null),$settings['actor'],
            OnecMapping::guid($settings['sale_sample']??null),reference:$reference,production:true);
    }

    public static function assertProductionCase(array $settings,array $read,array $reference): string
    {
        $rent = $reference['rent']??[];
        $profile = array_key_exists('training_profile',$settings) ? $settings['training_profile'] : ($settings['profile']??null);
        if (($settings['scope']??null)!=='yakovlev-production-planex-training'
            || ($settings['base']??null)!==self::PRODUCTION_BASE
            || ($read['scope']??null)!=='yakovlev-get-only'
            || ($read['organization']??null)!==OnecMapping::ORGANIZATION
            || !is_string($settings['profile']??null) || $settings['profile']!==($read['profile']??null)
            || !is_string($profile) || $profile===''
            || !is_int($settings['actor']??null) || $settings['actor']<1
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
        if ($this->reference===null) throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_DATA');
        [$status] = $this->request('POST','invoice',$id,posting:$posted);
        if (!in_array($status,[200,204],true)) throw new \RuntimeException('ONEC_SANDBOX_POSTING_HTTP_'.$status);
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
        $collection = self::COLLECTIONS[$group]??throw new \InvalidArgumentException('ONEC_SANDBOX_COLLECTION');
        $saleWrite = $group==='sale' && $method==='POST' && $this->saleSample!==null;
        $saleDelete = $group==='sale' && $method==='DELETE' && $id!==null && $version!==null && $this->saleSample!==null;
        $salePatch = $group==='sale' && $method==='PATCH' && $id!==null && $version!==null && $this->saleSample!==null
            && array_keys($body??[])===['ЭтоУниверсальныйДокумент'] && is_bool($body['ЭтоУниверсальныйДокумент']);
        $issuedUndo = $group==='upd' && $id!==null && $this->saleSample!==null
            && (($method==='POST' && $posting===false) || ($method==='DELETE' && $version!==null));
        $referenceIssue = $group==='upd' && $method==='POST' && $this->saleSample!==null && $this->reference!==null
            && (($id===null && $posting===null && ($body['ВидСчетаФактуры']??null)==='НаРеализацию'
                && ($body['Организация_Key']??null)===OnecMapping::ORGANIZATION
                && ($body['ДокументОснование_Type']??null)==='StandardODATA.Document_РеализацияТоваровУслуг')
                || ($id!==null && $posting===true && $body===null));
        $referenceInvoicePosting = $group==='invoice' && $method==='POST' && $this->reference!==null && $body===null;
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
        $url = ($this->production ? self::PRODUCTION_BASE : self::BASE).$resource.'?'.http_build_query(['$format'=>'json']+$query,'','&',PHP_QUERY_RFC3986);
        $headers = ['Accept: application/json'];
        if ($body!==null) $headers[] = 'Content-Type: application/json';
        if ($version!==null) {
            if (!preg_match('/\A[A-Za-z0-9+\/=]{1,100}\z/D',$version)) throw new \RuntimeException('ONEC_SANDBOX_VERSION');
            $headers[] = 'If-Match: '.$version;
        }
        $label = self::stepLabel($method,$group,$id,$posting);
        $send = fn(): array=>$this->send($method,$url,$headers,$body,$posting);
        return $trace && $this->progress ? $this->progress->measure($label,$send) : $send();
    }

    private static function stepLabel(string $method,string $group,?string $id,?bool $posting): string
    {
        $name = match ($group) {
            'party'=>'контрагента', 'contract'=>'договора', 'invoice'=>'счёта', 'sale'=>'реализации',
            'upd'=>'счёта-фактуры', 'upd_basis'=>'оснований счёта-фактуры',
            'currency'=>'валюты', 'item'=>'номенклатуры', 'organization'=>'организации',
            'invoice_header'=>'заголовка счёта',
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

    private function send(string $method,string $url,array $headers,?array $body,?bool $posting): array
    {
        if ($this->exchange!==null) return ($this->exchange)($method,$url,$headers,$body);
        // Reset request options. The handle can still reuse the demo connection opened by the access check.
        $ch = $this->handle ??= curl_init();
        curl_reset($ch);
        $bytes = '';
        $opts = [
            CURLOPT_URL=>$url,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
            CURLOPT_USERNAME=>$this->profile['username'],CURLOPT_PASSWORD=>$this->profile['password'],
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_RESOLVE=>['1c.dltkmsk.ru:443:89.208.213.32'],
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>$method==='GET'?90:24,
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
        if ($ca=Support::caFile()) $opts[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($ch,$opts);
        if (!curl_exec($ch) || curl_getinfo($ch,CURLINFO_PRIMARY_IP)!=='89.208.213.32') {
            throw new \RuntimeException('ONEC_SANDBOX_NETWORK_'.curl_errno($ch));
        }
        $status = curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $plain = in_array($method,['POST','DELETE'],true) && $status>=400 && $status<=599
            && str_starts_with(strtolower((string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE)),'text/plain');
        return [$status,json_decode($bytes,true),$plain?$bytes:null];
    }
}
