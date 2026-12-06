<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config,OnecMapping,YakovlevDiadocApi,YakovlevSandbox};
use PDO;
use RuntimeException;

class VariableExpenseInvoice
{
    private const PAYMENT_TERMS='Оплатить в течение пяти рабочих дней с даты получения счёта.';

    public function __construct(private PDO $db,private array $settings,private int $actor) {}

    public function prepare(array $job): array
    {
        $billing=$this->settings['billing'][$job['contract']] ?? [];
        if (($billing['basis'] ?? null)!==$job['basis'] || empty($billing['lines'])) {
            throw new RuntimeException('Для договора ещё не сверены услуги и платёжные реквизиты по актуальному расчёту.',409);
        }
        $client=$this->client($job);
        $query=$this->db->prepare('SELECT p.name,p.inn,p.kpp,p.legal_address,c.document_date FROM parties p
            JOIN contracts c ON c.party_id=p.id WHERE c.id=? AND p.id=?');
        $query->execute([$job['contract'],$job['party']]);
        $party=$query->fetch() ?: [];
        $contractKey=$this->settings['contracts'][$job['contract']] ?? $this->lookupContract($client,$job,$party);
        $contract=$client->get('contract',$contractKey);
        if (!$contract) throw new RuntimeException('Договор в 1С не найден.',409);
        $buyer=$client->get('party',OnecMapping::guid($contract['Owner_Key'] ?? null));
        $currency=$client->get('currency',OnecMapping::guid($contract['ВалютаВзаиморасчетов_Key'] ?? null));
        $organization=$client->get('organization',OnecMapping::ORGANIZATION);
        $header=$client->get('invoice_header',$this->settings['invoice_header']);
        $contractDate=Service::date((string)($party['document_date'] ?? ''));
        if (!$buyer || !$currency || !$organization || !$header
            || ($currency['Code'] ?? '')!=='643' || ($party['inn'] ?? '')==='' || $party['inn']!==($buyer['ИНН'] ?? null)
            || trim((string)($party['kpp'] ?? ''))!==trim((string)($buyer['КПП'] ?? ''))
            || !OnecMapping::customerContract($contract,$organization['Ref_Key'],$buyer['Ref_Key'],$currency['Ref_Key'],allowClosed:true)
            || trim((string)($contract['Номер'] ?? ''))!==$job['number']
            || substr((string)($contract['Дата'] ?? ''),0,10)!==$contractDate
            || ($header['DeletionMark'] ?? null)!==false || !in_array(mb_strlen($party['inn']),[10,12],true)) {
            throw new RuntimeException('Договор, контрагент или номенклатура не совпали с реквизитами 1С.',409);
        }
        foreach ($client->closingDocuments('invoice',$contractKey,VariableExpenses::MONTH) as $existing) {
            $text=(string)($existing['Комментарий'] ?? '').' '.Importer::canonicalJson($existing['Товары'] ?? []);
            if (preg_match('/переменн|\bперем[.\s]|компенсац|возмещени/iu',$text)
                && preg_match('/ноябр|2026-11/iu',$text)) {
                throw new RuntimeException('В 1С уже найден возможный счёт за ноябрь по этому договору. Сверьте его перед выпуском.',409);
            }
        }
        $description='Переменная часть арендной платы за ноябрь 2026 г. по договору № '.$job['number'];
        $items=[];
        foreach ($billing['lines'] as $entry) {
            $itemKey=OnecMapping::guid($entry['item'] ?? null);
            $items[$itemKey] ??= $client->get('item',$itemKey) ?: [];
        }
        [$lines,$units]=self::invoiceLines($billing['lines'],$items,$job['room_days'],$job['number'],$contractDate);
        $data=[
            'organization'=>self::reference('organization',$organization),'counterparty'=>self::reference('counterparty',$buyer),
            'contract'=>self::reference('contract',$contract)+['organization_key'=>$organization['Ref_Key'],'counterparty_key'=>$buyer['Ref_Key']],
            'currency'=>self::reference('currency',$currency),'date'=>date('Y-m-d'),'prices_include_vat'=>false,
            'comment'=>'Переменные расходы 2026-11 · ERP '.$job['key'],'total'=>$job['amount'],'lines'=>$lines,
        ];
        $plan=$job+['data'=>$data,'header'=>$header['Ref_Key'],'units'=>$units,
            'payer'=>array_replace($party,['name'=>(($buyer['НаименованиеПолное'] ?? '') ?: $buyer['Description'])]),
            'payee'=>self::payee($client,$billing,$organization,$currency['Ref_Key']),'description'=>$description];
        try {
            $body=$this->body($plan);
        } catch (\InvalidArgumentException $error) {
            throw new RuntimeException('Строки услуг с НДС не дают подтверждённую сумму счёта. Проверьте объёмы и тарифы.',409,$error);
        }
        InvoiceDocument::html($this->db,self::printData($plan,$body,'Проверка'));
        return $plan;
    }

    private static function payee(YakovlevSandbox $client,array $billing,array $organization,string $currency): array
    {
        $account=$client->get('bank_account',OnecMapping::guid($billing['bank_account'] ?? null));
        if (!$account || ($account['Owner'] ?? null)!==$organization['Ref_Key']
            || ($account['Owner_Type'] ?? null)!=='StandardODATA.Catalog_Организации'
            || ($account['DeletionMark'] ?? null)!==false || ($account['Валютный'] ?? null)!==false
            || ($account['ВалютаДенежныхСредств_Key'] ?? null)!==$currency
            || !in_array(substr((string)($account['ДатаЗакрытия'] ?? ''),0,10),['','0001-01-01'],true)) {
            throw new RuntimeException('1С не подтвердила действующий рублёвый счёт ИП по этому договору.',409);
        }
        $bank=$client->get('bank',OnecMapping::guid($account['Банк_Key'] ?? null));
        if (!$bank || ($bank['DeletionMark'] ?? null)!==false || empty($organization['ИНН'])
            || ($bank['Code'] ?? null)!==($billing['bik'] ?? null) || empty($billing['account_number'])
            || ($account['НомерСчета'] ?? null)!==$billing['account_number']) {
            throw new RuntimeException('1С не подтвердила банковские реквизиты ИП.',409);
        }
        return [
            'name'=>($organization['НаименованиеПолное'] ?? '') ?: ($organization['Description'] ?? ''),
            'inn'=>$organization['ИНН'],
            'legal_address'=>$billing['payee_address'] ?? '',
            'bankDetails'=>['account'=>$account['НомерСчета'] ?? '', 'bank'=>$bank['Description'] ?? '',
                'bik'=>$bank['Code'] ?? '', 'correspondent_account'=>$bank['КоррСчет'] ?? ''],
        ];
    }

    private static function invoiceLines(array $entries,array $items,array $roomDays,string $number,string $date): array
    {
        $lines=[];
        $units=[];
        $coveredRooms=[];
        foreach ($entries as $entry) {
            $room=$entry['room'] ?? '';
            $days=$roomDays[$room] ?? [];
            $item=$items[$entry['item']] ?? [];
            $name=$item['Description'] ?? '';
            $unit=trim((string)($entry['unit'] ?? ''));
            if (!$days || $days!==range($days[0],end($days)) || $name==='' || $name!==($entry['item_name'] ?? null)
                || ($item['Услуга'] ?? null)!==true || $unit==='') {
                throw new RuntimeException('Услуга в 1С, единица измерения или период аренды не совпали с расчётом.',409);
            }
            $period=$days===range(1,30) ? 'за ноябрь 2026 г.'
                : sprintf('за период с %02d.11.2026 по %02d.11.2026',$days[0],end($days));
            $lines[]=['item'=>self::reference('item',$item),'description'=>"$name по договору аренды № $number от "
                .Documents::dateText($date)." ($room) $period",
                'quantity'=>$entry['quantity'] ?? null,'price'=>$entry['tariff'] ?? null,'vat_code'=>'НДС5'];
            $units[]=$unit;
            $coveredRooms[$room]=true;
        }
        if (array_diff_key($roomDays,$coveredRooms)) {
            throw new RuntimeException('В счёте отсутствуют услуги по одному из помещений договора.',409);
        }
        return [$lines,$units];
    }

    private function client(array $job): YakovlevSandbox
    {
        return YakovlevSandbox::configuredExpense($this->settings,$job['key'],$this->actor);
    }

    private function lookupContract(YakovlevSandbox $client,array $job,array $party): string
    {
        $inn=(string)($party['inn'] ?? '');
        $kpp=(string)($party['kpp'] ?? '');
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn) || ($kpp!=='' && !preg_match('/^[0-9]{9}$/D',$kpp))) {
            throw new RuntimeException('Для поиска договора в 1С нужны ИНН и КПП арендатора из карточки.',409);
        }
        $buyers=$client->lookup('party',"DeletionMark eq false and IsFolder eq false and ИНН eq '$inn' and КПП eq '$kpp'",['Ref_Key']);
        if (count($buyers)!==1) throw new RuntimeException('В 1С не найден один контрагент с этим ИНН и КПП.',409);
        $buyer=OnecMapping::guid($buyers[0]['Ref_Key'] ?? null);
        $number=str_replace("'","''",$job['number']);
        $organization=OnecMapping::ORGANIZATION;
        $date=Service::date((string)($party['document_date'] ?? ''));
        $contracts=$client->lookup('contract',"DeletionMark eq false and Owner_Key eq guid'$buyer' and Организация_Key eq guid'$organization'"
            ." and Номер eq '$number' and Дата eq datetime'{$date}T00:00:00'",['Ref_Key']);
        if (count($contracts)!==1) throw new RuntimeException('В 1С не найден один договор с таким номером и датой.',409);
        return OnecMapping::guid($contracts[0]['Ref_Key'] ?? null);
    }

    private static function reference(string $kind,array $document): array
    {
        $type=OnecMapping::REFS[$kind];
        if (!OnecMapping::referenceFlags($type,$document) || empty($document['DataVersion'])) {
            throw new RuntimeException('Справочник 1С не подтвердил действующие реквизиты.',409);
        }
        return ['key'=>$document['Ref_Key'],'version'=>$document['DataVersion'],'type'=>$type];
    }

    private function body(array $job): array
    {
        $currency=$job['data']['currency']['key'];
        return OnecMapping::build('customer_invoice',$job['data'],$job['key'],
            OnecMapping::profile([$currency=>['rate'=>'1','multiplicity'=>'1']]))+[
                'ЗаголовокСчета_Key'=>$job['header'],
            ];
    }

    private function assertInvoice(array $row,array $body,array $job): void
    {
        foreach (['Ref_Key','Date','Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','ВалютаДокумента_Key',
            'Комментарий','ЗаголовокСчета_Key','СуммаВключаетНДС'] as $field) {
            if (($row[$field] ?? null)!==$body[$field]) throw new RuntimeException('1С вернула счёт с другими реквизитами.',409);
        }
        $lines=$row['Товары'] ?? [];
        if (count($lines)!==count($body['Товары']) || ($row['DeletionMark'] ?? null)!==false
            || empty($row['DataVersion']) || empty($row['Number'])
            || UpdEvidence::money((string)($row['СуммаДокумента'] ?? ''))!==$job['amount']) {
            throw new RuntimeException('1С не подтвердила сумму, НДС или реквизиты счёта.',409);
        }
        foreach ($body['Товары'] as $index=>$expected) {
            $line=$lines[$index] ?? [];
            foreach (['LineNumber','Номенклатура','Содержание','СтавкаНДС'] as $field) {
                if ((string)($line[$field] ?? '')!==$expected[$field]) {
                    throw new RuntimeException('1С вернула другую номенклатуру или описание услуги.',409);
                }
            }
            foreach (['Количество','Цена','Сумма','СуммаНДС'] as $field) {
                $actual=(string)($line[$field] ?? '');
                if (!preg_match('/^[0-9]+(?:\.[0-9]{1,8})?$/D',$actual)
                    || bccomp($actual,$expected[$field]->decimal,8)!==0) {
                    throw new RuntimeException('1С вернула другие объёмы, цены или НДС по услугам.',409);
                }
            }
        }
    }

    public function issue(array $job): array
    {
        $client=$this->client($job);
        $body=$this->body($job);
        $row=$client->get('invoice',$job['key']);
        if (!$row) {
            $client->create('invoice',$body);
            $row=$client->get('invoice',$job['key']);
        }
        $this->assertInvoice($row ?? [],$body,$job);
        if (($row['Posted'] ?? null)!==true) {
            $client->setReferenceInvoicePosted($job['key'],true);
            $row=$client->get('invoice',$job['key']);
            $this->assertInvoice($row ?? [],$body,$job);
            if (($row['Posted'] ?? null)!==true) throw new RuntimeException('1С не подтвердила проведение счёта.',409);
        }
        return ['number'=>$row['Number'],'version'=>$row['DataVersion'],'date'=>$job['data']['date']];
    }

    private static function printData(array $job,array $body,string $number): array
    {
        $lines=[];
        foreach ($body['Товары'] as $index=>$line) {
            $lines[]=['description'=>$line['Содержание'],'quantity'=>$line['Количество']->decimal,
                'unit'=>$job['units'][$index],'netPrice'=>$line['Цена']->decimal,'netAmount'=>$line['Сумма']->decimal,
                'vatRate'=>'5','vatAmount'=>$line['СуммаНДС']->decimal];
        }
        return ['contract_id'=>$job['contract'],'issued'=>$job['data']['date'],'number'=>$number,
            'amount'=>$job['amount'],'period'=>'Ноябрь 2026 г.','purpose'=>$job['description'],
            'source_json'=>Importer::json(['payerSnapshot'=>$job['payer'],'payeeSnapshot'=>$job['payee'],
                'printDetails'=>['number'=>$number,'issued'=>$job['data']['date'],'lines'=>$lines,
                    'paymentTerms'=>self::PAYMENT_TERMS]])];
    }

    public function draft(array $job,callable $save): array
    {
        $row=$this->client($job)->get('invoice',$job['key']);
        $this->assertInvoice($row ?? [],$this->body($job),$job);
        if ($row['DataVersion']!==$job['invoice']['version'] || ($row['Posted'] ?? null)!==true) {
            throw new RuntimeException('Счёт в 1С изменился после выпуска. Проверьте его перед созданием черновика.',409);
        }
        return YakovlevDiadocApi::expenses(function(YakovlevDiadocApi $api) use ($job,$save): array {
            if (!isset($job['exchange'])) {
                $exchange=$api->expenseExchange($job['payer']['inn'],(string)$job['payer']['kpp'],VariableExpenses::MONTH);
                if ($exchange['status']==='not_connected') return $job+['edo'=>'no_exchange'];
                if ($exchange['status']!=='confirmed') throw new RuntimeException('Диадок не подтвердил ящик получателя.',409);
                $print=self::printData($job,$this->body($job),$job['invoice']['number']);
                $pdf=Documents::renderPdf(InvoiceDocument::html($this->db,$print));
                $job['exchange']=$exchange;
                $job['pdf']=Config::store()->put('expense-invoice-pdf',$pdf);
                $job['filename']=InvoiceDocument::filename($print);
                $save($job);
            }
            $draft=$api->expenseDraft(hash('sha256',$job['key']),$job['exchange']['seller'],$job['exchange']['buyer'],
                Config::store()->read($job['pdf']),$job['filename'],$job['invoice']['number'],$job['invoice']['date']);
            return $job+['edo'=>'draft','draft'=>$draft['message']];
        });
    }

    public function rollback(array $job): void
    {
        if (!isset($job['data'])) return;
        $client=$this->client($job);
        $row=$client->get('invoice',$job['key']);
        if ($row) {
            $this->assertInvoice($row,$this->body($job),$job);
            if (($row['Posted'] ?? null)===true && isset($job['invoice']) && $row['DataVersion']!==$job['invoice']['version']) {
                throw new RuntimeException('Счёт в 1С изменился после выпуска. Проверьте его перед откатом.',409);
            }
        }
        if (isset($job['exchange'])) YakovlevDiadocApi::expenses(static function(YakovlevDiadocApi $api) use ($job): void {
            $api->rollbackExpenseDraft(hash('sha256',$job['key']),$job['exchange']['seller'],$job['exchange']['buyer']);
        });
        if (!$row) return;
        if (($row['Posted'] ?? null)===true) {
            $client->setReferenceInvoicePosted($job['key'],false);
            $row=$client->get('invoice',$job['key']);
            $this->assertInvoice($row ?? [],$this->body($job),$job);
        }
        if (($row['Posted'] ?? null)!==false) throw new RuntimeException('1С не подтвердила снятие проведения.',409);
        $client->delete('invoice',$job['key'],$row['DataVersion']);
    }
}
