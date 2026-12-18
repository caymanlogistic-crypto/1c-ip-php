<?php
declare(strict_types=1);
namespace Modules\Rental;

use Modules\Integrations\{OnecMapping,YakovlevSandbox};
use RuntimeException;

/** Fixed rent uses the item and payment details of a separately confirmed 1C reference. */
final class RentInvoiceOnec
{
    public function __construct(private readonly YakovlevSandbox $client) {}

    public function reportProgress(\Modules\Integrations\YakovlevTestProgress $progress): void
    {
        $this->client->reportProgress($progress);
    }

    public function body(array $job,array $invoice,array $print,array $rule): array
    {
        $get=fn(string $group,mixed $key): array=>$this->client->get($group,OnecMapping::guid($key)) ?? [];
        $contract=$get('contract',$rule['contract'] ?? null);
        $sample=$get('invoice',$rule['sample'] ?? null);
        $organization=$get('organization',OnecMapping::ORGANIZATION);
        $buyer=$get('party',$contract['Owner_Key'] ?? null);
        $currency=$get('currency',$sample['ВалютаДокумента_Key'] ?? null);
        $item=$get('item',$rule['item'] ?? null);
        $bank=$get('bank_account',$rule['bank_account'] ?? $sample['СтруктурнаяЕдиница_Key'] ?? null);
        $bankDirectory=$get('bank',$bank['Банк_Key'] ?? null);
        $header=$get('invoice_header',$sample['ЗаголовокСчета_Key'] ?? null);
        $recipient=$get('organization',$sample['ОрганизацияПолучатель_Key'] ?? null);
        $sampleLines=PhysicalRentScope::lines($sample);
        $sampleLine=$sampleLines[0] ?? [];
        $contractNumber=trim((string)($contract['Номер'] ?? ''));
        $contractNumber=preg_replace('/\AДоговор аренды (?:машино[-–]места?|апартаментов)\s*№\s*/u','',$contractNumber);
        $identity=$job['identity'];
        $buyerInn=(string)($buyer['ИНН'] ?? '');
        $buyerKpp=(string)($buyer['КПП'] ?? '');
        $individualWithoutInn=!empty($job['individual']) && ($buyerInn==='' || $identity['inn']==='');
        $individualProof=$individualWithoutInn && $buyerKpp==='' && $identity['kpp']===''
            && VariableExpenseInvoice::buyerMatchesInvoice($identity['name'],(string)(($buyer['НаименованиеПолное'] ?? '')?:($buyer['Description'] ?? '')),
                $job['party_ref'],$rule['contract'],$sample);
        $problem=match (true) {
            ($sample['Posted'] ?? null)!==true || ($sample['DeletionMark'] ?? null)!==false
                || ($sample['ДоговорКонтрагента_Key'] ?? null)!==($rule['sample_contract'] ?? $contract['Ref_Key'])
                || ($sample['Контрагент_Key'] ?? null)!==$job['party_ref'] || $buyer['Ref_Key']!==$job['party_ref']
                || ($sample['Организация_Key'] ?? null)!==OnecMapping::ORGANIZATION
                => 'Счёт-образец не подтверждён для выбранного договора и контрагента в 1С.',
            !$sampleLines || count($sampleLines)!==count($sample['Товары'] ?? [])+count($sample['Услуги'] ?? [])
                || array_filter($sampleLines,static fn(array $line): bool =>
                ($line['Номенклатура'] ?? $line['Номенклатура_Key'] ?? null)!==$item['Ref_Key']
                || ($line['СтавкаНДС'] ?? '')!==($sampleLine['СтавкаНДС'] ?? ''))
                || ($item['Услуга'] ?? null)!==true => 'В декабрьском счёте несколько видов начислений или ставок НДС.',
            ($currency['Code'] ?? null)!=='643'
                || !OnecMapping::customerContract($contract,OnecMapping::ORGANIZATION,$buyer['Ref_Key'],$currency['Ref_Key'])
                => 'В 1С не подтверждена связь договора с покупателем, продавцом и расчётом в рублях.',
            $contractNumber!==$job['contract_number']
                || substr((string)($contract['Дата'] ?? ''),0,10)!==$job['contract_date']
                => 'Номер или дата договора различаются в ERP и 1С.',
            ($individualWithoutInn ? !$individualProof : ($buyerInn!==$identity['inn'] || $buyerKpp!==$identity['kpp']))
                => 'ИНН или КПП покупателя различаются в ERP и 1С.',
            ($recipient['Ref_Key'] ?? null)!==OnecMapping::ORGANIZATION || ($recipient['ИНН'] ?? null)!==($print['payee']['inn'] ?? null)
                => 'Получатель платежа из счёта 1С отличается от получателя в ERP.',
            ($bank['Owner'] ?? null)!==OnecMapping::ORGANIZATION
                || ($bank['Owner_Type'] ?? null)!=='StandardODATA.Catalog_Организации'
                || ($bank['Валютный'] ?? null)!==false || ($bank['ВалютаДенежныхСредств_Key'] ?? null)!==$currency['Ref_Key']
                || !in_array(substr((string)($bank['ДатаЗакрытия'] ?? ''),0,10),['','0001-01-01'],true)
                || ($bank['НомерСчета'] ?? null)!==$print['bank']['account'] || ($bank['DeletionMark'] ?? null)!==false
                || ($bankDirectory['DeletionMark'] ?? null)!==false || ($bankDirectory['Code'] ?? null)!==$print['bank']['bik']
                || ($bankDirectory['КоррСчет'] ?? null)!==$print['bank']['correspondent_account']
                => 'Для текущего расчётного счёта ERP не подтверждены банковские реквизиты в 1С.',
            ($header['DeletionMark'] ?? null)!==false || count($print['lines'])!==1
                => 'В 1С не подтверждён заголовок счёта или состав печатной формы.',
            default=>null,
        };
        if ($problem!==null) throw new RuntimeException($problem,409);
        $sourceLine=$print['lines'][0];
        $description='Арендная плата по договору № '.$job['contract_number'].' от '.Documents::dateText($job['contract_date'])
            .' за период с '.Documents::dateText($job['coverage']['start_date'])
            .' по '.Documents::dateText($job['coverage']['end_date']);
        $vatCode=$sampleLine['СтавкаНДС'] ?? '';
        $mapping=OnecMapping::profile([$currency['Ref_Key']=>['rate'=>'1','multiplicity'=>'1']]);
        $vatRate=$mapping['vat_rates'][$vatCode]['rate'] ?? null;
        if ($vatRate===null || bccomp($vatRate,$sourceLine['vatRate'],4)!==0) {
            throw new RuntimeException('Ставка НДС расчёта отличается от согласованного счета 1С.',409);
        }
        return OnecMapping::build('customer_invoice',[
            'organization'=>self::reference('organization',$organization),
            'counterparty'=>self::reference('counterparty',$buyer),
            'contract'=>self::reference('contract',$contract)+[
                'organization_key'=>$organization['Ref_Key'],'counterparty_key'=>$buyer['Ref_Key'],
            ],
            'currency'=>self::reference('currency',$currency),
            'date'=>$invoice['issued'],'prices_include_vat'=>false,
            'comment'=>'Фиксированная аренда · ERP '.$job['key'].'. Оплатить до '.Documents::dateText($invoice['due']).'.',
            'total'=>$print['gross'],'vat_total'=>$sourceLine['tax'],
            'lines'=>[[
                'item'=>self::reference('item',$item),'description'=>$description,
                'quantity'=>'1','price'=>$sourceLine['net'],'vat_code'=>$vatCode,
                'amount'=>$print['gross'],'vat_amount'=>$sourceLine['tax'],
            ]],
        ],$job['key'],$mapping)+[
            'ЗаголовокСчета_Key'=>$header['Ref_Key'],
            'СтруктурнаяЕдиница_Key'=>$bank['Ref_Key'],
            'ОрганизацияПолучатель_Key'=>$recipient['Ref_Key'],
        ];
    }

    private static function reference(string $kind,array $document): array
    {
        $type=OnecMapping::REFS[$kind];
        if (!OnecMapping::referenceFlags($type,$document) || empty($document['DataVersion'])) {
            throw new RuntimeException('1С не подтвердила действующий справочник для счёта аренды.',409);
        }
        return ['key'=>$document['Ref_Key'],'type'=>$type,'version'=>$document['DataVersion']];
    }

    public function invoice(array $body,string $state,callable $beforeCreate,callable $beforePost): array
    {
        $key=$body['Ref_Key'];
        $actual=$this->client->get('invoice',$key);
        if ($actual!==null) self::verified($body,$actual);
        if ($actual===null) {
            if ($state!=='queued') throw new RuntimeException('1С ещё не подтвердила создание счёта по ключу операции.',409);
            $beforeCreate();
            $this->client->create('invoice',$body);
            $actual=$this->client->get('invoice',$key) ?? [];
            self::verified($body,$actual);
        }
        if (!$actual['Posted']) {
            if (!in_array($state,['queued','creating'],true)) {
                throw new RuntimeException('1С ещё не подтвердила проведение счёта по ключу операции.',409);
            }
            $beforePost();
            $this->client->setReferenceInvoicePosted($key,true);
            $actual=$this->client->get('invoice',$key) ?? [];
            self::verified($body,$actual);
            if ($actual['Posted']!==true) throw new RuntimeException('1С не подтвердила проведение счёта.',409);
        }
        return ['number'=>$actual['Number'],'version'=>$actual['DataVersion']];
    }

    public function rollbackSource(array $body,?array $receipt): ?array
    {
        $key=$body['Ref_Key'];
        $actual=$this->client->get('invoice',$key);
        if ($actual===null) return null;
        self::verified($body,$actual);
        if ($receipt && (($actual['Number'] ?? null)!==$receipt['number']
            || ($actual['Posted'] && $actual['DataVersion']!==$receipt['version']))) {
            throw new RuntimeException('Счёт в 1С изменился после выпуска.',409);
        }
        if ($this->client->lookup('sale',"СчетНаОплатуПокупателю_Key eq guid'$key' and DeletionMark eq false",['Ref_Key'])) {
            throw new RuntimeException('В 1С уже есть реализация по счёту. Сначала отмените её.',409);
        }
        return $actual;
    }

    public function rollback(array $body,?array $receipt): void
    {
        $actual=$this->rollbackSource($body,$receipt);
        if (!$actual) return;
        $key=$body['Ref_Key'];
        if ($actual['Posted']) {
            $this->client->setReferenceInvoicePosted($key,false);
            $actual=$this->client->get('invoice',$key) ?? [];
            self::verified($body,$actual);
            if ($actual['Posted']) throw new RuntimeException('1С не подтвердила снятие проведения.',409);
        }
        $this->client->delete('invoice',$key,$actual['DataVersion']);
    }

    private static function verified(array $body,array $actual): void
    {
        if (!is_bool($actual['Posted'] ?? null)
            || ($actual['DeletionMark'] ?? null)!==false || !is_string($actual['Number'] ?? null) || trim($actual['Number'])===''
            || empty($actual['DataVersion']) || array_filter(['ЗаголовокСчета_Key','СтруктурнаяЕдиница_Key','ОрганизацияПолучатель_Key'],
                static fn(string $field): bool => ($actual[$field] ?? null)!==$body[$field])
            || OnecMapping::compare('customer_invoice',$body,array_replace($actual,['Posted'=>false]))) {
            throw new RuntimeException('1С вернула счёт с другими реквизитами, строками или суммой. Нужна сверка.',409);
        }
    }
}
