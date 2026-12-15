<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit,Auth,PagePolicy};
use DateTimeImmutable;
use PDO;
use RuntimeException;

final class ExpiryNotice
{
    public const PREPARE='contract.expiry-draft';
    public const SENT='contract.expiry-sent';
    public const RESPONSE='contract.expiry-response';
    public const SUBMIT='contract.expiry-submit';
    public const LEGAL='contract.expiry-legal';
    public const FINANCE='contract.expiry-finance';
    public const BACK='contract.expiry-back';
    public const SAVE_CLAUSE='contract.expiry-save-clause';
    public const DEFAULT_CLAUSE='5.2.20';
    public const REVIEW=[self::SUBMIT,self::LEGAL,self::FINANCE,self::BACK,self::SAVE_CLAUSE];
    public const ACTIONS=[self::PREPARE,self::SENT,self::RESPONSE,...self::REVIEW,ExpiryNoticeDelivery::RETRY];
    public const REVIEW_STAGES=['legal'=>'На проверке у юриста','accounting'=>'На проверке у бухгалтера',
        'approved'=>'Согласовано','returned'=>'Возвращено менеджеру'];
    public const FILE='expiry-send-proof';
    public const CHANNELS=['edo'=>'ЭДО','email'=>'Почта'];
    public const PERSONAL_CHANNEL='personal';
    public const PERSONAL_LABEL=PersonalDocumentHandoff::STAGE;
    public const MODES=['same'=>'Прежняя цена','amount'=>'Новая сумма','percent'=>'Согласованный процент'];
    public const DECISIONS=['addendum'=>'Допсоглашение','contract'=>'Связанный новый договор','exit'=>'Выезд'];
    public const NS='rental_expiry_notice';
    private const MAX='rental_expiry_notice_max_fact';

    public static function access(int $id,int $level=1): array
    {
        Service::roles($level===1?['manager','lawyer','accountant']:['manager','lawyer']);
        if ($level===2) Auth::requirePermission(Auth::user()['role']==='lawyer'?'rental.approve.legal':'rental.write');
        return Access::contract($id,$level);
    }

    public static function canRead(): bool
    {
        return in_array(Auth::user()['role'] ?? '',['manager','lawyer','accountant','admin'],true);
    }

    public static function canWrite(array $contract): bool
    {
        if (!self::canRead()) return false;
        try {self::access((int)$contract['id'],2);}
        catch (RuntimeException $e) {if ($e->getCode()===403) return false; throw $e;}
        return true;
    }

    public static function authorizeAction(int $id,string $action): void
    {
        if ($action===ExpiryNoticeDelivery::RETRY) {
            self::access($id);
            ExpiryNoticeDelivery::requireAccountant();
            return;
        }
        if (!in_array($action,self::REVIEW,true)) {
            self::access($id,2);
            return;
        }
        self::access($id);
        PagePolicy::requireCommand($action);
        Service::roles(match($action) {
            self::SUBMIT=>['manager'],
            self::LEGAL,self::SAVE_CLAUSE=>['lawyer'],
            self::FINANCE=>['accountant'],
            self::BACK=>['lawyer','accountant'],
        });
    }

    public static function reviewStage(array $notice): string
    {
        return $notice['review']['stage'] ?? '';
    }

    public static function wordOffer(PDO $db,array $contract,array $notice): array
    {
        $offer=$notice['offer'];
        if ($offer['template']!=='D27' || $notice['state']!=='draft'
            || !in_array(self::reviewStage($notice),['','returned','legal'],true)
            || $contract['status']!=='active' || $contract['end_date']!==$notice['old_end']
            || (int)$contract['party_id']!==(int)$offer['party_id']) return $offer;

        if (trim($offer['recipient_name'] ?? '')===''
            && ExpiryNoticeWord::indexedRecipientTitle($offer['recipient_title'] ?? '')===ExpiryNoticeWord::DIRECTOR_TITLE) {
            $details=DirectoryDetails::read($db,'parties',(int)$offer['party_id']);
            $name=self::directorName($details);
            if ($name!=='') $offer['recipient_name']=$name;
        }
        if (!isset($offer['security_amount'])) {
            $multiple=InitialInvoice::legalSecurityMultiple($db,$contract);
            if ($multiple!==null) $offer['security_amount']=InitialInvoice::securityAmount($offer['new_amount'],$multiple);
        }
        return $offer;
    }

    private static function directorName(array $details): string
    {
        return mb_strtolower(trim($details['signer_position'] ?? ''))==='генеральный директор'
            ? trim($details['signer'] ?? '') : '';
    }

    public static function reviewOwner(string $stage,bool $personal=false): string
    {
        return match($stage) {
            'legal'=>'lawyer',
            'accounting'=>'accountant',
            'returned'=>'manager',
            'approved'=>$personal?'manager':'',
            default=>'',
        };
    }

    public static function approvalDrafts(): array
    {
        $records=Controller::query("SELECT c.id,c.number,c.party_id,p.name,c.end_date,n.fact_json FROM rental_facts n
            JOIN contracts c ON c.status='active' AND n.source_key=CONCAT(c.id,':',c.end_date)
            JOIN parties p ON p.id=c.party_id
            WHERE n.namespace=? AND n.operative=1 AND JSON_UNQUOTE(JSON_EXTRACT(n.fact_json,'$.state'))='draft'
            AND ".ContractDraft::visibleSql()." ORDER BY c.id",[self::NS]);
        $readable=Access::readableContractIds(array_column($records,'id'));
        return array_values(array_filter($records,static fn(array $record): bool=>isset($readable[(int)$record['id']])));
    }

    public static function all(PDO $db,int $contract): array
    {
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND operative=1 AND source_key LIKE ? ORDER BY source_key DESC');
        $q->execute([self::NS,$contract.':%']);
        return array_map(Importer::decodeExact(...),$q->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function read(PDO $db,int $contract,string $end,bool $lock=false): array
    {
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? AND operative=1'
            .($lock?' FOR UPDATE':''));
        $q->execute([self::NS,self::key($contract,$end)]);
        return Importer::decodeExact($q->fetchColumn() ?: '{}');
    }

    public static function key(int $contract,string $end): string
    {
        return $contract.':'.Service::date($end);
    }

    public static function availableChannels(PDO $db,array $party): array
    {
        if (PersonalDocumentHandoff::forParty($db,(int)$party['id']))
            return [self::PERSONAL_CHANNEL=>self::PERSONAL_LABEL];
        $invoiceRule=InvoiceDeliveryPreference::read($db,$party);
        $edo=mb_strtolower(trim((string)($party['edo'] ?? '')));
        $knownEdo=trim((string)($party['edo_id'] ?? ''))!==''
            || in_array($invoiceRule['mode'],['edo','both'],true)
            || ($edo!=='' && !in_array($edo,['нет','не подключено','не используется','0','no','false','—','-'],true));
        return $knownEdo ? ['edo'=>self::CHANNELS['edo']] : self::CHANNELS;
    }

    public static function terms(PDO $db,array $contract): array
    {
        $q=$db->prepare('SELECT o.id,o.name,o.type,o.area,t.start_date,t.end_date,t.amount
            FROM contract_objects co JOIN rental_objects o ON o.id=co.object_id
            LEFT JOIN contract_terms t ON t.id=(SELECT MAX(t2.id) FROM contract_terms t2
                WHERE t2.contract_id=co.contract_id AND t2.object_id=co.object_id
                AND (t2.effective_date IS NULL OR t2.effective_date<=?) AND (t2.superseded_on IS NULL OR t2.superseded_on>=?))
            WHERE co.contract_id=? ORDER BY o.id');
        $q->execute([$contract['end_date'],$contract['end_date'],$contract['id']]);
        return $q->fetchAll();
    }

    public static function nextDay(string $day): string
    {
        return (new DateTimeImmutable(Service::date($day)))->modify('+1 day')->format('Y-m-d');
    }

    public static function files(PDO $db,array $notice): array
    {
        $q=$db->prepare("SELECT * FROM rental_files WHERE entity_type='contract' AND entity_id=? AND kind=? AND baseline_hash=? ORDER BY upload_order DESC");
        $q->execute([$notice['contract_id'],self::FILE,self::fingerprint($notice)]);
        return array_column($q->fetchAll(),null,'id');
    }

    public static function fingerprint(array $notice): string
    {
        return hash('sha256',Importer::canonicalJson($notice['offer']+['revision'=>$notice['offer_revision']]));
    }

    public static function draftForAttachment(PDO $db,array $contract,array $input): array
    {
        self::access((int)$contract['id'],2);
        if (PersonalDocumentHandoff::forParty($db,(int)$contract['party_id'])) Service::roles(['manager']);
        $notice=self::read($db,(int)$contract['id'],(string)($input['notice_end'] ?? ''));
        if (!$notice || $notice['state']!=='draft' || self::reviewStage($notice)!=='approved'
            || (int)$notice['version']!==(int)($input['notice_version'] ?? 0))
            throw new RuntimeException('Откройте актуальный проект уведомления перед загрузкой.',409);
        if ($contract['status']!=='active' || $contract['end_date']!==$notice['old_end']
            || (int)$contract['party_id']!==$notice['offer']['party_id'])
            throw new RuntimeException('Срок договора изменился после подготовки уведомления.',409);
        return $notice;
    }

    public static function execute(PDO $db,array $actor,string $action,array $input): array
    {
        $id=(int)($input['id'] ?? 0);
        self::authorizeAction($id,$action);
        $contract=Service::get($db,'contracts',$id);
        Service::version($contract,$input);
        $end=Service::date((string)($input['notice_end'] ?? ''));
        $notice=self::read($db,$id,$end,true);
        if ((int)($notice['version'] ?? 0)!==(int)($input['notice_version'] ?? 0))
            throw new RuntimeException('Уведомление изменилось. Откройте актуальную карточку.',409);
        $personal=PersonalDocumentHandoff::forParty($db,(int)$contract['party_id']);
        if ($action===ExpiryNoticeDelivery::RETRY) {
            if ($personal) throw new RuntimeException('Уведомление физлицу передаёт менеджер лично.',409);
            $intent=ExpiryNoticeDelivery::find($db,$notice);
            if (($notice['state'] ?? '')!=='draft' || self::reviewStage($notice)!=='approved'
                || !in_array($intent['status'] ?? '',['prepared','failed'],true)) {
                throw new RuntimeException('Уведомление сейчас нельзя повторно подготовить в Диадоке.',409);
            }
            return ['id'=>$id,'expiry_edo_intent'=>$intent['id'],'expiry_edo_retry'=>true,'message'=>'Уведомление согласовано.'];
        }
        if ($action===self::PREPARE) {
            if ($contract['status']!=='active' || $contract['end_date']!==$end
                || ($notice && ($notice['state']!=='draft' || !in_array(self::reviewStage($notice),['','returned'],true))))
                throw new RuntimeException('Подготовка доступна по действующему сроку до фиксации отправки.',409);
            $offer=self::offer($db,$contract,$input);
            if (isset($notice['offer']['notice_clause']) && $notice['offer']['party_id']===$offer['party_id']) {
                $offer['notice_clause']=$notice['offer']['notice_clause'];
            }
            if ($notice && Importer::canonicalJson($notice['offer'])===Importer::canonicalJson($offer))
                return ['id'=>$id,'message'=>'Этот проект уже сохранён.'];
            $notice=['contract_id'=>$id,'old_end'=>$end,'state'=>'draft','version'=>(int)($notice['version'] ?? 0)+1,
                'offer_revision'=>(int)($notice['offer_revision'] ?? 0)+1,'offer'=>$offer]
                + (self::reviewStage($notice)==='returned' ? ['review'=>$notice['review']] : []);
            $message='Проект уведомления сохранён.';
        } elseif (in_array($action,self::REVIEW,true)) {
            if (!$notice || $notice['state']!=='draft' || $contract['status']!=='active' || $contract['end_date']!==$end
                || (int)$contract['party_id']!==$notice['offer']['party_id']) {
                throw new RuntimeException('Откройте актуальный проект уведомления.',409);
            }
            $stage=self::reviewStage($notice);
            if ($action===self::SAVE_CLAUSE) {
                if ($stage!=='legal') throw new RuntimeException('Номер пункта меняется на проверке у юриста.',409);
                $clause=DirectoryDetails::text($input,'notice_clause',35);
                if (!preg_match('/^\d{1,4}(?:\.\d{1,4}){0,6}$/D',$clause)) {
                    throw new RuntimeException('Укажите номер пункта договора в виде 6.2.20.',422);
                }
                if ($clause===($notice['offer']['notice_clause']??self::DEFAULT_CLAUSE)) {
                    return ['id'=>$id,'message'=>'Этот номер пункта уже указан.'];
                }
                $notice['offer']['notice_clause']=$clause;
                $notice['offer_revision']++;
                $notice['version']++;
                return self::store($db,$notice,$action,'Номер пункта договора сохранён.');
            }
            $allowed=match($action) {
                self::SUBMIT=>in_array($stage,['','returned'],true),
                self::LEGAL=>$stage==='legal',
                self::FINANCE=>$stage==='accounting',
                self::BACK=>in_array($stage,['legal','accounting'],true)
                    && in_array($actor['role'],[self::reviewOwner($stage),'admin'],true),
            };
            if (!$allowed) throw new RuntimeException('Уведомление находится на другом этапе проверки.',409);
            $next=match($action) {
                self::SUBMIT=>'legal', self::LEGAL=>'accounting', self::FINANCE=>'approved', self::BACK=>'returned',
            };
            $reason=$action===self::BACK?DirectoryDetails::text($input,'review_reason',1200):'';
            if ($action===self::BACK && $reason==='') throw new RuntimeException('Укажите причину возврата.',422);
            if ($action===self::LEGAL) {
                $offer=self::wordOffer($db,$contract,$notice);
                if ($offer!==$notice['offer']) {
                    $notice['offer']=$offer;
                    $notice['offer_revision']++;
                }
            }
            $notice['review']=['stage'=>$next,'actor_id'=>(int)$actor['id'],'reason'=>$reason];
            $notice['version']++;
            $message=match($action) {
                self::SUBMIT=>'Уведомление передано юристу.',
                self::LEGAL=>'Уведомление передано бухгалтеру.',
                self::FINANCE=>$personal?'Уведомление согласовано и передано менеджеру для вручения.':'Уведомление согласовано.',
                self::BACK=>'Уведомление возвращено менеджеру.',
            };
        } elseif ($action===self::SENT) {
            if (!$notice || $notice['state']!=='draft' || self::reviewStage($notice)!=='approved'
                || $contract['status']!=='active' || $contract['end_date']!==$end
                || (int)$contract['party_id']!==$notice['offer']['party_id'])
                throw new RuntimeException('Доступен только актуальный проект без подтверждённой отправки.',409);
            $party=Service::get($db,'parties',(int)$contract['party_id']);
            if ($personal) Service::roles(['manager']);
            $channel=$personal?self::PERSONAL_CHANNEL:$notice['offer']['channel'];
            if (!isset(self::availableChannels($db,$party)[$channel]))
                throw new RuntimeException('Для клиента с ЭДО почтовый дубль уведомления запрещён. Обновите канал в проекте.',422);
            $time=self::actualTime($input,'sent_at');
            if (substr($time,0,10)<$notice['offer']['notice_date']) throw new RuntimeException('Отправка датирована раньше уведомления.',422);
            $file=self::files($db,$notice)[(string)($input['file_id'] ?? '')] ?? null;
            $reference=DirectoryDetails::text($input,'reference',240);
            if (!$file || $reference==='' || ($input['confirmed'] ?? '')!=='1')
                throw new RuntimeException('Выберите доказательство, укажите идентификатор или реквизиты отправки и подтвердите факт.',422);
            Evidence::integrity($file);
            $notice['state']='sent';
            $notice['version']++;
            $notice['sent']=['when'=>$time,'channel'=>$channel,'recipient'=>$notice['offer']['recipient'],
                'reference'=>$reference,'file_id'=>$file['id'],'sha256'=>$file['sha256'],'actor_id'=>(int)$actor['id']];
            $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
                ->execute([self::MAX,self::key($id,$end),Importer::json(['contract_id'=>$id,'contract_number'=>$contract['number'],
                    'notice_end'=>$end,'sent_at'=>$time,'channel'=>$notice['sent']['channel'],'offer_revision'=>$notice['offer_revision'],
                    'status'=>'internal_only'])]);
            $message=$personal?'Личная передача подтверждена по доказательству.':'Фактическая отправка подтверждена по доказательству.';
        } else {
            if (!$notice || $notice['state']!=='sent') throw new RuntimeException('Сначала подтвердите отправку уведомления.',409);
            $decision=(string)($input['decision'] ?? '');
            $answer=DirectoryDetails::text($input,'response',1200);
            $time=self::actualTime($input,'answered_at');
            if (!isset(self::DECISIONS[$decision]) || $answer==='' || $time<$notice['sent']['when'])
                throw new RuntimeException('Укажите ответ, время после отправки и выбранный дальнейший маршрут.',422);
            $notice['state']='replied';
            $notice['version']++;
            $notice['response']=['when'=>$time,'text'=>$answer,'decision'=>$decision,'actor_id'=>(int)$actor['id']];
            $message='Ответ и выбранный маршрут сохранены.';
        }
        $result=self::store($db,$notice,$action,$message);
        if ($action===self::FINANCE && !$personal && ($notice['offer']['channel'] ?? '')==='edo'
            && ExpiryNoticeDelivery::canPrepare($actor)) {
            $result['expiry_edo_intent']=ExpiryNoticeDelivery::reserve($db,$contract,$notice,$actor);
        }
        return $result;
    }

    private static function store(PDO $db,array $notice,string $action,string $message): array
    {
        $id=$notice['contract_id'];
        $end=$notice['old_end'];
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)')
            ->execute([self::NS,self::key($id,$end),Importer::json($notice)]);
        Audit::record($action,'contract',$id,null,['end'=>$end,'version'=>$notice['version'],'state'=>$notice['state']]);
        return ['id'=>$id,'message'=>$message];
    }

    private static function actualTime(array $input,string $key): string
    {
        $value=(string)($input[$key] ?? '');
        $time=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value);
        if (!$time || $time->format('Y-m-d\TH:i')!==$value || $time>new DateTimeImmutable())
            throw new RuntimeException('Укажите фактическую дату и время по Москве.',422);
        return $time->format(DATE_ATOM);
    }

    private static function offer(PDO $db,array $contract,array $input): array
    {
        $mode=(string)($input['price_mode'] ?? '');
        $channel=(string)($input['channel'] ?? '');
        $party=Service::get($db,'parties',(int)$contract['party_id']);
        if (!isset(self::MODES[$mode],self::availableChannels($db,$party)[$channel]))
            throw new RuntimeException('Выберите способ расчёта цены и допустимый канал.',422);
        $recipient=DirectoryDetails::text($input,'recipient',240);
        $number=DirectoryDetails::text($input,'notice_number',80);
        $signer=DirectoryDetails::text($input,'signer',180);
        if ($number==='' || $signer==='' || $recipient==='' || ($channel==='email' && !filter_var($recipient,FILTER_VALIDATE_EMAIL)))
            throw new RuntimeException('Укажите номер, подписанта и получателя по выбранному каналу.',422);
        $oldAmount=$contract['amount'];
        if ($oldAmount===null || bccomp($oldAmount,'0',2)<=0)
            throw new RuntimeException('Уточните действующую ставку по договору.',422);
        $amount=$oldAmount;
        $percent=null;
        $priceBasis=DirectoryDetails::text($input,'price_basis',350);
        if ($mode==='amount') $amount=Service::money($input['new_amount'] ?? '');
        if ($mode==='percent') {
            $percent=str_replace(',','.',DirectoryDetails::text($input,'percent',14));
            if (!preg_match('/^-?\d{1,3}(?:\.\d{1,4})?$/D',$percent) || bccomp($percent,'-100',4)<=0
                || bccomp($percent,'0',4)===0 || $priceBasis==='' || ($input['percent_confirmed'] ?? '')!=='1')
                throw new RuntimeException('Укажите согласованный процент и документальное основание.',422);
            $amount=Billing::round(bcmul($amount,bcadd('1',bcdiv($percent,'100',8),8),8));
        }
        if (bccomp($amount,'0',2)<=0 || strlen(strstr($amount,'.',true) ?: '')>18) throw new RuntimeException('Укажите допустимую положительную цену.',422);
        $newStart=self::nextDay($contract['end_date']);
        $newEnd=Service::date((string)($input['new_end'] ?? ''));
        $noticeDate=Service::date((string)($input['notice_date'] ?? ''));
        $responseDue=Service::date((string)($input['response_due'] ?? ''));
        if ($newEnd<$newStart || $noticeDate<$contract['document_date'] || $responseDue<$noticeDate)
            throw new RuntimeException('Проверьте даты уведомления, ответа и нового срока.',422);
        $sender=$db->query('SELECT name,inn,address,ogrnip,vat FROM organization WHERE id=1')->fetch();
        if (!$sender || !$sender['name'] || !$contract['document_date'])
            throw new RuntimeException('Подтвердите отправителя и дату договора.',422);
        $texts=[];
        foreach (['recipient_title','renewal_basis','notice_basis','payment_terms','security_terms','utilities_terms','index_terms'] as $field) {
            $texts[$field]=DirectoryDetails::text($input,$field,600);
        }
        $details=DirectoryDetails::read($db,'parties',(int)$party['id']);
        $recipientName=$details['signer'] ?? '';
        if ($mode!=='same') {
            $recipientName=ExpiryNoticeWord::indexedRecipientTitle($texts['recipient_title'])===ExpiryNoticeWord::DIRECTOR_TITLE
                ? self::directorName($details) : '';
        }
        $manualRecipient=DirectoryDetails::text($input,'recipient_name_manual',180);
        if ($manualRecipient!=='') {
            $texts['recipient_name_manual']=$manualRecipient;
            $recipientName=$manualRecipient;
        }
        $securityMultiple=InitialInvoice::legalSecurityMultiple($db,$contract);
        return $texts+[
            'party_document_name'=>DirectoryRules::partyDocumentName($party,$details),
            'recipient_name'=>$recipientName,
            'vat'=>$sender['vat'],
            'security_amount'=>$securityMultiple===null ? null : InitialInvoice::securityAmount($amount,$securityMultiple),
            'contract_id'=>(int)$contract['id'],'party_id'=>(int)$party['id'],'party'=>$party['name'],'channel'=>$channel,'recipient'=>$recipient,
            'number'=>$number,'signer'=>$signer,'notice_date'=>$noticeDate,'response_due'=>$responseDue,
            'contract_number'=>$contract['number'],'contract_date'=>$contract['document_date'],'old_start'=>$contract['start_date'],
            'old_end'=>$contract['end_date'],'new_start'=>$newStart,'new_end'=>$newEnd,'old_amount'=>$oldAmount,
            'new_amount'=>$amount,'percent'=>$percent,'price_basis'=>$priceBasis,'price_mode'=>$mode,'template'=>$mode==='same'?'D26':'D27',
            'landlord'=>$sender['name'],'landlord_ids'=>trim(($sender['ogrnip']?'ОГРНИП '.$sender['ogrnip'].' ':'')
                .($sender['inn']?'ИНН '.$sender['inn']:'')),'landlord_address'=>$sender['address'] ?? '',
            'terms'=>self::terms($db,$contract),
        ];
    }
}
