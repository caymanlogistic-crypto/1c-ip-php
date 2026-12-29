<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\DB;
use Closure;
use Modules\Rental\{Controller, Documents, Importer, InvoiceDocument, UpdEvidence, UpdReleaseBasis};
use RuntimeException;

/** Operates only on the two new 1C references allocated to the release intent. */
final class YakovlevClosingDocuments
{
    public const NO_EXCHANGE='В Диадоке нет действующего обмена с контрагентом по ИНН и КПП.';

    public function __construct(
        private readonly YakovlevSandbox $onec,
        private readonly ?Closure $diadoc=null,
        private readonly ?YakovlevTestProgress $progress=null
    ) {}

    public function issue(array &$intent,array $invoice,Closure $persist): void
    {
        $basis=$intent['basis'];
        $variableExpense=!empty($intent['expense_contract']);
        if (!isset($intent['case'])) {
            if ($variableExpense) throw new \InvalidArgumentException('ONEC_EXPENSE_UPD_CASE');
            $intent['case']=$this->preflight($intent,$invoice);
            $persist($intent);
        }
        $case=$intent['case'];
        $expected=self::saleBody($case['sale_body']);
        $expected[YakovlevClosingSale::WITHOUT_VAT]=false;
        $sale=$this->onec->get('sale',$intent['sale']);
        if ($variableExpense
            && ($expected[YakovlevClosingSale::ADVANCE_METHOD] ?? null)!==YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES) {
            $expected[YakovlevClosingSale::ADVANCE_METHOD]=YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES;
            if ($sale) $this->verifiedSale($sale,$expected,$variableExpense);
            $intent['case']['sale_body']=OnecMapping::json($expected);
            $persist($intent);
        }
        if (!$sale) {
            foreach ($this->onec->closingDocuments('sale',$basis['contract'],$intent['month'],$intent['date']) as $existing) {
                if (YakovlevClosingSale::duplicate($existing,$basis,exactInvoice:$variableExpense)) {
                    throw new RuntimeException($variableExpense
                        ? 'В 1С уже есть реализация по этому счёту или месяцу. Сверьте её перед выпуском.'
                        : $this->existingDocumentMessage($intent,$existing),409);
                }
            }
            self::stage($intent,$persist,'Реализация в 1С');
            $this->onec->create('sale',$expected);
            $sale=$this->onec->get('sale',$intent['sale']);
        }
        $sale=$this->verifiedSale($sale,$expected,$variableExpense);
        if (!$sale['Posted']) {
            self::stage($intent,$persist,'Проведение реализации');
            $this->onec->setSalePosted($intent['sale'],true);
            $sale=$this->verifiedSale($this->onec->get('sale',$intent['sale']),$expected,$variableExpense);
        }
        if (!$sale['Posted']) throw new RuntimeException('1С не подтвердила проведение реализации.',409);
        if (($sale['ЭтоУниверсальныйДокумент'] ?? null)!==true) {
            self::stage($intent,$persist,'Признак УПД в 1С');
            $this->onec->setUniversal($intent['sale'],$sale['DataVersion'] ?? '',true);
            $sale=$this->verifiedSale($this->onec->get('sale',$intent['sale']),$expected,$variableExpense);
        }
        if (($sale['ЭтоУниверсальныйДокумент'] ?? null)!==true || !$sale['Posted']) throw new RuntimeException('1С не подтвердила режим УПД.',409);
        if ($variableExpense) $this->progress?->note('Реализация № '.$sale['Number'],'Проведена в 1С.');

        $record=$this->issued($intent,verifyVatMode:true);
        if (!$record) {
            $totals=['gross'=>$basis['amount'],'vat'=>$basis['tax']];
            self::stage($intent,$persist,'Счёт-фактура в 1С');
            $this->onec->create('upd',YakovlevSandboxUpd::body($sale,$totals,$intent['upd'],withoutVat:false));
            $record=$this->issued($intent,verifyVatMode:true);
        }
        if (!$record) throw new RuntimeException('1С ещё не подтвердила создание счёта-фактуры. Проверьте статус строки.',409);
        if (!$record['Posted']) {
            self::stage($intent,$persist,'Проведение счёта-фактуры');
            $this->onec->postReferenceIssued($intent['upd']);
            $record=$this->issued($intent,verifyVatMode:true);
        }
        if (!$record || !$record['Posted']) throw new RuntimeException('1С не подтвердила проведение счёта-фактуры.',409);

        $intent['number']=$record['Number'];
        if ($variableExpense) $this->progress?->note('УПД № '.$record['Number'],'Проведён в 1С.');
        if (!empty($case['without_edo'])) {
            $intent['state']='onec_only';
            $intent['edo_reason']=!empty($intent['manual_pdf']) ? 'PDF УПД из 1С передать вручную.' : self::NO_EXCHANGE;
            self::stage($intent,$persist,'УПД проведён в 1С');
            return;
        }
        if (!isset($intent['xml_path'])) {
            $intent['formed']=(new \DateTimeImmutable())->format(DATE_ATOM);
            $xml=YakovlevReferenceDocuments::closingUpd($intent,$record,$sale,$case);
            $intent['xml_path']=Config::store()->put('records',$xml);
            $intent['xml_sha']=hash('sha256',$xml);
        } else {
            $xml=Config::store()->read($intent['xml_path'],$intent['xml_sha']);
        }
        self::stage($intent,$persist,'Черновик Диадока');
        $intent['draft']=$this->withDiadoc($intent['month'],function(YakovlevDiadocApi $api)use($intent,$case,$xml):array {
            [$seller,$buyer]=$api->closingBoxes($case['buyer']['inn'],$case['buyer']['kpp'],$intent['month']);
            if (Importer::canonicalJson([$seller,$buyer])!==Importer::canonicalJson($case['boxes'])) {
                throw new RuntimeException('Ящик арендатора изменился. Сверьте реквизиты перед повтором.',409);
            }
            return $api->closingDraft($intent['operation'],$seller,$buyer,$xml);
        });
        $intent['state']='saved';
        $intent['was_saved']=true;
        self::stage($intent,$persist,'Черновик в Диадоке подтверждён');
    }

    public function rollback(array &$intent,Closure $persist): void
    {
        $variableExpense=!empty($intent['expense_contract']);
        if (isset($intent['case'])) {
            $expected=self::saleBody($intent['case']['sale_body']);
            // Rollback verifies the original document without relying on VAT mode.
            unset($expected[YakovlevClosingSale::WITHOUT_VAT]);
            $sale=$this->onec->get('sale',$intent['sale']);
            if ($variableExpense
                && ($expected[YakovlevClosingSale::ADVANCE_METHOD] ?? null)==='Автоматически'
                && ($sale[YakovlevClosingSale::ADVANCE_METHOD] ?? null)===YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES) {
                $expected[YakovlevClosingSale::ADVANCE_METHOD]=YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES;
            }
            if ($sale) $sale=$this->verifiedSale($sale,$expected,$variableExpense);
            $record=$this->issued($intent);
            if (isset($intent['xml_path']) || !empty($intent['was_saved'])) {
                self::stage($intent,$persist,'Удаление черновика Диадока');
                [$seller,$buyer]=$intent['case']['boxes'];
                $this->withDiadoc($intent['month'],fn(YakovlevDiadocApi $api)=>
                    $api->rollbackClosingDraft($intent['operation'],$seller,$buyer,$intent['draft'] ?? [],
                        requireReceipt:!empty($intent['was_saved'])));
                if ($variableExpense) $this->progress?->note('Черновик УПД в Диадоке','Активного черновика нет.');
            } elseif ($variableExpense) {
                $this->progress?->note('Черновик УПД в Диадоке','Черновик не создавался.');
            }
            if ($sale && !empty($sale['ЭтоУниверсальныйДокумент'])) {
                self::stage($intent,$persist,'Снятие признака УПД');
                $this->onec->setUniversal($intent['sale'],$sale['DataVersion'] ?? '',false);
                $sale=$this->verifiedSale($this->onec->get('sale',$intent['sale']),$expected,$variableExpense);
                if (($sale['ЭтоУниверсальныйДокумент'] ?? null)!==false) throw new RuntimeException('1С не подтвердила снятие признака УПД.',409);
            }
            if ($record=$this->issued($intent)) {
                self::stage($intent,$persist,'Удаление счёта-фактуры 1С');
                if ($record['Posted']) $this->onec->unpostIssued($intent['upd']);
                $record=$this->issued($intent);
                if ($record && $record['Posted']) throw new RuntimeException('1С не подтвердила снятие проведения счёта-фактуры.',409);
                if ($record) $this->onec->delete('upd',$intent['upd'],$record['DataVersion'] ?? '');
            }
            if ($variableExpense) $this->progress?->note('Счёт-фактура','В 1С отсутствует.');
            if ($sale) {
                self::stage($intent,$persist,'Удаление реализации 1С');
                if ($sale['Posted']) $this->onec->setSalePosted($intent['sale'],false);
                $sale=$this->verifiedSale($this->onec->get('sale',$intent['sale']),$expected,$variableExpense);
                if ($sale['Posted']) throw new RuntimeException('1С не подтвердила снятие проведения реализации.',409);
                $this->onec->delete('sale',$intent['sale'],$sale['DataVersion'] ?? '');
            }
            if ($variableExpense) $this->progress?->note('Реализация','В 1С отсутствует.');
        }
        $intent['state']='rolled_back';
        self::stage($intent,$persist,match (true) {
            $variableExpense=>'УПД откачен',
            ($intent['mode'] ?? null)==='batch'=>'Массовый выпуск отменён по счёту',
            default=>'Пробный выпуск откачен',
        });
    }

    private function preflight(array $intent,array $invoice): array
    {
        $basis=$intent['basis'];
        $source=$this->onec->get('invoice',$basis['ref']);
        $additional=isset($basis['rent_supplement'])
            ? $this->onec->get('invoice',$basis['rent_supplement']['reference']) : null;
        UpdReleaseBasis::assertInvoiceUnchanged($source ?? [],$basis,$invoice,$intent['month'],$additional);
        return $this->prepare($intent,$source,(int)$invoice['party_id']);
    }

    public function prepareExpense(array $intent,array $source,int $partyId,array $payee,array $historicContracts): array
    {
        if (empty($intent['expense_contract']) || $source['Ref_Key']!==$intent['basis']['ref']) {
            throw new \InvalidArgumentException('ONEC_EXPENSE_UPD_BASIS');
        }
        return $this->prepare($intent,$source,$partyId,$payee,$historicContracts);
    }

    private function prepare(array $intent,array $source,int $partyId,?array $payee=null,array $historicContracts=[]): array
    {
        $basis=$intent['basis'];
        $legal=$this->onec->get('contract',$basis['contract']);
        $currency=$source['ВалютаДокумента_Key'];
        if (!$legal || !OnecMapping::referenceFlags(OnecMapping::REFS['contract'],$legal)
            || !OnecMapping::customerContract($legal,OnecMapping::ORGANIZATION,$basis['party'],$currency,allowClosed:$payee!==null)
            || ($this->onec->get('currency',$currency)['Code'] ?? null)!=='643') {
            throw new RuntimeException('1С не подтвердила договор арендатора или расчёты в рублях.',409);
        }
        $contractNumber=trim((string)($legal['Номер'] ?? ''));
        $contractDate=substr((string)($legal['Дата'] ?? ''),0,10);
        if ($contractNumber==='' || $contractDate==='0001-01-01' || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$contractDate)
            || $contractDate>$intent['date']) {
            throw new RuntimeException('В договоре 1С требуется подтвердить номер и дату.',409);
        }
        $buyer=$this->buyer($basis['party'],$partyId);
        $manual=!empty($intent['manual_pdf']);
        $exchange=$manual ? ['status'=>'not_connected','buyer'=>null] : $this->withDiadoc($intent['month'],fn(YakovlevDiadocApi $api):array=>
            $api->closingExchange($buyer['inn'],$buyer['kpp'],$intent['month']));
        if ($exchange['status']==='ambiguous') {
            throw new RuntimeException('Диадок не подтвердил один действующий ящик арендатора. Проверьте обмен в Диадоке.',409);
        }
        $sellerBox=$exchange['seller'] ?? null;
        $buyerBox=$exchange['buyer'];
        $seller=$this->onec->reference['rent']['seller'] ?? [];
        if (!$seller || (!$manual && ($seller['edo'] ?? null)!==$sellerBox['edo'])) throw new RuntimeException('Реквизиты продавца расходятся с ящиком Диадока.',409);
        if ($payee!==null) {
            if ($seller['inn']!==$payee['inn']) throw new RuntimeException('ИНН ИП в счёте расходится с реквизитами УПД.',409);
            $bank=$payee['bankDetails'];
            $seller['bank']=['name'=>$bank['bank'],'bik'=>$bank['bik'],'account'=>$bank['account'],
                'correspondent'=>$bank['correspondent_account']];
        }
        if ($buyerBox) $buyer['edo']=$buyerBox['edo'];
        $samples=[];
        $items=$history=[];
        $lines=[];
        $xmlLines=[];
        foreach ($basis['lines'] as $line) {
            $itemId=$line['item'];
            if (!isset($items[$itemId])) {
                $samples[$itemId]=$this->onec->closingSample($itemId) ?? [];
                if (!$samples[$itemId] && $payee!==null) {
                    $samples[$itemId]=$this->expenseSample($intent,$itemId,$currency,$historicContracts,$history);
                }
                $item=$this->onec->get('item',$itemId);
                $unit=$this->onec->get('unit',OnecMapping::guid($item['ЕдиницаИзмерения_Key'] ?? null));
                $unitCode=(string)($unit['Code'] ?? '');
                if ($payee!==null && in_array($unitCode,['1','0000'],true)
                    && mb_strtolower(trim((string)($unit['Description'] ?? '')))==='гкал') {
                    $unitCode='233';
                }
                if (!$item || !OnecMapping::referenceFlags(OnecMapping::REFS['item'],$item) || ($item['Услуга'] ?? null)!==true
                    || !in_array($unitCode,['055','113','233','245','0000','362','796'],true) || empty($item['Code'])) {
                    throw new RuntimeException('В 1С требуется подтвердить код и единицу измерения услуги.',409);
                }
                $items[$itemId]=['code'=>$item['Code'],'unit'=>$unitCode];
            }
            $format=$items[$itemId];
            $price=$basis['includesTax'] ? bcdiv($line['net'],$line['quantity'],8) : $line['price'];
            $lines[]=array_replace($line,['unit'=>$format['unit'],'price'=>$price]);
            $xmlLines[]=['code'=>$format['code']];
        }
        $saleBody=OnecMapping::json(YakovlevClosingSale::body($intent,$basis,$source,$samples));
        $reference=['contract_number'=>$contractNumber,'contract_date'=>$contractDate,'lines'=>$xmlLines,'rent'=>compact('seller','buyer')];
        return ['sale_body'=>$saleBody,'buyer'=>$buyer,'boxes'=>$buyerBox ? [$sellerBox,$buyerBox] : null,
            'without_edo'=>$exchange['status']==='not_connected','reference'=>$reference,'lines'=>$lines];
    }

    private function expenseSample(array $intent,string $item,string $currency,array $contracts,array &$history): array
    {
        $own=$intent['basis']['contract'];
        $previous=(new \DateTimeImmutable($intent['month'].'-01'))->modify('-1 month')->format('Y-m');
        $matches=[];
        foreach (array_unique([$own,...$contracts]) as $contract) {
            $history[$contract] ??= $this->onec->closingDocuments('sale',$contract,$previous);
            foreach ($history[$contract] as $sale) {
                if (substr($sale['Date'] ?? '',0,10)>=$intent['date']) continue;
                foreach (YakovlevClosingSale::accountingTemplates($sale,$item,$currency) as $key=>$template) {
                    $matches[$key]=$sale;
                }
            }
            if ($contract===$own && count($matches)===1) return reset($matches);
        }
        return count($matches)===1 ? reset($matches) : [];
    }

    private function buyer(string $ref,int $partyId): array
    {
        $live=$this->onec->get('party',$ref);
        $db=DB::pdo();
        $q=$db->prepare('SELECT inn,kpp,address,legal_address FROM parties WHERE id=?');
        $q->execute([$partyId]);
        $stored=$q->fetch();
        $inn=trim((string)($live['ИНН'] ?? ''));
        $kpp=trim((string)($live['КПП'] ?? ''));
        $name=trim((string)($live['НаименованиеПолное'] ?? ''));
        $address=trim((string)(($stored['legal_address'] ?? '') ?: ($stored['address'] ?? '')));
        if (!$live || !OnecMapping::referenceFlags(OnecMapping::REFS['counterparty'],$live)
            || ($live['ЮридическоеФизическоеЛицо'] ?? null)!=='ЮридическоеЛицо' || !preg_match('/^\d{10}$/D',$inn)
            || !preg_match('/^\d{9}$/D',$kpp) || !($stored && $stored['inn']===$inn && $stored['kpp']===$kpp)
            || $name==='' || $address==='') throw new RuntimeException('Сверьте ИНН, КПП, наименование и юридический адрес арендатора.',409);
        $q=$db->prepare('SELECT bank name,account,bik,correspondent_account correspondent FROM party_bank_accounts WHERE party_id=? AND operational=1');
        $q->execute([$partyId]);
        $bank=$q->fetchAll();
        $buyer=compact('inn','kpp','name','address');
        if (count($bank)===1 && preg_match('/^\d{9}$/D',$bank[0]['bik']) && preg_match('/^\d{20}$/D',$bank[0]['account'])
            && preg_match('/^\d{20}$/D',$bank[0]['correspondent']) && trim($bank[0]['name'])!=='') $buyer['bank']=$bank[0];
        return $buyer;
    }

    private static function saleBody(string $raw): array
    {
        $body=Support::decode($raw);
        foreach (['СуммаДокумента','КурсВзаиморасчетов','КратностьВзаиморасчетов'] as $field) $body[$field]=new OnecNumber((string)$body[$field]);
        foreach ($body['Услуги'] as &$line) {
            foreach (['Количество','Цена','Сумма','СуммаНДС'] as $field) $line[$field]=new OnecNumber((string)$line[$field]);
        }
        return $body;
    }

    private function verifiedSale(?array $row,array $expected,bool $variableExpense): array
    {
        if ($row && ($expected[YakovlevClosingSale::ADVANCE_METHOD] ?? null)===YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES
            && ($row[YakovlevClosingSale::ADVANCE_METHOD] ?? null)!==YakovlevClosingSale::DO_NOT_OFFSET_ADVANCES) {
            throw new RuntimeException('В реализации по переменной части в 1С выберите «Аванс не зачитывается». Затем продолжите выпуск.',409);
        }
        if (!$row || !YakovlevClosingSale::verify($row,$expected,$variableExpense)) throw new RuntimeException('Данные реализации в 1С отличаются от сохранённых в ERP. Проверьте реализацию перед продолжением.',409);
        if (array_key_exists(YakovlevClosingSale::WITHOUT_VAT,$expected)
            && ($row[YakovlevClosingSale::WITHOUT_VAT] ?? null)!==$expected[YakovlevClosingSale::WITHOUT_VAT]) {
            throw new RuntimeException('1С не подтвердила учёт НДС в реализации. Проверьте режим НДС в 1С.',409);
        }
        return $row;
    }

    private function existingDocumentMessage(array $intent,array $sale): string
    {
        $posted=$sale['Posted'] ?? null;
        if ($posted===true && ($sale['ЭтоУниверсальныйДокумент'] ?? null)===true) {
            $basis=$intent['basis'];
            try {
                $issued=$this->onec->closingDocuments('upd',$basis['contract'],$intent['month'],$intent['date']);
            } catch (RuntimeException) {
                $issued=[];
            }
            foreach ($issued as $document) {
                if (($document['Posted'] ?? null)===true && ($document['DeletionMark'] ?? null)===false
                    && ($document['Организация_Key'] ?? null)===OnecMapping::ORGANIZATION
                    && ($document['Контрагент_Key'] ?? null)===$basis['party']
                    && ($document['ДоговорКонтрагента_Key'] ?? null)===$basis['contract']
                    && ($document['ВидСчетаФактуры'] ?? null)==='НаРеализацию'
                    && !empty($sale['Ref_Key']) && YakovlevSandboxUpd::hasSaleBasis($document,$sale['Ref_Key'])) {
                    return 'УПД уже оформлен в 1С'.self::documentDetails($document).'.';
                }
            }
        }
        $message=match ($posted) {
            true=>'В 1С уже проведена реализация',
            false=>'В 1С уже сохранена непроведённая реализация',
            default=>'В 1С уже найдена реализация',
        };
        return $message.self::documentDetails($sale).'. Сверьте этот документ перед выпуском УПД.';
    }

    private static function documentDetails(array $document): string
    {
        $number=trim((string)($document['Number'] ?? ''));
        $date=substr((string)($document['Date'] ?? ''),0,10);
        $total=$document['СуммаДокумента'] ?? null;
        $amount=is_string($total) || is_int($total) ? UpdEvidence::money((string)$total) : null;
        return ($number==='' ? '' : ' № '.InvoiceDocument::number($number))
            .(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) ? ' от '.Documents::dateText($date) : '')
            .($amount===null ? '' : ' на '.Controller::money($amount));
    }

    private function issued(array $intent,bool $verifyVatMode=false): ?array
    {
        $basis=$intent['basis'];
        $found=$this->onec->get('upd',$intent['upd']);
        foreach ($this->onec->closingDocuments('upd',$basis['contract'],$intent['month'],$intent['date']) as $row) {
            if ($row['Ref_Key']===$intent['upd']) continue;
            foreach ([$row,...($row['ДокументыОснования'] ?? [])] as $link) {
                if (($link['ДокументОснование'] ?? null)===$intent['sale']) {
                    throw new RuntimeException('В 1С есть другой счёт-фактура по этой реализации. Сверьте его перед продолжением.',409);
                }
            }
        }
        $proof=['reference'=>['rent'=>true],'records'=>['sale'=>['id'=>$intent['sale'],'date'=>$intent['date'],
            'gross'=>$basis['amount'],'vat'=>$basis['tax']],'party'=>['id'=>$basis['party']]],'contract'=>['id'=>$basis['contract']]];
        if ($found && !YakovlevSandboxUpd::verified($proof,$found)) throw new RuntimeException('1С вернула счёт-фактуру с другим основанием или суммой.',409);
        if ($found && $verifyVatMode && ($found[YakovlevSandboxUpd::WITHOUT_VAT] ?? null)!==false) {
            throw new RuntimeException('1С не подтвердила учёт НДС в счёте-фактуре. Проверьте режим НДС в 1С.',409);
        }
        return $found;
    }

    private static function stage(array &$intent,Closure $persist,string $stage): void
    {
        $intent['stage']=$stage;
        $persist($intent);
    }

    private function withDiadoc(string $month,Closure $work): mixed
    {
        return $this->diadoc ? ($this->diadoc)($month,$work) : YakovlevDiadocApi::closing($month,$work,$this->progress);
    }
}
