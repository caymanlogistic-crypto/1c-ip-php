<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config,OnecMapping,YakovlevDiadocApi,YakovlevSandbox,YakovlevTestProgress};
use PDO;
use RuntimeException;

class VariableExpenseInvoice
{
    private const PAYMENT_TERMS='Оплатить в течение пяти рабочих дней после даты счёта.';
    private ?YakovlevTestProgress $progress=null;

    public function __construct(private PDO $db,private array $settings,private int $actor,private bool $previewOnly=false) {}

    public function reportProgress(YakovlevTestProgress $progress): void
    {
        $this->progress=$progress;
    }

    protected function step(string $label,callable $work): mixed
    {
        return $this->progress===null ? $work() : $this->progress->measure($label,$work);
    }

    public function prepare(array $job): array
    {
        $billing=$this->settings['billing'][$job['contract']] ?? [];
        $scope=VariableExpenseScope::fromInput($this->settings['type'] ?? null);
        if ($scope===VariableExpenseScope::Second || VariableExpenseInvoiceLines::templates($billing)) {
            $billing['lines']=$job['calculated_lines'] ?? [];
        } elseif (($billing['basis'] ?? null)!==$job['basis']) {
            $billing['lines']=[];
        }
        unset($job['calculated_lines']);
        if (empty($billing['lines'])) {
            throw new RuntimeException('Для договора ещё не сверены услуги и платёжные реквизиты по актуальному расчёту.',409);
        }
        if (OnecMapping::expenseInvoiceTotal($billing['lines'])!==$job['amount']) {
            throw new RuntimeException('Сумма по правилам 1С изменилась. Откройте расчёт счёта заново.',409);
        }
        $client=$this->client($job);
        $query=$this->db->prepare('SELECT p.name,p.inn,p.kpp,p.legal_address,c.document_date FROM parties p
            JOIN contracts c ON c.party_id=p.id WHERE c.id=? AND p.id=?');
        $query->execute([$job['contract'],$job['party']]);
        $party=$query->fetch() ?: [];
        $profileContract=$this->settings['contracts'][$job['contract']] ?? null;
        $contractKey=$profileContract ?? $this->lookupContract($client,$job,$party);
        $contract=$client->get('contract',$contractKey);
        if (!$contract) throw new RuntimeException('Договор в 1С не найден.',409);
        $buyer=$client->get('party',OnecMapping::guid($contract['Owner_Key'] ?? null));
        $currency=$client->get('currency',OnecMapping::guid($contract['ВалютаВзаиморасчетов_Key'] ?? null));
        $organization=$client->get('organization',OnecMapping::ORGANIZATION);
        $header=$client->get('invoice_header',$this->settings['invoice_header']);
        $contractDate=Service::date((string)($party['document_date'] ?? ''));
        $buyerName=(($buyer['НаименованиеПолное'] ?? '') ?: ($buyer['Description'] ?? ''));
        $partyType=DirectoryDetails::read($this->db,'parties',(int)$job['party'])['party_type'] ?? '';
        $individual=$partyType==='person' || ($partyType==='' && isset(VariableExpenseInvoiceLines::templates($billing)['compensation']));
        $manualPdf=($billing['manual_pdf'] ?? false)===true;
        $buyerMatches=($party['inn'] ?? '')!=='' && $party['inn']===($buyer['ИНН'] ?? null)
            && in_array(mb_strlen($party['inn']),[10,12],true);
        $useInvoiceProof=$this->previewOnly || ($manualPdf && $individual && $profileContract!==null);
        $proofMatches=false;
        if ($useInvoiceProof && (empty($party['inn']) || isset($billing['onec_contract_number']))
            && isset($billing['identity_invoice']) && $buyer) {
            $proof=$client->get('invoice',OnecMapping::guid($billing['identity_invoice']));
            $proofMatches=self::buyerMatchesInvoice($party['name'] ?? '',$buyerName,(string)($buyer['Ref_Key'] ?? ''),$contractKey,$proof);
            if ($proofMatches && empty($party['inn'])) {
                $buyerMatches=true;
                $party['inn']=$buyer['ИНН'] ?? '';
            }
        }
        $expectedNumber=($this->previewOnly || $proofMatches) ? ($billing['onec_contract_number'] ?? $job['number']) : $job['number'];
        if (!$buyer || !$currency || !$organization || !$header
            || ($currency['Code'] ?? '')!=='643' || !$buyerMatches
            || trim((string)($party['kpp'] ?? ''))!==trim((string)($buyer['КПП'] ?? ''))
            || !OnecMapping::customerContract($contract,$organization['Ref_Key'],$buyer['Ref_Key'],$currency['Ref_Key'],allowClosed:true)
            || trim((string)($contract['Номер'] ?? ''))!==$expectedNumber
            || substr((string)($contract['Дата'] ?? ''),0,10)!==$contractDate
            || ($header['DeletionMark'] ?? null)!==false) {
            throw new RuntimeException('Договор, контрагент или номенклатура не совпали с реквизитами 1С.',409);
        }
        $existingInvoices=$this->previewOnly ? [] : $client->closingDocuments('invoice',$contractKey,VariableExpenses::MONTH);
        foreach ($existingInvoices as $existing) {
            $text=(string)($existing['Комментарий'] ?? '').' '.Importer::canonicalJson($existing['Товары'] ?? []);
            if ($this->invoiceFromOtherPart($existing,$job,$scope)) continue;
            if (preg_match('/переменн|\bперем[.\s]|компенсац|возмещени/iu',$text)
                && preg_match('/ноябр|2026-11/iu',$text)) {
                throw new RuntimeException('В 1С уже найден возможный счёт за ноябрь по этому договору. Сверьте его перед выпуском.',409);
            }
        }
        $description='Переменная часть арендной платы за ноябрь 2026 г. по договору № '.$job['number'];
        $sampleRows=null;
        if (isset($billing['sample_invoice'])) {
            $sample=$client->get('invoice',OnecMapping::guid($billing['sample_invoice']));
            $payment=$client->get('bank_in',OnecMapping::guid($billing['sample_payment'] ?? null));
            $sampleRows=self::paidSample($sample ?? [],$payment ?? [],$contractKey,$buyer['Ref_Key'],$billing['bank_account'] ?? '');
        }
        $items=[];
        foreach ($billing['lines'] as $entry) {
            $itemKey=OnecMapping::guid($entry['item'] ?? null);
            $items[$itemKey] ??= $client->get('item',$itemKey) ?: [];
        }
        $basis=self::contractBasis($job['number'],$contractDate,(string)($contract['Description'] ?? ''));
        [$lines,$units]=self::invoiceLines($billing['lines'],$items,$job['room_days'],$basis,$sampleRows,$individual);
        $data=[
            'organization'=>self::reference('organization',$organization),'counterparty'=>self::reference('counterparty',$buyer),
            'contract'=>self::reference('contract',$contract)+['organization_key'=>$organization['Ref_Key'],'counterparty_key'=>$buyer['Ref_Key']],
            'currency'=>self::reference('currency',$currency),'date'=>date('Y-m-d'),'prices_include_vat'=>false,
            'comment'=>'Переменные расходы 2026-11'.($scope===VariableExpenseScope::Second?' · часть 2':'').' · ERP '.$job['key'],'total'=>$job['amount'],'lines'=>$lines,
        ];
        $payment=$this->primaryPaymentProfile($billing);
        $deadline=PaymentDayCalendar::after($data['date'],5,'working',operative:(bool)getenv('APP_STAND'));
        $plan=$job+['data'=>$data,'header'=>$header['Ref_Key'],'units'=>$units,'print_basis'=>$basis,
            'payment_account'=>$payment['bank_account'],'payment_due_date'=>$deadline['date'] ?? null,
            'payment_recipient'=>$organization['Ref_Key'],
            'payer'=>array_replace($party,['name'=>$buyerName]),
            'payee'=>self::payee($client,$payment,$organization,$currency['Ref_Key']),
            'description'=>$description,'manual_pdf'=>$manualPdf];
        try {
            $body=$this->body($plan);
        } catch (\InvalidArgumentException $error) {
            throw new RuntimeException('Строки услуг с НДС не дают подтверждённую сумму счёта. Проверьте объёмы и тарифы.',409,$error);
        }
        VariableExpensePrint::html($this->db,self::printData($plan,$body,''));
        return $plan;
    }

    public function preview(array $job,?array $rounding=null): string
    {
        $plan=$this->prepare($job);
        return Documents::renderPdf(VariableExpensePrint::html($this->db,self::printData($plan,$this->body($plan),''),$rounding));
    }

    private function invoiceFromOtherPart(array $row,array $job,VariableExpenseScope $scope): bool
    {
        $other=$scope===VariableExpenseScope::First?VariableExpenseScope::Second:VariableExpenseScope::First;
        $reference=$row['Ref_Key'] ?? '';
        if (!is_string($reference) || !preg_match('/^[a-f0-9-]{36}$/D',$reference)) return false;
        $receipt=UpdEvidence::fact($this->db,$other->namespace('rental_variable_expense_issue_receipt'),$reference);
        return (int)($receipt['contract'] ?? 0)===(int)$job['contract']
            && ($receipt['state'] ?? '')!=='rolled_back' && ($receipt['key'] ?? null)===$reference
            && ($receipt['invoice']['number'] ?? null)===($row['Number'] ?? '')
            && ($receipt['invoice']['date'] ?? null)===substr((string)($row['Date'] ?? ''),0,10)
            && ($receipt['data']['comment'] ?? null)===($row['Комментарий'] ?? '');
    }

    private static function buyerMatchesInvoice(string $erpName,string $buyerName,string $buyerKey,string $contractKey,?array $invoice): bool
    {
        $name=static fn(string $text): string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$text)));
        $normalizedName=$name($erpName);
        return $buyerKey!=='' && $normalizedName!=='' && $normalizedName===$name($buyerName)
            && ($invoice['Posted'] ?? null)===true && ($invoice['DeletionMark'] ?? null)===false
            && ($invoice['Организация_Key'] ?? null)===OnecMapping::ORGANIZATION
            && ($invoice['ДоговорКонтрагента_Key'] ?? null)===$contractKey && ($invoice['Контрагент_Key'] ?? null)===$buyerKey;
    }

    private static function paidSample(array $invoice,array $payment,string $contract,string $buyer,string $bankAccount): array
    {
        foreach ([$invoice,$payment] as $document) {
            if (($document['ДоговорКонтрагента_Key'] ?? null)!==$contract
                || ($document['Организация_Key'] ?? null)!==OnecMapping::ORGANIZATION
                || ($document['Posted'] ?? null)!==true || ($document['DeletionMark'] ?? null)!==false) {
                throw new RuntimeException('1С не подтвердила прошлый счёт и поступление по этому договору.',409);
            }
        }
        $numbers=YakovlevRentalSync::invoiceNumbersInPurpose((string)($payment['НазначениеПлатежа'] ?? ''));
        $paidAmount=UpdEvidence::money((string)($payment['СуммаДокумента'] ?? ''));
        if (($invoice['Контрагент_Key'] ?? null)!==$buyer || ($payment['Контрагент'] ?? null)!==$buyer
            || ($payment['СчетОрганизации_Key'] ?? null)!==$bankAccount || $bankAccount===''
            || ($invoice['СуммаВключаетНДС'] ?? null)!==false
            || !preg_match('/^АЯИП-0*(\d+)$/uD',(string)($invoice['Number'] ?? ''),$number)
            || array_values(array_unique($numbers))!==[(int)$number[1]]
            || $paidAmount===null || $paidAmount!==UpdEvidence::money((string)($invoice['СуммаДокумента'] ?? ''))
            || empty($invoice['Товары'])) {
            throw new RuntimeException('В 1С не совпали прошлый счёт, назначение платежа или счёт получения оплаты.',409);
        }
        return array_column($invoice['Товары'],null,'LineNumber');
    }

    private function primaryPaymentProfile(array $billing): array
    {
        $accounts=$this->db->query('SELECT account,bik FROM organization_bank_accounts WHERE organization_id=1 AND is_primary=1')
            ->fetchAll();
        if (count($accounts)!==1) {
            throw new RuntimeException('Выберите один основной банковский счёт ИП в карточке организации.',409);
        }
        [$primary]=$accounts;
        $matches=[];
        foreach ($this->settings['billing'] as $profile) {
            if (($profile['account_number'] ?? null)===$primary['account'] && ($profile['bik'] ?? null)===$primary['bik']) {
                $matches[OnecMapping::guid($profile['bank_account'] ?? null)]=true;
            }
        }
        if (count($matches)!==1) {
            throw new RuntimeException('Основной банковский счёт ИП нужно сопоставить с действующим счётом в 1С.',409);
        }
        return array_replace($billing,['bank_account'=>array_key_first($matches),
            'account_number'=>$primary['account'],'bik'=>$primary['bik']]);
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
            || ($bank['Code'] ?? '')!==($billing['bik'] ?? null)
            || ($account['НомерСчета'] ?? '')!==($billing['account_number'] ?? null)) {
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

    private static function contractBasis(string $number,string $date,string $title): string
    {
        $kind=preg_match('/^договор\s+аренды\s+апартаментов(?=\s|№|$)/iu',trim($title))
            ? 'апартаментов' : 'нежилых помещений';
        return 'Договор аренды '.$kind.' № '.$number.' от '.Documents::dateText($date);
    }

    private static function invoiceLines(array $entries,array $items,array $roomDays,string $basis,
        ?array $sampleRows=null,bool $individual=false): array
    {
        $lines=[];
        $units=[];
        $coveredRooms=[];
        $contractReference='договору'.substr($basis,strlen('Договор'));
        foreach ($entries as $entry) {
            $item=$items[$entry['item']] ?? [];
            $name=$item['Description'] ?? '';
            $unit=trim((string)($entry['unit'] ?? ''));
            if ($name===''
                || (($sampleRows===null || isset($entry['item_name'])) && $name!==($entry['item_name'] ?? null))
                || ($item['Услуга'] ?? null)!==true || $unit==='') {
                throw new RuntimeException('Услуга в 1С, единица измерения или период аренды не совпали с расчётом.',409);
            }
            if ($sampleRows!==null) {
                $sample=$sampleRows[$entry['sample_line'] ?? 0] ?? [];
                if (($sample['Номенклатура'] ?? null)!==$entry['item'] || ($sample['СтавкаНДС'] ?? null)!=='НДС5'
                    || !preg_match('/^(.+?)\s+(?:согласно|по)\s+договор[ау]\s/iu',(string)($sample['Содержание'] ?? ''),$label)) {
                    throw new RuntimeException('Строка не совпала с услугой из прошлого счёта 1С.',409);
                }
                $name=$label[1];
            }
            $name=$entry['print_label'] ?? $name;
            $periods=[];
            foreach ($entry['rooms'] ?? [$entry['room'] ?? ''] as $room) {
                $days=$roomDays[$room] ?? [];
                if (!$days || $days!==range($days[0],end($days))) {
                    throw new RuntimeException('Период аренды в строке счёта не совпал с расчётом.',409);
                }
                $period=$days===range(1,30) ? 'за ноябрь 2026 г.'
                    : sprintf('за период с %02d.11.2026 по %02d.11.2026',$days[0],end($days));
                $periods[$period][]=$room;
                $coveredRooms[$room]=true;
            }
            $roomPeriods=[];
            foreach ($periods as $period=>$rooms) $roomPeriods[]='('.implode(', ',$rooms).') '.$period;
            $description=$individual ? 'Возмещение расходов по жилищно-коммунальным и иным услугам за ноябрь 2026 г.'
                : "$name по $contractReference ".implode('; ',$roomPeriods);
            $lines[]=['item'=>self::reference('item',$item),'description'=>$description,
                'quantity'=>OnecMapping::expenseQuantity($entry['quantity'] ?? null),
                'price'=>$entry['tariff'] ?? null,'vat_code'=>'НДС5']+array_intersect_key($entry,['expense_parts'=>true]);
            $units[]=$unit;
        }
        if (array_diff_key($roomDays,$coveredRooms)) {
            throw new RuntimeException('В счёте отсутствуют услуги по одному из помещений договора.',409);
        }
        return [$lines,$units];
    }

    protected function client(array $job): YakovlevSandbox
    {
        if ($this->previewOnly) return YakovlevSandbox::configuredExpensePreview($this->settings,$job['key'],$this->actor);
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
        $body=OnecMapping::build('customer_invoice',$job['data'],$job['key'],
            OnecMapping::profile([$currency=>['rate'=>'1','multiplicity'=>'1']]),
            allowExpenseConsolidation:VariableExpenseScope::fromInput($this->settings['type'] ?? null)===VariableExpenseScope::Second)+[
                'ЗаголовокСчета_Key'=>$job['header'],
            ];
        if (isset($job['payment_account'])) {
            $body['СтруктурнаяЕдиница_Key']=OnecMapping::guid($job['payment_account']);
        }
        if (isset($job['payment_recipient'])) {
            $body['ОрганизацияПолучатель_Key']=OnecMapping::guid($job['payment_recipient']);
        }
        return $body;
    }

    private function assertInvoice(array $row,array $body,array $job): void
    {
        foreach (['Ref_Key','Date','Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','ВалютаДокумента_Key',
            'Комментарий','ЗаголовокСчета_Key','СуммаВключаетНДС'] as $field) {
            if (($row[$field] ?? null)!==$body[$field]) throw new RuntimeException('1С вернула счёт с другими реквизитами.',409);
        }
        if (isset($body['СтруктурнаяЕдиница_Key'])
            && ($row['СтруктурнаяЕдиница_Key'] ?? null)!==$body['СтруктурнаяЕдиница_Key']) {
            throw new RuntimeException('1С не подтвердила основной банковский счёт ИП в документе.',409);
        }
        if (isset($body['ОрганизацияПолучатель_Key'])
            && ($row['ОрганизацияПолучатель_Key'] ?? null)!==$body['ОрганизацияПолучатель_Key']) {
            throw new RuntimeException('1С не подтвердила ИП Яковлева как получателя платежа в счёте.',409);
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
        $row=$this->step('Проверка счёта в 1С',function() use ($client,$body,$job): ?array {
            $existing=$client->get('invoice',$job['key']);
            if ($existing!==null) $this->assertInvoice($existing,$body,$job);
            return $existing;
        });
        if (!$row) {
            $row=$this->step('Создание счёта в 1С',function() use ($client,$body,$job): array {
                $client->create('invoice',$body);
                $created=$client->get('invoice',$job['key']) ?? [];
                $this->assertInvoice($created,$body,$job);
                return $created;
            });
        }
        if (($row['Posted'] ?? null)!==true) {
            $row=$this->step('Проведение счёта в 1С',function() use ($client,$body,$job): array {
                $client->setReferenceInvoicePosted($job['key'],true);
                $posted=$client->get('invoice',$job['key']) ?? [];
                $this->assertInvoice($posted,$body,$job);
                if (($posted['Posted'] ?? null)!==true) throw new RuntimeException('1С не подтвердила проведение счёта.',409);
                return $posted;
            });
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
        $terms=isset($job['payment_due_date'])
            ? 'Оплатить до '.(new \DateTimeImmutable($job['payment_due_date']))->format('d.m.Y').'.'
            : self::PAYMENT_TERMS;
        return ['contract_id'=>$job['contract'],'issued'=>$job['data']['date'],'number'=>$number,
            'amount'=>$job['amount'],'period'=>'Ноябрь 2026 г.','purpose'=>$job['description'],
            'source_json'=>Importer::json(['payerSnapshot'=>$job['payer'],'payeeSnapshot'=>$job['payee'],
                'printDetails'=>['number'=>$number,'issued'=>$job['data']['date'],'lines'=>$lines,
                    'basis'=>$job['print_basis'] ?? '','paymentTerms'=>$terms]])];
    }

    public function draft(array $job,callable $save): array
    {
        $this->step('Проверка проведённого счёта в 1С',function() use ($job): void {
            $row=$this->client($job)->get('invoice',$job['key']);
            $this->assertInvoice($row ?? [],$this->body($job),$job);
            if ($row['DataVersion']!==$job['invoice']['version'] || ($row['Posted'] ?? null)!==true) {
                throw new RuntimeException('Счёт в 1С изменился после выпуска. Проверьте его перед созданием черновика.',409);
            }
        });
        if (!empty($job['manual_pdf'])) return $job+['edo'=>'manual_pdf'];
        return YakovlevDiadocApi::expenses(function(YakovlevDiadocApi $api) use ($job,$save): array {
            if (!isset($job['exchange'])) {
                $exchange=$api->expenseExchange($job['payer']['inn'],(string)$job['payer']['kpp'],VariableExpenses::MONTH);
                if ($exchange['status']==='not_connected') return $job+['edo'=>'no_exchange'];
                if ($exchange['status']!=='confirmed') throw new RuntimeException('Диадок не подтвердил ящик получателя.',409);
                $print=self::printData($job,$this->body($job),$job['invoice']['number']);
                $pdf=$this->step('Формирование PDF счёта',fn()=>Documents::renderPdf(VariableExpensePrint::html($this->db,$print)));
                $job['exchange']=$exchange;
                $job['pdf']=Config::store()->put('expense-invoice-pdf',$pdf);
                $job['filename']=InvoiceDocument::filename($print);
                $save($job);
            }
            $draft=$api->expenseDraft(hash('sha256',$job['key']),$job['exchange']['seller'],$job['exchange']['buyer'],
                Config::store()->read($job['pdf']),$job['filename'],$job['invoice']['number'],$job['invoice']['date']);
            return $job+['edo'=>'draft','draft'=>$draft['message']];
        },$this->progress,VariableExpenseScope::fromInput($this->settings['type'] ?? null));
    }

    public function updSource(array $job): array
    {
        $row=$this->client($job)->get('invoice',$job['key']) ?? [];
        $this->assertInvoice($row,$this->body($job),$job);
        if (($row['Posted'] ?? null)!==true || $row['Number']!==$job['invoice']['number']) {
            throw new RuntimeException('1С не подтвердила проведённый счёт по этому УПД.',409);
        }
        return $row;
    }

    public function rollback(array $job): void
    {
        if (!isset($job['data'])) {
            $this->progress?->note('Выпуск счёта','До записи в 1С и Диадок не дошло.');
            return;
        }
        $client=$this->client($job);
        $invoice=isset($job['invoice']['number']) ? 'Счёт № '.$job['invoice']['number'] : 'Счёт';
        $row=$this->step('Сверка счёта перед откатом в 1С',function() use ($client,$job): ?array {
            $row=$client->get('invoice',$job['key']);
            if ($row) {
                $this->assertInvoice($row,$this->body($job),$job);
                if (($row['Posted'] ?? null)===true && isset($job['invoice']) && $row['DataVersion']!==$job['invoice']['version']) {
                    throw new RuntimeException('Счёт в 1С изменился после выпуска. Проверьте его перед откатом.',409);
                }
            }
            return $row;
        });
        if (isset($job['exchange'])) {
            YakovlevDiadocApi::expenses(static function(YakovlevDiadocApi $api) use ($job): void {
                $api->rollbackExpenseDraft(hash('sha256',$job['key']),$job['exchange']['seller'],$job['exchange']['buyer']);
            },$this->progress,VariableExpenseScope::fromInput($this->settings['type'] ?? null));
            $this->progress?->note('Черновик счёта в Диадоке','Активного черновика нет.');
        } else {
            $this->progress?->note('Черновик счёта в Диадоке','Черновик не создавался.');
        }
        if (!$row) {
            $this->progress?->note($invoice,'В 1С уже отсутствует.');
            return;
        }
        if (($row['Posted'] ?? null)===true) {
            $row=$this->step('Снятие проведения счёта в 1С',function() use ($client,$job): array {
                $client->setReferenceInvoicePosted($job['key'],false);
                $row=$client->get('invoice',$job['key']) ?? [];
                $this->assertInvoice($row,$this->body($job),$job);
                if (($row['Posted'] ?? null)!==false) throw new RuntimeException('1С не подтвердила снятие проведения.',409);
                return $row;
            });
        }
        if (($row['Posted'] ?? null)!==false) throw new RuntimeException('1С не подтвердила снятие проведения.',409);
        $this->step('Удаление счёта из 1С и проверка результата',fn()=>$client->delete('invoice',$job['key'],$row['DataVersion']));
        $this->progress?->note('Счёт № '.$row['Number'],'1С подтвердила отсутствие счёта после удаления.');
    }
}
