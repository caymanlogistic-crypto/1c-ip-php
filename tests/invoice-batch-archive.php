<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Integrations\{Config,Support,YakovlevImport};
use Modules\Rental\{DocumentSchedulePage,FixedRentInvoiceHistory,InitialInvoice,InvoiceBatch,InvoiceBatchCard,JanuaryRentBilling,
    LeasePaymentTerms,MonthlyBilling,PaymentDayCalendar,YakovlevInvoiceCoverage};

function expectBatch(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

expectBatch(YakovlevInvoiceCoverage::period(
    'Аренда офиса по Договору аренды нежилых помещений №120 от 07.10.2025г. доплата за ноябрь 2025г. (ДС№1 от 14.11.25г.)',
    '2025-11-18')===['2025-11','2025-11-01','2025-11-30'],
    'A trailing addendum date must not obscure the explicitly written rent month.');
expectBatch(YakovlevInvoiceCoverage::period(
    'Арендная плата за парковочные машино-места № 1.35, 1.36 за период с 07.07.22г. - 31.07.22г.',
    '2022-07-08')===['2022-07','2022-07-07','2022-07-31'],
    'A hyphen between two dates still identifies the service month and its exact bounds.');
foreach ([
    ['Аренда помещения по Договору №113 от 18.06.2025г. за период с 18.06.25г.по 30.06.25г.','2025-06-18','2025-06','2025-06-18','2025-06-30'],
    ['Арендная плата за парк. место №3.47, по Дог. аренды машино-места №53Ф от 25.08.2025г., период 25.08-31.08.25г.','2025-08-25','2025-08','2025-08-25','2025-08-31'],
    ['Арендная плата за парк.место №2.1,по Договору №59Ф от 11.02.26г.,за период 12.02.26-28.02.26','2026-02-11','2026-02','2026-02-12','2026-02-28'],
    ['Арендная плата за парковочное место 1.1, по Договору аренды машино–места №62 от 25.08.2026г., за перирд с 26 августа 2026г. по 31 августа 2026г.','2026-08-25','2026-08','2026-08-26','2026-08-31'],
] as [$description,$issued,$month,$start,$end]) {
    expectBatch(YakovlevInvoiceCoverage::period($description,$issued)===[$month,$start,$end],
        'The explicit dates of an archived invoice must identify the original service interval.');
}
foreach (['Аренда за период 31.12-01.01.27г.','Аренда за период с 31.02.26-28.02.26'] as $invalid) {
    try {
        YakovlevInvoiceCoverage::period($invalid,'2026-12-18');
        throw new LogicException('Expected an invalid interval to be rejected.');
    } catch (DomainException $error) {
        expectBatch($error->getMessage()==='INVOICE_PERIOD_UNCONFIRMED','Ambiguous or invalid dates must still be rejected.');
    }
}

$db = DB::pdo();
expectBatch(PHP_SAPI === 'cli' && !getenv('APP_STAND')
    && $db->query('SELECT DATABASE()')->fetchColumn() === 'ip_ya_php_scratch_rent_batch',
    'Use the isolated rent batch fixture database.');

$db->beginTransaction();
try {
    $actor = $db->prepare('INSERT INTO users(username,name,role,password_hash,active) VALUES(?,?,?,?,1)');
    $accounts = [];
    foreach (['admin'=>'Администратор','accountant'=>'Бухгалтер','manager'=>'Менеджер'] as $role=>$label) {
        $username = 'rent-batch-'.$role;
        $password = bin2hex(random_bytes(16));
        $actor->execute([$username,$label,$role,password_hash($password,PASSWORD_DEFAULT)]);
        $accounts[$role] = compact('username','password');
        $actorIds[$role]=(int)$db->lastInsertId();
    }

    $partyRef = Support::uuid();
    $contractRef = Support::uuid();
    $previousContractRef = Support::uuid();
    $party = $db->prepare('INSERT INTO parties(id,name,source_json) VALUES(901001,?,?)');
    $party->execute(['Учебный арендатор',Support::json(['source_party_guid'=>$partyRef])]);
    $contract = $db->prepare("INSERT INTO contracts(id,number,party_id,start_date,end_date,status,template_type,source_json)
        VALUES(901002,'УЧ-52',901001,'2026-01-01','2027-12-31','active','parking','{}')");
    $contract->execute();
    $db->exec("INSERT INTO contracts(id,number,party_id,start_date,end_date,status,template_type,source_json)
        VALUES(901004,'УЧ-54',901001,'2026-01-01','2027-12-31','active','parking','{\"imported\":true}')");
    $db->exec("INSERT INTO rental_objects(id,name,type,source_json) VALUES(901005,'Учебное место 2.19','Машиноместо','{}')");
    $db->exec("INSERT INTO contract_objects(contract_id,object_id) VALUES(901004,901005)");
    $db->exec("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,effective_date,source_json)
        VALUES(901004,901005,'2026-01-01','2027-12-31',45000.00,'2026-01-01','{}')");
    $mapping = $db->prepare("INSERT INTO rental_source_bindings
        (namespace,collection,source_id,entity_type,entity_id,relation_kind,evidence_json,mapping_hash)
        VALUES('batch-fixture','Catalog_ДоговорыКонтрагентов',?,'contract',?,'rental_contract','{}',?)");
    $mapping->execute([$contractRef,901002,str_repeat('a',64)]);
    $mapping->execute([$previousContractRef,901004,str_repeat('b',64)]);

    $archive = $db->prepare("INSERT INTO external_documents
        (id,provider,source_id,account_id,document_date,number,title,amount,status,raw_sha256,raw_path,batch_id)
        VALUES(?,?,?,'invoices','2026-12-04',?,'Учебный счёт','126000.00',?,?,?,?)");
    $original = static function(string $number,string $status,string $party,string $period,?string $lease=null) use($archive,$contractRef): string {
        $ref = Support::uuid();
        $raw = Support::json(['fields'=>['record'=>[
            'Ref_Key'=>$ref,'Контрагент_Key'=>$party,'ДоговорКонтрагента_Key'=>$lease??$contractRef,
            'СуммаВключаетНДС'=>true,'Услуги'=>[[
                'Содержание'=>'Арендная плата за парковочное машино-место 1.7 за '.$period,
                'Сумма'=>'126000.00','СуммаНДС'=>'6000.00',
            ]],
        ]]]);
        $path = Config::store()->put('invoice-fixture',$raw);
        $archive->execute([Support::uuid(),YakovlevImport::PROVIDER,'invoices:'.$ref,$number,$status,
            hash('sha256',$raw),$path,Support::uuid()]);
        return $ref;
    };
    $ref = $original('УЧ-СЧ-52','Проведён',$partyRef,'январь 2027 г.');
    $original('УЧ-ОТМЕНЁН','Не проведён',$partyRef,'январь 2027 г.');
    $original('УЧ-ЧУЖОЙ','Проведён',Support::uuid(),'январь 2027 г.');
    $original('УЧ-ФЕВРАЛЬ','Проведён',$partyRef,'февраль 2027 г.');
    $original('УЧ-ДЕКАБРЬ','Проведён',$partyRef,'декабрь 2026 г.',$previousContractRef);

    $adminId=$actorIds['admin'];
    $managerId=$actorIds['manager'];
    $_SESSION=['user_id'=>$adminId,'auth_version'=>(int)Auth::activeUser($adminId)['auth_version']];
    $_GET=['period'=>'2027-01'];
    $contracts = InvoiceBatch::contracts($db);
    $known = InvoiceBatch::archivedInvoices($db,$contracts,'2027-01');
    $row = InvoiceBatch::row($db,$contracts[0],'2027-01',$known[901002]);
    expectBatch(count($row['existing'])===1 && $row['existing'][0]['amount']==='126000.00'
        && !isset($row['token']),'An archive-only January bill must block duplicate preparation.');
    $html = InvoiceBatchCard::page();
    expectBatch(str_contains($html,'УЧ-СЧ-52') && !str_contains($html,'УЧ-ОТМЕНЁН')
        && !str_contains($html,'УЧ-ЧУЖОЙ') && !str_contains($html,'УЧ-ФЕВРАЛЬ'),'Preview must show only the matching January bill.');
    expectBatch(str_contains($html,'registry-ui-status registry-ui-system">Выставлен счёт УЧ-СЧ-52 от 04.12.2026 · напрямую в 1С'),
        'An invoice issued outside ERP must use the system brown status.');
    expectBatch(str_contains($html,'За январь 2027') && str_contains($html,'registry-ui-card--full-width')
        && str_contains($html,'45 000,00 ₽') && str_contains($html,'Требуют сверки'),'January uses the standard full-page register with the contract calculation.');
    expectBatch(str_contains($html,'В архиве 1С счёт за январь не найден')
        && str_contains($html,'Создание счёта остановлено')
        && (str_contains($html,'В архиве 1С не подтверждён период счёта')
            || str_contains($html,'В архиве 1С отсутствуют оригиналы прежних счетов по договору.'))
        && !str_contains($html,'Нужны оригинал прежнего счёта'),
        'The register distinguishes the archive result from the ERP block without requiring duplicate evidence.');
    $original('УЧ-МЕСЯЦ-НЕИЗВЕСТЕН','Проведён',$partyRef,'расчётный период',$previousContractRef);
    $_GET=['period'=>'2027-01','tab'=>'review','contract'=>'901004'];
    $review=InvoiceBatchCard::page();
    expectBatch(str_contains($review,'УЧ-ДЕКАБРЬ') && str_contains($review,'Декабрь 2026')
        && str_contains($review,'УЧ-МЕСЯЦ-НЕИЗВЕСТЕН')
        && str_contains($review,'В архиве 1С есть счета с неизвестным месяцем аренды'),
        'Details show the verified previous period and identify invoices whose period is unknown.');
    try {
        InvoiceBatch::save($db,Auth::user(),['period'=>'2027-01','confirmed'=>'1','choices'=>[901004=>str_repeat('a',64)]]);
        throw new LogicException('Expected historical coverage block.');
    } catch (RuntimeException $error) {
        expectBatch($error->getCode()===409 && str_contains($error->getMessage(),'В архиве 1С'),
            'Archive evidence in the UI does not alter the payment authorization guard.');
    }
    $_GET=['period'=>'2027-01','schedule'=>'2026-11','tab'=>'issued'];
    $issued=InvoiceBatchCard::page();
    expectBatch(str_contains($issued,'УЧ-СЧ-52') && !str_contains($issued,'Учебное место 2.19'),
        'The issued tab keeps the archive invoice and filters contracts still on review.');
    $_GET+=['contract'=>'901002'];
    $detail=InvoiceBatchCard::page();
    expectBatch(str_contains($detail,'УЧ-СЧ-52') && str_contains($detail,'schedule=2026-11')
        && str_contains($detail,'tab=issued'),'January details retain the originating tab and schedule.');
    $_GET=['month'=>'2026-11','type'=>'rent'];
    expectBatch(str_contains(DocumentSchedulePage::page(),'period=2027-01&amp;schedule=2026-11'),
        'The rent schedule opens the January register and preserves its origin.');
    $_GET=['period'=>'2027-01'];
    try {
        InvoiceBatch::save($db,Auth::user(),['period'=>'2027-01','confirmed'=>'1','choices'=>[901002=>str_repeat('a',64)]]);
        throw new LogicException('Expected stale preview rejection.');
    } catch (RuntimeException $error) {
        expectBatch($error->getCode()===409 && str_contains($error->getMessage(),'уже покрыт'),'Saving must recheck the archived bill.');
    }
    expectBatch((int)$db->query('SELECT COUNT(*) FROM invoices')->fetchColumn()===0,'A rejected package must leave no invoice.');

    $local = $db->prepare("INSERT INTO invoices (id,number,contract_id,kind,period,amount,issued,due,status,source_json)
        VALUES(901003,'УЧ-СЧ-52',901002,'Аренда','2027-01','126000.00','2026-12-04','2026-12-25','active',?)");
    $local->execute([Support::json(['Ref_Key'=>$ref])]);
    $known = InvoiceBatch::archivedInvoices($db,$contracts,'2027-01');
    $row = InvoiceBatch::row($db,$contracts[0],'2027-01',$known[901002]);
    expectBatch(count($row['existing'])===1 && $row['existing'][0]['id']===901003,
        'An archived original and its ERP card must be shown as one bill.');
    $_GET=['period'=>'2027-01','tab'=>'issued'];
    $html=InvoiceBatchCard::page();
    expectBatch(str_contains($html,'Выставлен счёт УЧ-СЧ-52 от 04.12.2026')
        && !str_contains($html,'/rental/invoice?id=901003'),
        'The issued invoice number and date remain plain text when it has an ERP card.');
    expectBatch(str_contains($html,'registry-ui-status registry-ui-system">Выставлен счёт УЧ-СЧ-52'),
        'An imported invoice remains brown even after its ERP card is linked.');

    $_SESSION=['user_id'=>$managerId,'auth_version'=>(int)Auth::activeUser($managerId)['auth_version']];
    try {
        InvoiceBatchCard::page();
        throw new LogicException('Expected forbidden preview.');
    } catch (RuntimeException $error) {
        expectBatch($error->getCode()===403,'Manager must not be able to open the finance preview.');
    }
    $_SESSION=['user_id'=>$adminId,'auth_version'=>(int)Auth::activeUser($adminId)['auth_version']];
    $rentRef=Support::uuid();
    $mapping->execute([$rentRef,901042,str_repeat('c',64)]);
    $db->exec("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,status,template_type,source_json)
        VALUES(901042,'УЧ-142',901001,'2025-01-01','2025-01-01','2027-01-31','active','office','{\"imported\":true}')");
    $db->exec("INSERT INTO rental_objects(id,name,type,source_json) VALUES(901414,'Учебный офис 414','Офис','{}')");
    $db->exec('INSERT INTO contract_objects(contract_id,object_id) VALUES(901042,901414)');
    $db->exec("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,effective_date,source_json)
        VALUES(901042,901414,'2025-01-01','2027-01-31',300000.00,'2025-01-01','{}')");
    $record = static function(string $number,string $date,string $serviceMonth,bool $posted=true)
        use($rentRef,$partyRef): array {
        return ['kind'=>'invoices','fields'=>['record'=>[
            'Ref_Key'=>Support::uuid(),'Организация_Key'=>YakovlevImport::ORGANIZATION,
            'Контрагент_Key'=>$partyRef,'ДоговорКонтрагента_Key'=>$rentRef,
            'НомерДоговора'=>'УЧ-142','Number'=>$number,'Date'=>$date.'T12:00:00',
            'Posted'=>$posted,'DeletionMark'=>false,'СуммаДокумента'=>'300000.00','СуммаВключаетНДС'=>true,
            'Услуги'=>[['Содержание'=>'Аренда офиса № 414 по договору № УЧ-142 за '.$serviceMonth,
                'Сумма'=>'300000.00','СтавкаНДС'=>'НДС5','СуммаНДС'=>'14285.71']],
        ]]];
    };
    $saveOriginal = static function(array $row) use($db): void {
        $document=YakovlevImport::normalize($row);
        $raw=Support::json($row);
        $path=Config::store()->put('invoice-fixture',$raw);
        $db->prepare("INSERT INTO external_documents
            (id,provider,source_id,account_id,document_date,number,title,amount,status,raw_sha256,raw_path,batch_id)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?)")->execute([Support::uuid(),YakovlevImport::PROVIDER,$document['source_id'],'invoices',
                $document['document_date'],$document['number'],'Учебный счёт',$document['amount'],$document['status'],
                hash('sha256',$raw),$path,Support::uuid()]);
    };
    $historical = [
        ['УЧ-ОКТЯБРЬ','2026-09-24','октябрь 2026 г.','2026-10','2026-10-31'],
        ['УЧ-НОЯБРЬ','2026-10-24','ноябрь 2026 г.','2026-11','2026-11-30'],
        ['УЧ-БАЗА-ДЕКАБРЬ','2026-11-24','декабрь 2026 г.','2026-12','2026-12-31'],
    ];
    $live = [];
    foreach ($historical as $index=>[$number,$date,$serviceMonth,$month,$end]) {
        $row = $record($number,$date,$serviceMonth);
        $live[]=$row;
        $saveOriginal($row);
        $invoiceId=901043+$index;
        $source=$index===2 ? Support::json(['Ref_Key'=>$row['fields']['record']['Ref_Key']]) : '{}';
        $db->prepare("INSERT INTO invoices(id,number,contract_id,kind,period,amount,issued,status,source_json)
            VALUES(?,?,901042,'Аренда',?,300000,?,'active',?)")->execute([$invoiceId,$number,$month,$date,$source]);
        $db->prepare('INSERT INTO invoice_coverage(invoice_id,object_id,start_date,end_date) VALUES(?,901414,?,?)')
            ->execute([$invoiceId,$month.'-01',$end]);
    }
    $lease=$db->query('SELECT * FROM contracts WHERE id=901042')->fetch();
    $history=InvoiceBatch::archiveHistory($db,[$lease])[901042];
    expectBatch(count($history)===3 && FixedRentInvoiceHistory::matchesStoredCoverage($db,901042,$history),
        'The three exact October–December originals prove the stored intervals for an imported lease.');
    $december=array_values(array_filter($history,static fn(array $original): bool=>isset($original['periods']['2026-12'])))[0];
    $supplement=array_replace($december,['reference'=>Support::uuid(),'amount'=>'14032.25','rent_amount'=>'14032.25',
        'periods'=>['2026-12'=>'14032.25']]);
    $combined=array_replace($december,['periods'=>['2026-11'=>'150000.00','2026-12'=>'300000.00'],
        'amount'=>'450000.00','rent_amount'=>'450000.00']);
    expectBatch(JanuaryRentBilling::decemberSample($db,$lease,[...$history,$supplement])['reference']===$december['reference']
        && JanuaryRentBilling::decemberSample($db,$lease,[$combined])['reference']===$december['reference'],
        'The full December rate selects the base invoice over a supplemental bill and allows a pure rent invoice covering two months.');
    MonthlyBilling::assertCoverageReady($db,901042,$history);
    $plan=InvoiceBatch::row($db,$lease,'2027-01',[],$history,'2026-12-18');
    $quote=$plan['documents'][0]['quote']??[];
    expectBatch(!$plan['existing'] && isset($plan['token']) && count($plan['documents'])===1
        && $quote['amount']==='300000.00' && $quote['vat_amount']==='14285.71' && $quote['due']==='2026-12-23'
        && $quote['billing']['coverage'][0]['start_date']==='2027-01-01'
        && $quote['billing']['coverage'][0]['end_date']==='2027-01-31',
        'The verified ERP and 1C sources allow one January bill with three following working days.');
    $db->exec('SAVEPOINT missing_historical_coverage');
    $db->exec('DELETE FROM invoice_coverage WHERE invoice_id=901043');
    expectBatch(!FixedRentInvoiceHistory::matchesStoredCoverage($db,901042,$history)
        && FixedRentInvoiceHistory::matchesStoredCoverage($db,901042,$history,'2027-01'),
        'An exact old original supplies the omitted historical period for January only.');
    $oldPeriodPlan=InvoiceBatch::row($db,$lease,'2027-01',[],$history,'2026-12-18');
    expectBatch(isset($oldPeriodPlan['token']) && $oldPeriodPlan['documents'][0]['quote']['amount']==='300000.00',
        'Old missing ERP intervals cannot require a manual January confirmation when 1C proves the period.');
    $historical=$db->query('SELECT * FROM invoices WHERE id=901043')->fetch();
    $oldOriginal=FixedRentInvoiceHistory::storedOriginal($historical,$history);
    $historicalProof=['sourceInvoiceRef'=>$oldOriginal['reference'],'verifiedSourceScope'=>[
        'sourceInvoiceRef'=>$oldOriginal['reference'],'targetScopeMethod'=>'VERIFIED_V3_SOURCE109',
        'authorInvoice'=>['id'=>901043,'contract'=>901042,'period'=>$historical['period'],'number'=>$historical['number'],
            'issued'=>$historical['issued'],'amount'=>$historical['amount']],
        'sourceLineFacts'=>[['description'=>'Аренда офиса за октябрь 2026 г.']]]];
    $db->prepare('UPDATE invoices SET source_json=? WHERE id=901043')->execute([Support::json($historicalProof)]);
    $recentHistory=array_filter($history,static fn(array $original): bool=>$original['reference']!==$oldOriginal['reference']);
    expectBatch(FixedRentInvoiceHistory::matchesStoredCoverage($db,901042,$recentHistory,'2027-01'),
        'The verified migration source can prove a historical month before the original reaches the current archive.');
    expectBatch(isset(InvoiceBatch::row($db,$lease,'2027-01',[],$recentHistory,'2026-12-18')['token']),
        'The January register does not require the user to confirm the same verified source line.');
    $historicalProof['verifiedSourceScope']['sourceLineFacts'][0]['description']='Аренда офиса за январь 2027 г.';
    $db->prepare('UPDATE invoices SET source_json=? WHERE id=901043')->execute([Support::json($historicalProof)]);
    expectBatch(!FixedRentInvoiceHistory::matchesStoredCoverage($db,901042,$recentHistory,'2027-01'),
        'A historical card cannot hide a January period in its source lines.');
    $db->exec('ROLLBACK TO SAVEPOINT missing_historical_coverage');
    $lateStart=array_replace($lease,['start_date'=>'2026-12-25']);
    $firstPeriod=array_replace($december,['intervals'=>['2026-12-25:2026-12-31']]);
    expectBatch(InitialInvoice::assertBeyondInitial($db,$lateStart,'2027-01',[],[$firstPeriod])===['2026-12-25'],
        'A posted December first period in the archive permits January without an ERP first-invoice receipt.');
    try {
        InitialInvoice::assertBeyondInitial($db,$lateStart,'2027-01',[],[$december]);
        throw new LogicException('An unrelated archive interval must not clear the first-period check.');
    } catch (RuntimeException $error) {
        expectBatch($error->getCode()===409,'Unproved first period remains protected.');
    }
    $_GET=['period'=>'2027-01','issue'=>'1'];
    $issuePreview=InvoiceBatchCard::page();
    expectBatch(str_contains($issuePreview,'Выпуск счетов за январь')
        && str_contains($issuePreview,'name="period" value="2027-01"')
        && str_contains($issuePreview,'УЧ-142') && !str_contains($issuePreview,'period=2027-01&amp;cycle=901042')
        && str_contains($issuePreview,'data-column-profile="rental-upd-closing"'),
        'The unified January release window keeps the correct period and identifies the contract without separate cycle actions.');
    $_GET['target']='901042';
    $targetPreview=InvoiceBatchCard::page();
    expectBatch(str_contains($targetPreview,'УЧ-142') && !str_contains($targetPreview,'УЧ-52'),
        'The individual action presents the selected contract only.');
    $_GET=['period'=>'2027-01'];
    $db->exec('SAVEPOINT reconciling_january');
    $db->exec("UPDATE contracts SET status='reconciling' WHERE id=901042");
    $reconciling=InvoiceBatchCard::page();
    expectBatch(str_contains($reconciling,'data-contract-id="901042"')
        && str_contains($reconciling,'300 000,00 ₽'),
        'The January register includes a confirmed release quote in final reconciliation even if the monthly report omits it.');
    $db->exec('ROLLBACK TO SAVEPOINT reconciling_january');
    $db->exec('SAVEPOINT short_january');
    $db->exec("UPDATE contracts SET end_date='2027-01-10',amount=24000.00 WHERE id=901042");
    $db->exec("UPDATE contract_terms SET end_date='2027-01-10',amount=24000.00 WHERE contract_id=901042");
    $short=$db->query('SELECT * FROM contracts WHERE id=901042')->fetch();
    $shortQuote=JanuaryRentBilling::quote($db,$short,'2026-12-30',$history,LeasePaymentTerms::facts($db,901042));
    expectBatch($shortQuote['amount']==='7741.94' && $shortQuote['due']==='2027-01-13'
        && $shortQuote['billing']['coverage'][0]['end_date']==='2027-01-10',
        'An early end is inclusive and the deadline skips the New Year holidays.');
    $db->exec('ROLLBACK TO SAVEPOINT short_january');
    expectBatch(PaymentDayCalendar::januaryRentDue('2027-01-31')['date']==='2027-02-03',
        'The last January day still has a calculable three-day deadline.');
    expectBatch(!InvoiceBatch::canSave($plan),'A January quote cannot be saved as an ERP-only substitute for 1C release.');
    $current=InvoiceBatch::row($db,$lease,'2027-01',[],$history);
    if (isset($current['token'])) {
        $accountant=$actorIds['accountant'];
        $_SESSION=['user_id'=>$accountant,'auth_version'=>(int)Auth::activeUser($accountant)['auth_version']];
        try {
            InvoiceBatch::save($db,Auth::user(),['period'=>'2027-01','confirmed'=>'1','choices'=>[901042=>$current['token']]]);
            throw new LogicException('Expected an unavailable external release to reject an ERP-only save.');
        } catch (RuntimeException $error) {
            expectBatch($error->getCode()===409 && $error->getMessage()===JanuaryRentBilling::RELEASE_UNAVAILABLE,
                'The server must refuse a January save without the external release path.');
        }
        expectBatch((int)$db->query("SELECT COUNT(*) FROM invoices WHERE contract_id=901042 AND period='2027-01'")
            ->fetchColumn()===0,'Refusing the release leaves no January invoice.');
        $_SESSION=['user_id'=>$adminId,'auth_version'=>(int)Auth::activeUser($adminId)['auth_version']];
    }
    FixedRentInvoiceHistory::assertAvailableInRecords($live,$rentRef,$partyRef,['2027-01']);
    $january=$record('УЧ-ЯНВАРЬ','2026-12-16','январь 2027 г.',false);
    try {
        FixedRentInvoiceHistory::assertAvailableInRecords([...$live,$january],$rentRef,$partyRef,['2027-01']);
        throw new LogicException('Expected to find the unposted 1C invoice before the archive refresh.');
    } catch (RuntimeException $error) {
        expectBatch($error->getCode()===409 && str_contains($error->getMessage(),'УЧ-ЯНВАРЬ'),
            'A not-yet-imported, unposted 1C January invoice prevents another invoice.');
    }
    $removed=$january;
    $removed['fields']['record']['DeletionMark']=true;
    FixedRentInvoiceHistory::assertAvailableInRecords([...$live,$removed],$rentRef,$partyRef,['2027-01']);
    $db->exec('SAVEPOINT january_duplicate');
    $january['fields']['record']['Posted']=true;
    $saveOriginal($january);
    try {
        InvoiceBatch::save($db,Auth::user(),['period'=>'2027-01','confirmed'=>'1','choices'=>[901042=>$plan['token']]]);
        throw new LogicException('Expected a block after the next archive snapshot.');
    } catch (RuntimeException $error) {
        expectBatch($error->getCode()===409 && str_contains($error->getMessage(),'уже покрыт'),
            'Refreshing the archive after preview blocks a duplicate on save.');
    }
    $db->exec("UPDATE invoice_coverage SET end_date='2026-10-30' WHERE invoice_id=901043");
    expectBatch(!FixedRentInvoiceHistory::matchesStoredCoverage($db,901042,$history),
        'A conflicting stored period does not clear the imported history check.');
    if (($argv[1] ?? '') === '--browser-fixture') {
        $db->exec('ROLLBACK TO SAVEPOINT january_duplicate');
        $db->commit();
        file_put_contents(APP_ROOT.'/.local/rent-batch-test-login.json',Support::json($accounts));
    }
    echo "Invoice batch archive, linked copy, filters, permissions and duplicate prevention: PASS\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
