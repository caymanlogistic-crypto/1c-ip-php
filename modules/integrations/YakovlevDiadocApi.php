<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\Auth;
use Closure;
use DOMDocument;
use DOMXPath;
use RuntimeException;

final class YakovlevDiadocApi
{
    public const PROFILE = 'yakovlev-api';
    public const CLIENT = 'ci_Yakovlev-Andrej-Anatolevich';
    public const SELLER_BOX = 'cab10074-32a5-404b-8805-593b0081513c';
    public const BUYER_EDO = '2BM-5406854242-540601001-202605201042487471553';
    public const XML_LIMIT = 1048576;
    private const PRODUCTION_JOURNAL = '/private/integrations/yakovlev-diadoc-production-planex.json';
    private const CLOSING_JOURNAL = '/private/integrations/yakovlev-diadoc-monthly-closing.json';
    private const EXPENSE_INVOICE_JOURNAL = '/private/integrations/yakovlev-expense-drafts.json';
    private const EXPENSE_SECOND_INVOICE_JOURNAL = '/private/integrations/yakovlev-expense-part-2-drafts.json';
    private const EXPENSE_SECOND_UPD_JOURNAL = '/private/integrations/yakovlev-expense-part-2-upd-drafts.json';
    private const EXPENSE_UPD_JOURNAL = '/private/integrations/yakovlev-expense-upd-drafts.json';
    private const RENTAL_DRAFT_JOURNAL = '/private/integrations/yakovlev-rental-drafts.json';
    private const API = 'https://diadoc-api.kontur.ru';
    private const IDENTITY = 'https://identity.kontur.ru/connect/token';
    private string $accessToken;
    private ?YakovlevTestProgress $progress = null;
    private ?array $closingSeller = null;

    private function __construct(private array $profile, private readonly string $journal, private readonly Closure $exchange, private readonly bool $draftOnly=false, private readonly string $profileReference=self::PROFILE) {}

    public static function local(?Closure $exchange=null, ?string $journal=null, ?array $profile=null): ?self
    {
        if (getenv('APP_STAND') || (PHP_SAPI!=='cli' && (PHP_SAPI!=='cli-server'
            || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'], true)))) return null;
        return self::configured($profile,$journal,$exchange);
    }

    public static function workingSite(YakovlevSandbox $sandbox,int $actor): ?self
    {
        if (getenv('APP_STAND')!=='ui') return null;
        if ($sandbox->actor!==$actor) {
            $user=Auth::user();
            if ((int)($user['id'] ?? 0)!==$actor || !$sandbox->isTrainingAccountant($user)
                || !Auth::canFor($user,'finance.write')) return null;
        }
        if (!$sandbox->production) return self::configured();
        return self::configured(journal:APP_ROOT.self::PRODUCTION_JOURNAL,draftOnly:true);
    }

    public static function closing(string $month,Closure $work,?YakovlevTestProgress $progress=null): mixed
    {
        if (!YakovlevSandbox::closingSettings($month)) throw new RuntimeException('Профиль закрывающих УПД не настроен.',409);
        return self::draftSession(self::CLOSING_JOURNAL,$work,$progress);
    }

    public static function expenses(Closure $work,?YakovlevTestProgress $progress=null,\Modules\Rental\VariableExpenseScope $scope=\Modules\Rental\VariableExpenseScope::First): mixed
    {
        if (!YakovlevSandbox::expenseSettings($scope)) throw new RuntimeException('Выпуск счетов за переменные расходы не настроен.',409);
        return self::draftSession($scope===\Modules\Rental\VariableExpenseScope::First ? self::EXPENSE_INVOICE_JOURNAL
            : self::EXPENSE_SECOND_INVOICE_JOURNAL,$work,$progress);
    }

    public static function rentalDrafts(Closure $work): mixed
    {
        $actor=Auth::user();
        if (getenv('APP_STAND')!=='ui' || ($actor['role'] ?? '')!=='accountant' || !Auth::canFor($actor,'finance.write')) {
            throw new RuntimeException('Черновики Диадока доступны бухгалтеру на рабочем сайте.',403);
        }
        return self::draftSession(self::RENTAL_DRAFT_JOURNAL,$work,null);
    }

    public static function januaryRentDrafts(Closure $work,?YakovlevTestProgress $progress=null): mixed
    {
        \Modules\Rental\RegularInvoice::requireAccess(2);
        if (!YakovlevSandbox::rentInvoiceSettings(\Modules\Rental\JanuaryRentBilling::PERIOD)) {
            throw new RuntimeException('Выпуск счетов за январь не настроен.',409);
        }
        return self::draftSession(self::RENTAL_DRAFT_JOURNAL,$work,$progress);
    }

    /** The scheduled reader exposes only the status query, never transport writes. */
    public static function rentalStatusReader(Closure $work): mixed
    {
        if (PHP_SAPI!=='cli' || getenv('APP_STAND')!=='ui') throw new RuntimeException('DIADOC_LOCAL_ACTION',403);
        return self::draftSession(self::RENTAL_DRAFT_JOURNAL,static function(self $api) use ($work): mixed {
            return $work(static fn(array $receipt,array $files): ?array=>$api->rentalDraftStatus($receipt,$files,'document'));
        },null);
    }

    public function createRentalDraft(string $key,array $identity,array $files,Closure $beforePost,Closure $onDraft,
        ?string $expectedRecipient=null,bool $allowWord=false): array
    {
        $sender=$this->rentalDraftSender();
        $recipient=$this->rentalDraftRecipient($identity);
        if ($expectedRecipient!==null && $recipient!==$expectedRecipient) {
            throw new RuntimeException('Ящик получателя в Диадоке изменился.',409);
        }
        $attachments=YakovlevRentalDraft::attachments($files,$allowWord);
        $beforePost();
        $result=$this->measure('Создание черновика в Диадоке',fn()=>$this->request('POST','/V3/PostMessage',['operationId'=>$key],[
            'FromBoxId'=>$sender,'ToBoxId'=>$recipient,'IsDraft'=>true,
            'StrictDraftValidation'=>true,'DocumentAttachments'=>$attachments,
        ]));
        if (($result['IsDraft'] ?? null)!==true || !($id=self::boxId($result['MessageId'] ?? null))) {
            throw new RuntimeException('Диадок не подтвердил создание черновика.',409);
        }
        $receipt=['draft_id'=>$id,'sender'=>$sender,'recipient'=>$recipient];
        $onDraft($receipt);
        $read=$this->readRentalDraft($sender,$id);
        if (YakovlevRentalDraft::message($read,$sender,$recipient,$files,true)!==$id) {
            throw new RuntimeException('Не удалось перечитать созданный черновик.',409);
        }
        return $receipt;
    }

    public function rentalDraftRecipient(array $identity): string
    {
        $sender=$this->rentalDraftSender();
        return YakovlevRentalDraft::recipient($this->closingCounteragents([
            'myBoxId'=>$sender,'counteragentStatus'=>'IsMyCounteragent','query'=>$identity['inn'],
        ]),$identity,$sender);
    }

    public function rentalInvoiceExchange(array $identity): array
    {
        $sender=$this->rentalDraftSender();
        $active=[];
        foreach ($this->closingCounteragents(['myBoxId'=>$sender,'counteragentStatus'=>'IsMyCounteragent','query'=>$identity['inn']]) as $match) {
            $org=$match['Organization'] ?? null;
            if (!is_array($org)) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            if (($org['Inn'] ?? null)===$identity['inn'] && (string)($org['Kpp'] ?? '')===$identity['kpp']
                && !empty($org['IsActive']) && empty($org['IsTest']) && ($match['CurrentStatus'] ?? null)==='IsMyCounteragent') {
                $active[]=$match;
            }
        }
        if (!$active) return ['recipient'=>null,'identity'=>$identity];
        if ($identity['edo_id']==='') {
            $ids=array_unique(array_map(static fn(array $match): string=>(string)($match['Organization']['FnsParticipantId'] ?? ''),$active));
            if (count($ids)!==1 || !preg_match('/\A[A-Za-z0-9-]{15,85}\z/D',reset($ids))) {
                throw new RuntimeException('Диадок не подтвердил одного получателя счёта.',409);
            }
            $identity['edo_id']=reset($ids);
        }
        return ['recipient'=>YakovlevRentalDraft::recipient($active,$identity,$sender),'identity'=>$identity];
    }

    public function rentalDraftStatus(array $receipt,array $files,?string $signatureKind=null): ?array
    {
        $sender=$this->rentalDraftSender();
        if ($receipt['sender']!==$sender) throw new RuntimeException('Изменился ящик отправителя.',409);
        $id=$receipt['draft_id'];
        $seen=[];
        for ($step=0;$step<8;$step++) {
            if (isset($seen[$id])) break;
            $seen[$id]=true;
            $message=$this->readRentalDraft($sender,$id);
            if (self::boxId($message['MessageId'] ?? null)!==$id) break;
            if (($message['IsDraft'] ?? null)===false) {
                $deletedAgreement=$signatureKind==='document' && !empty($message['IsDeleted']);
                $outgoing=YakovlevRentalDraft::message($message,$sender,$receipt['recipient'],$files,false,$deletedAgreement);
                if ($signatureKind===null) return ['outgoing_id'=>$outgoing,'status'=>'sent'];
                $entity=YakovlevRentalDraft::signatureEntity($message,$files);
                $document=$this->request('GET','/V3/GetDocument',[
                    'boxId'=>$sender,'messageId'=>$outgoing,'entityId'=>$entity,
                ],allowed:[200,404]);
                return ['outgoing_id'=>$outgoing,'entity_id'=>$entity,
                    'status'=>YakovlevRentalDraft::outgoingStatus($document,$outgoing,$entity,$receipt['recipient'],$signatureKind,$deletedAgreement)];
            }
            $next=$message['DraftIsTransformedToMessageIdList'] ?? [];
            if (!$next) {
                YakovlevRentalDraft::message($message,$sender,$receipt['recipient'],$files,true);
                return null;
            }
            if (count($next)!==1 || !($id=self::boxId($next[0]))) break;
        }
        throw new RuntimeException('Не удалось сверить цепочку черновика. Проверьте отправку в Диадоке.',409);
    }

    private function rentalDraftSender(): string
    {
        if (!$this->draftOnly || $this->journal!==APP_ROOT.self::RENTAL_DRAFT_JOURNAL) {
            throw new RuntimeException('DIADOC_LOCAL_ACTION',403);
        }
        return $this->closingSellerBox()['box'];
    }

    public function rollbackRentalDraft(array $receipt,array $files): void
    {
        $sender=$this->rentalDraftSender();
        $id=self::boxId($receipt['draft_id'] ?? null);
        $recipient=self::boxId($receipt['recipient'] ?? null);
        if ($receipt['sender']!==$sender || !$id || !$recipient) throw new RuntimeException('Не подтверждён исходный черновик счёта.',409);
        $draft=$this->readRentalDraft($sender,$id);
        if (!$this->absentDraft($draft)) {
            if (!empty($draft['DraftIsTransformedToMessageIdList']) || ($draft['IsDraft'] ?? null)!==true) {
                throw new RuntimeException('Счёт уже отправлен из Диадока. Откат недоступен.',409);
            }
            if (YakovlevRentalDraft::message($draft,$sender,$recipient,$files,true)!==$id) throw new RuntimeException('Черновик изменился.',409);
            $this->measure('Удаление черновика в Диадоке',fn()=>
                $this->request('POST','/RecycleDraft',['boxId'=>$sender,'draftId'=>$id],allowed:[200,404,409],emptySuccess:true));
            $draft=$this->readRentalDraft($sender,$id);
        }
        if (!empty($draft['DraftIsTransformedToMessageIdList']) || !$this->absentDraft($draft)) {
            throw new RuntimeException('Диадок не подтвердил удаление исходного черновика.',409);
        }
    }

    private function readRentalDraft(string $sender,string $id): array
    {
        return $this->measure('Контрольное чтение черновика Диадока',fn()=>
            $this->request('GET','/V6/GetMessage',['boxId'=>$sender,'messageId'=>$id,'injectEntityContent'=>'true'],
                allowed:[200,404],responseLimit:16*1024*1024));
    }

    public static function expenseUpd(int $contract,string $month,Closure $work,?YakovlevTestProgress $progress=null,
        \Modules\Rental\VariableExpenseScope $scope=\Modules\Rental\VariableExpenseScope::First): mixed
    {
        $profile=YakovlevSandbox::expenseSettings($scope);
        if (($profile['month'] ?? null)!==$month || !isset($profile['billing'][$contract])) {
            throw new RuntimeException('Настройка выпуска УПД по этому договору отсутствует.',409);
        }
        return self::draftSession($scope===\Modules\Rental\VariableExpenseScope::First ? self::EXPENSE_UPD_JOURNAL
            : self::EXPENSE_SECOND_UPD_JOURNAL,$work,$progress);
    }

    private static function draftSession(string $journal,Closure $work,?YakovlevTestProgress $progress): mixed
    {
        return self::withApiLock(static function() use ($journal,$work,$progress): mixed {
            $api=self::configured(journal:APP_ROOT.$journal,draftOnly:true);
            if (!$api) throw new RuntimeException('DIADOC_LOCAL_AUTH');
            $api->reportProgress($progress);
            $api->measure('Авторизация в API Диадока',fn()=> $api->authorize());
            return $work($api);
        });
    }

    /** Read endpoints available to an explicitly admitted archive account. */
    public static function archiveSession(string $reference, string $box, Closure $work): mixed
    {
        if (getenv('APP_STAND')!=='ui' || self::boxId($box)!==$box
            || ($reference===self::PROFILE ? $box!==self::SELLER_BOX : !preg_match('/\Aarchive-[a-z0-9-]{1,48}\z/D',$reference))) {
            throw new RuntimeException('DIADOC_API_ARCHIVE_NOT_ADMITTED');
        }
        return self::withApiLock(static function() use ($reference,$box,$work): mixed {
            $profile=Config::profile('diadoc',$reference);
            foreach (['client_id','client_secret','refresh_token'] as $field) {
                if (!self::credential($profile[$field]??null)) throw new RuntimeException('DIADOC_LOCAL_AUTH');
            }
            if ($reference===self::PROFILE && !self::acceptsProfile($profile)) throw new RuntimeException('DIADOC_LOCAL_AUTH');
            $api=new self($profile,'',self::http(...),true,$reference);
            $api->authorize();
            return $work(static function(string $operation,array $query=[]) use ($api,$box): array {
                if ($operation==='organizations') return $api->request('GET','/GetMyOrganizations',['autoRegister'=>'false']);
                $query=['boxId'=>$box]+$query;
                return match($operation) {
                    'documents'=>$api->request('GET','/V3/GetDocuments',$query),
                    'original'=>$api->archiveFile('/V4/GetEntityContent',$query),
                    'pdf'=>$api->archiveFile('/GeneratePrintForm',$query),
                    default=>throw new RuntimeException('DIADOC_API_ARCHIVE_NOT_ADMITTED'),
                };
            });
        });
    }

    private static function withApiLock(Closure $work): mixed
    {
        $lock=fopen(APP_ROOT.'/private/integrations/yakovlev-diadoc-api.json.lock','c');
        if (!$lock) throw new RuntimeException('DIADOC_LOCAL_STATE');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('DIADOC_LOCAL_BUSY');
            return $work();
        } finally {
            fclose($lock);
        }
    }

    private function archiveFile(string $path,array $query): array
    {
        $url=self::API.$path.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
        [$code,,$providerCode,,$bytes,$type,$retry]=($this->exchange)('GET',$url,
            ['Authorization: Bearer '.$this->accessToken],null,16*1024*1024);
        if ($code===429) throw new RuntimeException('DIADOC_API_ARCHIVE_RATE_LIMITED');
        if ($code!==200) throw new YakovlevDiadocHttpError($code,$providerCode);
        if ($path==='/GeneratePrintForm' && $bytes==='' && $retry!==null) {
            throw new RuntimeException('DIADOC_API_PDF_PENDING');
        }
        if ($path==='/GeneratePrintForm' && !str_starts_with($bytes,'%PDF-')) {
            throw new RuntimeException('DIADOC_API_PDF_UNAVAILABLE');
        }
        return ['bytes'=>$bytes,'content_type'=>$type];
    }

    public function expenseExchange(string $inn,string $kpp,string $month): array
    {
        $this->assertExpenses();
        $seller=$this->closingSellerBox();
        return ['seller'=>$seller]+$this->closingRecipient($seller,$inn,$kpp,$month);
    }

    public function expenseDraft(string $key,array $seller,array $buyer,string $pdf,string $filename,string $number,string $date): array
    {
        $this->assertExpenses();
        if (!str_starts_with($pdf,'%PDF-') || strlen($pdf)>10*1024*1024 || !str_ends_with($filename,'.pdf')) {
            throw new RuntimeException('Для Диадока нужен PDF счёта.',409);
        }
        $receipt=$this->draft($this->receipts(),$seller,$buyer,['number'=>$number,'date'=>$date],$pdf,$key,$filename);
        $this->checkExpenseDraft($receipt,$seller,$buyer,false);
        return $receipt;
    }

    public function rollbackExpenseDraft(string $key,array $seller,array $buyer): void
    {
        $this->assertExpenses();
        $state=$this->receipts();
        $receipt=$state['drafts'][$key] ?? [];
        if (!$receipt || !empty($receipt['removed'])) return;
        if (empty($receipt['message'])) throw new RuntimeException('Сначала подтвердите результат сохранения черновика.',409);
        $this->checkExpenseDraft($receipt,$seller,$buyer,true);
        $removed=$this->removeDraft($state,$seller,$buyer,$receipt['message'],$key,strict:true,documentName:'счёта');
        if (empty($removed['removed'])) throw new RuntimeException('Диадок ещё не подтвердил удаление черновика.',409);
    }

    private function checkExpenseDraft(array $receipt,array $seller,array $buyer,bool $rollback): void
    {
        $message=$this->readDraft(['boxId'=>$seller['box'],'messageId'=>$receipt['message'],'injectEntityContent'=>'true']);
        if (!empty($message['DraftIsTransformedToMessageIdList'])) {
            throw new RuntimeException('Черновик был изменён или отправлен из Диадока. Счёт в 1С сохранён.',409);
        }
        if ($rollback && $this->absentDraft($message)) return;
        $attachments=array_filter($message['Entities'] ?? [],static fn(array $entity): bool=>($entity['EntityType'] ?? '')==='Attachment');
        if (count($attachments)!==1) throw new RuntimeException('Состав черновика изменился.',409);
        $this->assertClosingReceipt($message,$receipt,$seller,$buyer);
    }

    private function assertExpenses(): void
    {
        if (!in_array($this->journal,[APP_ROOT.self::EXPENSE_INVOICE_JOURNAL,APP_ROOT.self::EXPENSE_SECOND_INVOICE_JOURNAL],true)) {
            throw new RuntimeException('DIADOC_LOCAL_ACTION');
        }
    }

    public function closingBoxes(string $inn,string $kpp,string $month): array
    {
        $exchange=$this->closingExchange($inn,$kpp,$month);
        if ($exchange['status']!=='confirmed') {
            throw new RuntimeException('Диадок не подтвердил один действующий ящик арендатора. Проверьте обмен в Диадоке.',409);
        }
        return [$exchange['seller'],$exchange['buyer']];
    }

    public function closingExchange(string $inn,string $kpp,string $month): array
    {
        $this->assertClosing();
        $seller=$this->closingSellerBox();
        return ['seller'=>$seller]+$this->closingRecipient($seller,$inn,$kpp,$month);
    }

    private function closingSellerBox(): array
    {
        return $this->closingSeller??=$this->measure('Проверка ящика ИП Яковлева',fn()=> $this->sellerBox());
    }

    private function closingRecipient(array $seller,string $inn,string $kpp,string $month): array
    {
        $query=['myBoxId'=>$seller['box'],'counteragentStatus'=>'IsMyCounteragent','query'=>$inn];
        $possible=[];
        $unresolved=false;
        foreach ($this->closingCounteragents($query) as $match) {
            $org=$match['Organization'] ?? null;
            if (!is_array($org)) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            if (($org['Inn'] ?? null)!==$inn || ($org['Kpp'] ?? null)!==$kpp || empty($org['IsActive'])
                || !empty($org['IsTest']) || ($match['CurrentStatus'] ?? null)!=='IsMyCounteragent') continue;
            if (!preg_match('/\A[A-Za-z0-9-]{15,85}\z/D',$org['FnsParticipantId'] ?? '')) {
                $unresolved=true;
                continue;
            }
            $hasBox=false;
            foreach ($org['Boxes'] ?? [] as $box) {
                $key=self::boxId($box['BoxIdGuid'] ?? $box['BoxId'] ?? '');
                if ($key===null || $key===$seller['box']) continue;
                $hasBox=true;
                $possible[$key]=['box'=>$key,'edo'=>$org['FnsParticipantId'],'inn'=>$inn,'kpp'=>$kpp];
            }
            $unresolved=$unresolved || !$hasBox;
        }
        if (!$possible && !$unresolved) return ['status'=>'not_connected','buyer'=>null];
        if ($unresolved) return ['status'=>'ambiguous','buyer'=>null];
        if (count($possible)>1) {
            $start=new \DateTimeImmutable($month.'-01');
            $possible=array_filter($possible,function(array $buyer)use($seller,$start):bool {
                $recent=$this->request('GET','/V3/GetDocuments',['boxId'=>$seller['box'],'counteragentBoxId'=>$buyer['box'],
                    'filterCategory'=>'UniversalTransferDocument.Outbound','fromDocumentDate'=>$start->modify('-2 months')->format('d.m.Y'),
                    'toDocumentDate'=>$start->modify('-1 day')->format('d.m.Y')]);
                return !empty($recent['Documents']);
            });
        }
        return count($possible)===1 ? ['status'=>'confirmed','buyer'=>reset($possible)] : ['status'=>'ambiguous','buyer'=>null];
    }

    private function closingCounteragents(array $query): \Generator
    {
        $seen=[];
        $read=0;
        for ($page=0;$page<8;$page++) {
            $list=$this->measure('Проверка обмена с арендатором',fn()=> $this->request('GET','/V3/GetCounteragents',$query));
            $rows=$list['Counteragents'] ?? (in_array($list['TotalCount'] ?? null,[0,'0'],true) ? [] : null);
            if (!is_array($rows) || !array_is_list($rows)) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            yield from $rows;
            $read+=count($rows);
            if (count($rows)<100) {
                if (isset($list['TotalCount']) && (int)$list['TotalCount']>$read) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
                return;
            }
            $next=$rows[array_key_last($rows)]['IndexKey'] ?? null;
            if (!is_string($next) || $next==='' || isset($seen[$next])) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            $seen[$next]=true;
            $query['afterIndexKey']=$next;
        }
        throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
    }

    public function closingDraft(string $key,array $seller,array $buyer,string $xml): array
    {
        $this->assertClosing();
        $document=self::validateXml($xml,$buyer['inn'],$buyer['kpp']);
        $state=$this->receipts();
        if (!isset($state['drafts'][$key]['message'])) {
            $this->measure('Поиск дубля в исходящих Диадока',fn()=> $this->assertNoClosingDuplicate($seller['box'],$buyer['box'],$document));
        }
        $receipt=$this->draft($state,$seller,$buyer,$document,$xml,$key);
        $checked=$this->readDraft(['boxId'=>$seller['box'],'messageId'=>$receipt['message'],'entityId'=>$receipt['entity'],'injectEntityContent'=>'true']);
        $this->assertClosingReceipt($checked,$receipt,$seller,$buyer);
        return $receipt;
    }

    private function assertNoClosingDuplicate(string $sellerBox,string $buyerBox,array $document): void
    {
        // Диадок не принимает documentNumber вместе с counteragentBoxId.
        $query=['boxId'=>$sellerBox,'counteragentBoxId'=>$buyerBox,'filterCategory'=>'UniversalTransferDocument.Outbound',
            'fromDocumentDate'=>$document['date'],'toDocumentDate'=>$document['date']];
        while (true) {
            $page=$this->request('GET','/V3/GetDocuments',$query);
            $rows=$page['Documents'] ?? null;
            if (!is_array($rows)) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            foreach ($rows as $existing) {
                if (($existing['DocumentNumber'] ?? null)===$document['number']
                    && ($existing['DocumentDate'] ?? null)===$document['date'] && empty($existing['IsDeleted'])) {
                    throw new RuntimeException('УПД с этим номером и датой уже есть в исходящих Диадока.',409);
                }
            }
            if (count($rows)<100) return;
            $cursor=end($rows)['IndexKey'] ?? null;
            if (!is_string($cursor) || $cursor==='' || $cursor===($query['afterIndexKey'] ?? null)) {
                throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            }
            $query['afterIndexKey']=$cursor;
        }
    }

    public function closingDocumentStatus(array $seller,array $buyer,array $receipt,string $amount): array
    {
        $this->assertClosing();
        $messageId=self::boxId($receipt['message'] ?? null);
        $entityId=self::boxId($receipt['entity'] ?? null);
        if (!$messageId || !$entityId) throw new RuntimeException('Не сохранены идентификаторы черновика Диадока.',409);

        $seen=[];
        while (count($seen)<12 && !isset($seen[$messageId])) {
            $seen[$messageId]=true;
            $query=['boxId'=>$seller['box'],'messageId'=>$messageId,'entityId'=>$entityId,'injectEntityContent'=>'false'];
            $message=$this->readDraft($query);
            if (self::boxId($message['MessageId'] ?? null)!==$messageId
                || self::boxId($message['FromBoxId'] ?? null)!==$seller['box']
                || self::boxId($message['ToBoxId'] ?? null)!==$buyer['box']) break;
            $entities=$message['Entities'] ?? null;
            if (!is_array($entities)) break;
            $attachment=array_filter($entities,static fn($entity): bool=>is_array($entity)
                && ($entity['EntityType'] ?? null)==='Attachment' && self::boxId($entity['EntityId'] ?? null)===$entityId);
            if (count($attachment)!==1) break;

            if (($message['IsDraft'] ?? null)===true) {
                $next=$message['DraftIsTransformedToMessageIdList'] ?? [];
                if (empty($message['DraftIsRecycled']) && !$next) return ['status'=>'draft','message'=>$messageId,'entity'=>$entityId];
                if (!is_array($next) || count($next)!==1 || !($messageId=self::boxId(reset($next)))) break;
                continue;
            }

            $document=$this->request('GET','/V3/GetDocument',$query,allowed:[200,404]);
            $total=(string)($document['UniversalTransferDocumentMetadata']['Total'] ?? '');
            if (self::boxId($document['MessageId'] ?? null)!==$messageId || self::boxId($document['EntityId'] ?? null)!==$entityId
                || ($document['TypeNamedId'] ?? null)!=='UniversalTransferDocument' || !empty($document['IsDeleted'])
                || ($document['DocumentDirection'] ?? null)!=='Outbound' || empty($document['SendTimestampTicks'])
                || self::boxId($document['CounteragentBoxId'] ?? null)!==$buyer['box']
                || ($document['DocumentNumber'] ?? null)!==$receipt['number'] || ($document['DocumentDate'] ?? null)!==$receipt['date']
                || !preg_match('/\A\d+(?:\.\d{1,2})?\z/D',$total) || bccomp($total,$amount,2)!==0) break;

            $status=($document['RecipientResponseStatus'] ?? null)==='WithRecipientSignature' ? 'signed' : 'sent';
            return ['status'=>$status,'message'=>$messageId,'entity'=>$entityId];
        }

        throw new RuntimeException('Диадок не подтвердил однозначную связь с черновиком. Обновите статус после сверки документа.',409);
    }

    public function rollbackClosingDraft(string $key,array $seller,array $buyer,array $expected=[],bool $requireReceipt=false): void
    {
        $this->assertClosing();
        $state=$this->receipts();
        $receipt=$state['drafts'][$key] ?? [];
        if (($requireReceipt && !$receipt) || ($expected && (($receipt['message'] ?? null)!==($expected['message'] ?? null)
            || ($receipt['entity'] ?? null)!==($expected['entity'] ?? null) || ($receipt['sha256'] ?? null)!==($expected['sha256'] ?? null)))) {
            throw new RuntimeException('ERP не может подтвердить, какой черновик нужно удалить. Сверьте УПД в Диадоке.',409);
        }
        if (!$receipt || !empty($receipt['removed'])) return;
        if (empty($receipt['message'])) throw new RuntimeException('Диадок не подтвердил, был ли создан черновик. Документы в 1С сохранены.',409);
        $query=['boxId'=>$seller['box'],'messageId'=>$receipt['message'],'entityId'=>$receipt['entity'],'injectEntityContent'=>'true'];
        $checked=$this->readDraft($query);
        if (!empty($checked['DraftIsTransformedToMessageIdList'])) {
            throw new RuntimeException('УПД уже отправлен из Диадока. Документы в 1С сохранены.',409);
        }
        if (!$this->absentDraft($checked)) {
            $this->assertClosingReceipt($checked,$receipt,$seller,$buyer);
        } elseif (!$checked) {
            throw new RuntimeException('Диадок не подтвердил, что черновик был удалён без отправки.',409);
        }
        $deleted=$this->removeDraft($state,$seller,$buyer,$receipt['message'],$key,strict:true);
        if (empty($deleted['removed'])) throw new RuntimeException('Удаление черновика пока не подтверждено.',409);
    }

    private function assertClosing(): void
    {
        if (!in_array($this->journal,[APP_ROOT.self::CLOSING_JOURNAL,APP_ROOT.self::EXPENSE_UPD_JOURNAL,APP_ROOT.self::EXPENSE_SECOND_UPD_JOURNAL],true)) {
            throw new RuntimeException('DIADOC_LOCAL_ACTION');
        }
    }

    private function assertClosingReceipt(array $message,array $receipt,array $seller,array $buyer): void
    {
        if (($message['IsDraft'] ?? null)!==true || !empty($message['DraftIsRecycled'])
            || !empty($message['DraftIsTransformedToMessageIdList']) || self::boxId($message['MessageId'] ?? '')!==$receipt['message']
            || self::boxId($message['FromBoxId'] ?? '')!==$seller['box'] || self::boxId($message['ToBoxId'] ?? '')!==$buyer['box']) {
            throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
        }
        foreach ($message['Entities'] ?? [] as $entity) {
            if (self::boxId($entity['EntityId'] ?? '')!==$receipt['entity']) continue;
            $xml=base64_decode($entity['Content']['Data'] ?? '',true);
            if ($xml!==false && hash_equals($receipt['sha256'],hash('sha256',$xml))) return;
        }
        throw new RuntimeException('Диадок вернул другое содержимое черновика. Проверьте его перед повтором или откатом.',409);
    }

    private static function configured(?array $profile=null,?string $journal=null,?Closure $exchange=null,bool $draftOnly=false): ?self
    {
        $profile ??= Config::profile('diadoc',self::PROFILE);
        if (!self::acceptsProfile($profile)) return null;
        return new self($profile,$journal??APP_ROOT.'/private/integrations/yakovlev-diadoc-api.json',$exchange??self::http(...),$draftOnly);
    }

    public static function acceptsProfile(array $profile): bool
    {
        return ($profile['client_id']??null)===self::CLIENT
            && self::credential($profile['client_secret']??null) && self::credential($profile['refresh_token']??null);
    }

    public function reportProgress(?YakovlevTestProgress $progress): void
    {
        $this->progress = $progress;
    }

    public function receipts(): array
    {
        return self::readJournal($this->journal);
    }

    public static function productionReceipts(): array
    {
        return self::readJournal(APP_ROOT.self::PRODUCTION_JOURNAL);
    }

    private static function readJournal(string $path): array
    {
        if (is_link($path)) throw new RuntimeException('DIADOC_LOCAL_STATE');
        if (!is_file($path)) return [];
        $state = json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
        if (!is_array($state)) throw new RuntimeException('DIADOC_LOCAL_STATE');
        return $state;
    }

    public function apply(string $action,?string $xml=null,?string $selection=null): array
    {
        if (!in_array($action,['invite','status','draft','revoke','remove-draft'],true)) throw new RuntimeException('DIADOC_LOCAL_ACTION');
        if ($this->draftOnly && !in_array($action,['draft','remove-draft'],true)) {
            throw new RuntimeException('Для боевого учебного прогона доступны только действия с черновиком.',403);
        }
        $lockPath = $this->draftOnly ? APP_ROOT.'/private/integrations/yakovlev-diadoc-api.json' : $this->journal;
        $lock = fopen($lockPath.'.lock','c');
        if (!$lock) throw new RuntimeException('DIADOC_LOCAL_STATE');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('DIADOC_LOCAL_BUSY');
            $state = $this->receipts();
            $document = $action==='draft' ? self::validateXml($xml??'') : null;
            $this->measure('Авторизация в API Диадока',fn()=> $this->authorize());
            [$from,$buyer] = $this->measure('Проверка ящиков ИП Яковлева и ПЛАНЭКС',fn()=> $this->boxes());
            return match ($action) {
                'draft'=>$this->draft($state,$from,$buyer,$document,$xml),
                'remove-draft'=>$this->removeDraft($state,$from,$buyer,$selection),
                default=>$this->invitation($state,$buyer,$action,$selection),
            };
        } finally {
            fclose($lock);
        }
    }

    public static function describe(RuntimeException $error): string
    {
        return match ($error->getMessage()) {
            'DIADOC_LOCAL_AUTH','DIADOC_LOCAL_HTTP_401' => 'Контур не подтвердил вход по профилю API.',
            'DIADOC_LOCAL_SELLER' => 'В API не найден рабочий ящик ИП Яковлева для этой учётной записи.',
            'DIADOC_LOCAL_BUYER' => 'Диадок не подтвердил один ящик ООО «ПЛАНЭКС» с заданным ИНН, КПП и ID ЭДО.',
            'DIADOC_LOCAL_XML','DIADOC_LOCAL_XML_BOXES' => 'XML УПД из прогона не соответствует формату или ящикам ИП Яковлева и ООО «ПЛАНЭКС».',
            'DIADOC_LOCAL_DRAFT_CHANGED' => 'Для этого номера и даты уже использован другой XML. Сверьте черновик в Диадоке.',
            'DIADOC_LOCAL_DRAFT_STALE' => 'Указанный черновик изменился или не принадлежит этому прогону.',
            'DIADOC_LOCAL_INVITE_STALE' => 'Диадок не подтвердил, что исходящее приглашение этого прогона ещё ожидает ответа.',
            'DIADOC_LOCAL_HTTP_400' => 'Диадок отклонил данные запроса.',
            'DIADOC_LOCAL_HTTP_402' => 'Диадок сообщил, что ящику недоступна подписка API.',
            'DIADOC_LOCAL_HTTP_403' => 'Учётной записи не хватает прав в ящике Диадока.',
            'DIADOC_LOCAL_HTTP_409' => 'Диадок сообщил о конфликте. Сверьте состояние обмена.',
            'DIADOC_LOCAL_HTTP_415' => 'Диадок не поддерживает формат запроса.',
            'DIADOC_LOCAL_HTTP_429' => 'Диадок ограничил частоту запросов. Проверьте статус позже.',
            'DIADOC_LOCAL_ROUTE' => 'Сервер ERP не смог подключиться к API Диадока.',
            'DIADOC_LOCAL_NETWORK','DIADOC_LOCAL_RECEIPT' => 'Диадок не подтвердил результат. Проверьте сохранённый статус операции.',
            'DIADOC_LOCAL_BUSY' => 'Другая операция Диадока ещё выполняется.',
            default => 'Проверка Диадока завершилась ошибкой.',
        };
    }

    private function authorize(): void
    {
        [$code,$reply] = ($this->exchange)('POST',self::IDENTITY,['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type'=>'refresh_token']+array_intersect_key($this->profile,array_flip(['client_id','client_secret','refresh_token'])),
                '', '&', PHP_QUERY_RFC3986));
        if ($code!==200 || ($reply['token_type']??null)!=='Bearer' || !self::credential($reply['access_token']??null)) {
            throw new RuntimeException('DIADOC_LOCAL_AUTH');
        }
        if (self::credential($reply['refresh_token']??null) && $reply['refresh_token']!==$this->profile['refresh_token']) {
            $this->profile['refresh_token'] = $reply['refresh_token'];
            Config::saveProfile('diadoc',$this->profileReference,$this->profile);
        }
        $this->accessToken = $reply['access_token'];
    }

    private function sellerBox(): array
    {
        $organizations = $this->request('GET','/GetMyOrganizations',['autoRegister'=>'false'])['Organizations']??[];
        $from = null;
        foreach ($organizations as $org) {
            if (($org['Inn']??null)!=='390613939405' || ($org['IsTest']??false)) continue;
            foreach ($org['Boxes']??[] as $box) {
                if (self::boxId($box['BoxIdGuid']??$box['BoxId']??'')===self::SELLER_BOX) {
                    $from = ['edo'=>$org['FnsParticipantId']??'','box'=>self::SELLER_BOX];
                }
            }
        }
        if (!$from || !preg_match('/\A2BM-390613939405-[0-9-]{15,60}\z/D',$from['edo'])) throw new RuntimeException('DIADOC_LOCAL_SELLER');
        return $from;
    }

    private function boxes(): array
    {
        $from=$this->sellerBox();
        $org = $this->request('GET','/GetOrganization',['fnsParticipantId'=>self::BUYER_EDO]);
        $boxes = $org['Boxes']??[];
        if (($org['FnsParticipantId']??null)!==self::BUYER_EDO || ($org['Inn']??null)!==YakovlevTestRun::PARTY['inn']
            || ($org['Kpp']??null)!==YakovlevTestRun::PARTY['kpp'] || ($org['IsTest']??false)
            || !($org['IsActive']??false) || count($boxes)!==1 || !array_is_list($boxes)) {
            throw new RuntimeException('DIADOC_LOCAL_BUYER');
        }
        $box = self::boxId($boxes[0]['BoxIdGuid']??$boxes[0]['BoxId']??'');
        if (!$box || $box===self::SELLER_BOX) throw new RuntimeException('DIADOC_LOCAL_BUYER');
        return [$from,['box'=>$box,'edo'=>self::BUYER_EDO]];
    }

    private function invitation(array $state,array $buyer,string $action,?string $selection): array
    {
        $query = ['myBoxId'=>self::SELLER_BOX];
        $previous = $state['invitation']??[];
        if ($previous && ($previous['box']??null)!==$buyer['box']) throw new RuntimeException('DIADOC_LOCAL_BUYER');
        $relation = $query+['counteragentBoxId'=>$buyer['box']];
        $status = $this->relation($relation);
        $current = $status ? ($status['CurrentStatus']??null) : 'NotInCounteragentList';
        if ($action==='revoke') return $this->revoke($state,$relation,$status,$selection);
        $label = match ($current) {
            'IsMyCounteragent'=>'Обмен уже настроен',
            'IsInvitedByMe'=>'Приглашение отправлено, ожидаем ответа',
            'InvitesMe'=>'Получено входящее приглашение',
            'RejectsMe','IsRejectedByMe'=>'Приглашение отклонено',
            'NotInCounteragentList'=>null,
            default=>throw new RuntimeException('DIADOC_LOCAL_STATUS'),
        };
        $receipt = $previous+['box'=>$buyer['box']];
        if (!empty($receipt['revoking'])) {
            if ($current==='NotInCounteragentList') return $this->revoked($state,$receipt);
            $label = 'Диадок пока не подтвердил отзыв. Повторная отправка заблокирована';
        }
        $event = (string)($status['LastEventTimestampTicks']??'');
        if ($current==='IsInvitedByMe' && isset($receipt['task']) && $event!=='' && empty($status['InvitationDocumentId'])
            && empty($receipt['revoking'])) {
            $reply = $this->invitationTask($query,$receipt['task']);
            if (self::boxId($reply['BoxId']??'')===$buyer['box'] && empty($reply['InvitationDocumentId'])) {
                $receipt['outgoing_event'] ??= $event;
            }
        }
        $receipt['can_revoke'] = isset($receipt['outgoing_event']) && $receipt['outgoing_event']===$event
            && $current==='IsInvitedByMe' && empty($receipt['revoking']) && empty($status['InvitationDocumentId']);
        if ($label===null && isset($receipt['task'])) {
            $reply = $this->invitationTask($query,$receipt['task']);
            if ($reply && self::boxId($reply['BoxId']??'')!==$buyer['box']) throw new RuntimeException('DIADOC_LOCAL_BUYER');
            $label = !$reply ? 'Диадок обрабатывает приглашение' : 'Диадок подтвердил приглашение';
        }
        if ($label===null && ($receipt['attempted']??false)) $label = 'Диадок пока не подтвердил исход. Повторная отправка заблокирована';
        if ($label===null && $action==='invite') {
            $receipt['attempted'] = true;
            $receipt['status'] = 'Диадок пока не подтвердил исход. Повторная отправка заблокирована';
            $state['invitation'] = $receipt;
            $this->save($state);
            try {
                $reply = $this->measure('Отправка приглашения ПЛАНЭКС',fn()=> $this->request('POST','/V3/AcquireCounteragent',$query,
                    ['BoxId'=>$buyer['box']]));
            } catch (RuntimeException $error) {
                if (self::refused($error)) {
                    unset($state['invitation']['attempted']);
                    $state['invitation']['status'] = 'Диадок отклонил запрос';
                    $this->save($state);
                }
                throw $error;
            }
            $receipt['task'] = self::boxId($reply['TaskId']??'') ?: throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
            $label = 'Диадок принял запрос на приглашение';
        }
        $receipt['status'] = $label??'Обмен ещё не настроен';
        $state['invitation'] = $receipt;
        $this->save($state);
        return $receipt;
    }

    private function invitationTask(array $query,string $task): array
    {
        return $this->measure('Чтение квитанции приглашения',fn()=> $this->request('GET','/V3/AcquireCounteragentResult',
            $query+['taskId'=>$task],allowed:[200,204]));
    }

    private function relation(array $query): array
    {
        return $this->measure('Проверка статуса обмена',fn()=> $this->request('GET','/V3/GetCounteragent',$query,allowed:[200,404]));
    }

    private function revoke(array $state,array $relation,array $status,?string $selection): array
    {
        $receipt = $state['invitation']??[];
        if (!$selection || ($receipt['task']??null)!==$selection || empty($receipt['can_revoke']) || !empty($receipt['revoking'])
            || ($status['CurrentStatus']??null)!=='IsInvitedByMe' || !empty($status['InvitationDocumentId'])
            || (string)($status['LastEventTimestampTicks']??'')!==($receipt['outgoing_event']??null)) {
            throw new RuntimeException('DIADOC_LOCAL_INVITE_STALE');
        }
        $receipt['revoking'] = true;
        $receipt['can_revoke'] = false;
        $receipt['status'] = 'Диадок пока не подтвердил отзыв. Проверить обмен можно в таблице';
        $state['invitation'] = $receipt;
        $this->save($state);
        try {
            $this->measure('Отзыв исходящего приглашения',fn()=> $this->request('POST','/V2/BreakWithCounteragent',$relation,emptySuccess:true));
        } catch (RuntimeException $error) {
            if (self::refused($error)) {
                unset($receipt['revoking']);
                $receipt['can_revoke'] = true;
                $receipt['status'] = 'Диадок отклонил запрос на отзыв';
                $state['invitation'] = $receipt;
                $this->save($state);
            }
            throw $error;
        }
        $after = $this->relation($relation);
        if ($after && ($after['CurrentStatus']??null)!=='NotInCounteragentList') return $receipt;
        return $this->revoked($state,$receipt);
    }

    private function revoked(array $state,array $receipt): array
    {
        $receipt = ['box'=>$receipt['box'],'revoked_task'=>$receipt['task'],'status'=>'Приглашение отозвано'];
        $state['invitation'] = $receipt;
        $this->save($state);
        return $receipt;
    }

    private function draft(array $state,array $from,array $buyer,array $document,string $xml,?string $key=null,?string $filename=null): array
    {
        if ($filename===null && !str_starts_with($document['file'],'ON_NSCHFDOPPR_'.$buyer['edo'].'_'.$from['edo'].'_')) {
            throw new RuntimeException('DIADOC_LOCAL_XML_BOXES');
        }
        $operation = $key ?? hash('sha256',implode('|',[$from['box'],$buyer['box'],$document['number'],$document['date']]).($this->draftOnly?'|production-planex':''));
        $digest = hash('sha256',$xml);
        $previous = $state['drafts'][$operation]??[];
        if (!empty($previous['removed'])) $previous = ['generation'=>($previous['generation']??0)+1];
        $receipt = $previous+['sha256'=>$digest,'number'=>$document['number'],'date'=>$document['date']];
        if ($filename!==null) $receipt += ['seller'=>$from['box'],'buyer'=>$buyer['box'],'filename'=>$filename];
        if (($receipt['sha256'] ?? null)!==$digest || ($filename!==null &&
            [$receipt['seller'],$receipt['buyer'],$receipt['filename']]!==[$from['box'],$buyer['box'],$filename])) {
            throw new RuntimeException('DIADOC_LOCAL_DRAFT_CHANGED');
        }
        if (isset($receipt['message'])) return $receipt;
        $externalOperation = isset($receipt['generation']) ? hash('sha256',$operation.':'.$receipt['generation']) : $operation;
        unset($receipt['http_status'],$receipt['provider_code'],$receipt['provider_detail']);
        $receipt['status'] = 'Сохранение пока не подтверждено. Повторите сохранение для того же УПД';
        $state['drafts'][$operation] = $receipt;
        $state['last_draft'] = $operation;
        $this->save($state);
        $type=$filename===null ? 'UniversalTransferDocument' : 'Nonformalized';
        $attachment=['TypeNamedId'=>$type,'SignedContent'=>['Content'=>base64_encode($xml)]];
        $attachment += $filename===null ? ['Function'=>'СЧФДОП','Version'=>'utd970_05_03_01']
            : ['Metadata'=>[['Key'=>'FileName','Value'=>$filename]]];
        $payload = ['FromBoxId'=>$from['box'],'ToBoxId'=>$buyer['box'],'IsDraft'=>true,'StrictDraftValidation'=>true,
            'DocumentAttachments'=>[$attachment]];
        try {
            $message = $this->measure($filename===null ? 'Сохранение УПД в черновиках' : 'Сохранение PDF счёта в черновиках',
                fn()=> $this->request('POST','/V3/PostMessage',
                ['operationId'=>$externalOperation],$payload));
        } catch (RuntimeException $error) {
            if (self::refused($error)) {
                if (!isset($previous['sha256'])) {
                    unset($receipt['sha256']);
                    $receipt['status'] = self::describe($error);
                }
                if ($error instanceof YakovlevDiadocHttpError) {
                    $receipt['http_status'] = $error->getCode();
                    $receipt['provider_code'] = $error->providerCode;
                    $receipt['provider_detail'] = $error->providerDetail;
                }
                $state['drafts'][$operation] = $receipt;
                $this->save($state);
            }
            throw $error;
        }
        if (($message['IsDraft']??null)!==true || self::boxId($message['FromBoxId']??'')!==$from['box']
            || self::boxId($message['ToBoxId']??'')!==$buyer['box']) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
        $receipt['message'] = self::boxId($message['MessageId']??'') ?: throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
        foreach ($message['Entities']??[] as $entity) {
            if (($entity['EntityType']??null)==='Attachment'
                && ($entity['DocumentInfo']['TypeNamedId']??$entity['AttachmentType']??null)===$type) {
                $receipt['entity'] = self::boxId($entity['EntityId']??'');
            }
        }
        if (empty($receipt['entity'])) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
        $receipt['status'] = 'УПД сохранён в черновиках Диадока';
        $state['drafts'][$operation] = $receipt;
        $this->save($state);
        return $receipt;
    }

    private function removeDraft(array $state,array $from,array $buyer,?string $selection,?string $key=null,bool $strict=false,
        string $documentName='УПД'): array
    {
        $operation = $key ?? $state['last_draft'] ?? '';
        $receipt = $state['drafts'][$operation]??[];
        if (!$selection || ($receipt['message']??null)!==$selection || empty($receipt['entity'])) {
            throw new RuntimeException('DIADOC_LOCAL_DRAFT_STALE');
        }
        if (!empty($receipt['removed'])) return $receipt;
        $query = ['boxId'=>$from['box'],'messageId'=>$selection];
        $draft = $this->readDraft($query);
        if ($strict && !empty($draft['DraftIsTransformedToMessageIdList'])) {
            throw new RuntimeException('Черновик был изменён или отправлен из Диадока. Счёт в 1С сохранён.',409);
        }
        if (!$this->absentDraft($draft)) {
            $attachments = array_values(array_filter($draft['Entities']??[],static fn(array $entity): bool=>($entity['EntityType']??null)==='Attachment'));
            if (($draft['IsDraft']??null)!==true || self::boxId($draft['MessageId']??'')!==$selection
                || self::boxId($draft['FromBoxId']??'')!==$from['box'] || self::boxId($draft['ToBoxId']??'')!==$buyer['box']
                || count($attachments)!==1 || self::boxId($attachments[0]['EntityId']??'')!==$receipt['entity']) {
                throw new RuntimeException('DIADOC_LOCAL_DRAFT_STALE');
            }
            $receipt['status'] = 'Диадок пока не подтвердил удаление черновика';
            $state['drafts'][$operation] = $receipt;
            $this->save($state);
            $this->measure('Удаление черновика '.$documentName.' в Диадоке',fn()=> $this->request('POST','/RecycleDraft',
                ['boxId'=>$from['box'],'draftId'=>$selection],allowed:[200,404,409],emptySuccess:true));
            $after=$this->readDraft($query);
            if ($strict && !empty($after['DraftIsTransformedToMessageIdList'])) {
                throw new RuntimeException('Черновик был изменён или отправлен из Диадока. Счёт в 1С сохранён.',409);
            }
            if (!$this->absentDraft($after)) return $receipt;
        }
        $receipt['status'] = 'Черновик '.$documentName.' удалён из Диадока';
        $receipt['removed'] = true;
        $state['drafts'][$operation] = $receipt;
        $this->save($state);
        return $receipt;
    }

    private function readDraft(array $query): array
    {
        return $this->measure('Проверка черновика в Диадоке',fn()=> $this->request('GET','/V6/GetMessage',$query,allowed:[200,404]));
    }

    private function absentDraft(array $draft): bool
    {
        return !$draft || (($draft['IsDraft']??null)===true && ($draft['DraftIsRecycled']??null)===true);
    }

    private static function refused(RuntimeException $error): bool
    {
        return in_array($error->getCode(),[400,401,402,403,405,409,415,429],true);
    }

    private static function validateXml(string $xml,string $buyerInn=YakovlevTestRun::PARTY['inn'],string $buyerKpp=YakovlevTestRun::PARTY['kpp']): array
    {
        $dom = new DOMDocument();
        if ($xml==='' || strlen($xml)>self::XML_LIMIT || !@$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype) {
            throw new RuntimeException('DIADOC_LOCAL_XML');
        }
        $path = new DOMXPath($dom);
        $root = $dom->documentElement;
        $titles = $path->query('/Файл/Документ');
        $invoices = $path->query('/Файл/Документ/СвСчФакт');
        if ($titles->length!==1 || $invoices->length!==1) throw new RuntimeException('DIADOC_LOCAL_XML');
        $title = $titles->item(0);
        $doc = $invoices->item(0);
        $file = $root->getAttribute('ИдФайл');
        $number = $doc->getAttribute('НомерДок');
        $date = $doc->getAttribute('ДатаДок');
        if ($root->getAttribute('ВерсФорм')!=='5.03' || $title->getAttribute('Функция')!=='СЧФДОП'
            || $title->getAttribute('КНД')!=='1115131' || !preg_match('/\AON_NSCHFDOPPR_[A-Za-z0-9_-]{1,240}\z/D',$file)
            || $number==='' || mb_strlen($number)>50 || !preg_match('/\A\d{2}\.\d{2}\.\d{4}\z/D',$date)
            || $path->evaluate('string(СвПрод/ИдСв/СвИП/@ИННФЛ)',$doc)!=='390613939405'
            || $path->evaluate('string(СвПокуп/ИдСв/СвЮЛУч/@ИННЮЛ)',$doc)!==$buyerInn
            || $path->evaluate('string(СвПокуп/ИдСв/СвЮЛУч/@КПП)',$doc)!==$buyerKpp) {
            throw new RuntimeException('DIADOC_LOCAL_XML');
        }
        return ['file'=>$file,'number'=>$number,'date'=>$date];
    }

    private function request(string $method,string $path,array $query=[],?array $body=null,array $allowed=[200],bool $emptySuccess=false,int $responseLimit=4194304): array
    {
        $headers = ['Accept: application/json','Authorization: Bearer '.$this->accessToken];
        if ($body!==null) $headers[] = 'Content-Type: application/json; charset=utf-8';
        $url = self::API.$path.($query ? '?'.http_build_query($query,'','&',PHP_QUERY_RFC3986) : '');
        $response = ($this->exchange)($method,$url,$headers,$body===null ? null : Support::json($body),$responseLimit);
        [$code,$reply] = $response;
        if (!in_array($code,$allowed,true)) throw new YakovlevDiadocHttpError($code,$response[2]??null,$response[3]??null);
        if ($emptySuccess || in_array($code,[204,404],true)) return [];
        if (!is_array($reply) || !$reply) throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
        return $reply;
    }

    private function save(array $state): void
    {
        $bytes = Support::json($state);
        $tmp = $this->journal.'.tmp';
        if (file_put_contents($tmp,$bytes)!==strlen($bytes) || !rename($tmp,$this->journal)) {
            throw new RuntimeException('DIADOC_LOCAL_STATE');
        }
    }

    private function measure(string $label,Closure $step): mixed
    {
        return $this->progress ? $this->progress->measure($label,$step) : $step();
    }

    private static function credential(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/\A[\x21-\x7e]{1,4096}\z/D',$value);
    }

    private static function boxId(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        if (preg_match('/\A([0-9a-f]{8})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{12})@diadoc\.ru\z/iD',$value,$m)) {
            $value = implode('-',array_slice($m,1));
        }
        return preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD',$value) ? strtolower($value) : null;
    }

    private static function http(string $method,string $url,array $headers,?string $body,int $responseLimit=4194304): array
    {
        $handle = curl_init($url);
        $bytes = '';
        $providerCode = null;
        $retryAfter = null;
        $options = [CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>8,
            CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line) use (&$providerCode,&$retryAfter): int {
                $prefix = 'X-Diadoc-ErrorCode:';
                if (str_starts_with($line,'HTTP/')) [$providerCode,$retryAfter]=[null,null];
                elseif (strncasecmp($line,$prefix,strlen($prefix))===0) $providerCode = trim(substr($line,strlen($prefix)));
                elseif (strncasecmp($line,'Retry-After:',12)===0) $retryAfter=trim(substr($line,12));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $data) use (&$bytes,$responseLimit): int {
                if (strlen($bytes)+strlen($data)>$responseLimit) return 0;
                $bytes .= $data;
                return strlen($data);
            }];
        if (getenv('APP_STAND')==='ui') {
            try {
                $options += CabinetNetwork::yakovlevDiadocOptions((string)parse_url($url,PHP_URL_HOST));
            } catch (\RuntimeException | \JsonException) {
                throw new RuntimeException('DIADOC_LOCAL_ROUTE');
            }
        }
        if ($body!==null) $options[CURLOPT_POSTFIELDS] = $body;
        if ($ca = Support::caFile()) $options[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($handle,$options);
        if (!curl_exec($handle)) throw new RuntimeException('DIADOC_LOCAL_NETWORK');
        $status = curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
        $reply = json_decode($bytes,true);
        $detail = null;
        if ($status>=400 && $status<500 && $method==='POST' && parse_url($url,PHP_URL_PATH)==='/V3/PostMessage') {
            $message = $reply['Message']??$reply['message']??$reply['ErrorDescription']??$reply['error_description']??$reply['error']??null;
            $type = curl_getinfo($handle,CURLINFO_CONTENT_TYPE);
            $detail = is_string($message) ? $message : (str_starts_with(strtolower((string)$type),'text/plain') ? $bytes : null);
        }
        return [$status,$reply,$providerCode,$detail,$bytes,(string)curl_getinfo($handle,CURLINFO_CONTENT_TYPE),$retryAfter];
    }
}
