<?php
declare(strict_types=1);

use App\{Auth, DB};
use Modules\Rental\{Documents, FirstRentInOnec, InitialInvoice, InitialInvoiceCard, LegalHandoff, PartyLegalReview, Service, SourceCards};

require dirname(__DIR__).'/app/bootstrap.php';

set_exception_handler(static function(Throwable $error): never {
    fwrite(STDERR,$error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(1);
});

$db=DB::pdo();
$proof=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,512,JSON_THROW_ON_ERROR);
$name=$db->query('SELECT DATABASE()')->fetchColumn();
if (!preg_match('/^ipphp_task_[a-z0-9_]{1,20}$/D',$name)
    || $proof['database']!==$name || empty($proof['isolated_test_data'])
    || str_replace('\\','/',$proof['app_root'])!==str_replace('\\','/',APP_ROOT)
    || getenv('IPPHP_ALLOW_EXTERNAL') || getenv('IPPHP_RENTAL_MAX_POSTCOMMIT')) {
    throw new RuntimeException('Verified isolated local database required.');
}

function check(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function actor(string $kind): void {
    $q=DB::pdo()->prepare('SELECT u.id,u.auth_version FROM users u JOIN role_profiles rp ON rp.role_id=u.role WHERE rp.kind=? AND u.active=1 ORDER BY u.id LIMIT 1');
    $q->execute([$kind]);
    $user=$q->fetch();
    check((bool)$user,'Missing active test user for '.$kind);
    $_SESSION=['user_id'=>$user['id'],'auth_version'=>$user['auth_version']];
}

function command(string $action,array $input): array {
    return Service::command($action,$input+['command_key'=>bin2hex(random_bytes(16))]);
}

function expectDenied(callable $action,string $message): void {
    try {
        $action();
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(),$message),'Unexpected error: '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}

$returned=in_array('--returned',$argv,true);
$files=[];
$db->beginTransaction();
try {
    actor('manager');
    check(!Auth::can('finance.write'),'Manager has finance.write in this fixture');
    $db->query('SELECT id FROM rental_number_guard WHERE id=1 FOR UPDATE');
    $party=(int)$db->query('SELECT MAX(id)+1 FROM parties')->fetchColumn();
    $object=(int)$db->query('SELECT MAX(id)+1 FROM rental_objects')->fetchColumn();
    $cadastre=(int)$db->query('SELECT MAX(id)+1 FROM cadastre')->fetchColumn();
    $label='Тест первого счёта бухгалтером';
    $db->prepare("INSERT INTO parties(id,name,inn,kpp,address,source_json) VALUES(?,?,'7701234560','770101001','Учебный адрес','{}')")->execute([$party,$label]);
    $db->prepare("INSERT INTO cadastre(id,number,area,type,source_json) VALUES(?,?,20,'Офис','{}')")->execute([$cadastre,'77:01:000000:'.$cadastre]);
    $db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES(?,?, 'Офис',20,?,'{}')")->execute([$object,$label,$cadastre]);
    $start=new DateTimeImmutable('first day of next month');
    $id=(int)command('contract.create',['party_id'=>$party,'start_date'=>$start->format('Y-m').'-16','end_date'=>$start->modify('+3 months')->format('Y-m-t'),
        'document_date'=>date('Y-m-d'),'amount'=>'100000.00','objects'=>[$object],'term_amount'=>[$object=>'100000.00'],'intent'=>'submit'])['id'];
    $contract=static fn()=>Service::get($db,'contracts',$id);
    $partyInput=static fn()=>['id'=>$party,'version'=>Service::get($db,'parties',$party)['version']];
    $contractInput=static fn()=>['id'=>$id,'version'=>$contract()['version']];
    $issued=max(date('Y-m-d'),$contract()['document_date'] ?? '');
    check($contract()['status']==='legal' && !$contract()['signed'],'Expected unsigned project at lawyer stage');
    check(!InitialInvoice::can($contract(),InitialInvoice::ISSUE),'Manager cannot issue a first invoice');
    check(!InitialInvoice::can($contract(),InitialInvoice::DUE),'Manager cannot set the due date');
    check(!InitialInvoice::preview($db,$contract(),$issued)['rows'],'Missing legal terms block the plan');

    $filename='company-card-'.bin2hex(random_bytes(8)).'.pdf';
    $folder=APP_ROOT.'/.local/documents';
    if (!is_dir($folder)) mkdir($folder,0700,true);
    $path=$folder.'/'.$filename;
    $files[]=$path;
    file_put_contents($path,"%PDF-1.4\n% Local legal-review evidence\n%%EOF\n");
    $fileId=bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime) VALUES(?,'party',?,?,'party-source',?,?,?,'application/pdf')")
        ->execute([$fileId,$party,$partyInput()['version'],'Учебная карточка предприятия.pdf',basename($path),hash_file('sha256',$path)]);

    actor('lawyer');
    $terms=$contractInput()+['lease_form'=>'D17','multiple'=>'3','confirmed'=>'1','reason'=>'Учебный договор, три месячные ставки'];
    expectDenied(fn()=>command(InitialInvoice::TERMS,array_replace($terms,['multiple'=>'-1'])),'кратность');
    expectDenied(fn()=>command(InitialInvoice::TERMS,array_replace($terms,['multiple'=>'1.5'])),'кратность');
    command(InitialInvoice::TERMS,$terms);

    actor('manager');
    $plan=InitialInvoice::preview($db,$contract(),$issued);
    check(count($plan['rows'])===3,'Expected rent and security: '.implode(' ',$plan['questions']));
    check(array_column($plan['rows'],'amount')[2]==='300000.00','Three monthly rates must yield 300000.00');
    $issue=$contractInput()+['issued'=>$issued,'plan_token'=>$plan['token'],'confirmed'=>'1','command_key'=>bin2hex(random_bytes(16))];
    expectDenied(fn()=>Service::command(InitialInvoice::ISSUE,$issue),'Недостаточно прав');
    command(PartyLegalReview::SUBMIT,$partyInput()+['file_id'=>$fileId]);
    actor('accountant');
    expectDenied(fn()=>Service::command(InitialInvoice::ISSUE,$issue),'Юрист должен отдельно согласовать');
    $_GET=['id'=>$id,'issued'=>$issued];
    $page=InitialInvoiceCard::card();
    check(str_contains($page,'Юрист должен отдельно согласовать') && !str_contains($page,'Зарегистрировать первый счёт'),'Explain missing approval to accountant');
    actor('lawyer');
    expectDenied(fn()=>Service::command(InitialInvoice::ISSUE,$issue),'Недостаточно прав');
    command(PartyLegalReview::ACCEPT,$partyInput()+['file_id'=>$fileId,'verified'=>'1']);
    if (in_array('--first-rent-in-onec',$argv,true) || in_array('--first-rent-browser',$argv,true)) {
        [$partyRef,$contractRef,$sample,$item,$currency,$bank,$bankDirectory,$header]=array_map(
            static fn()=>\Modules\Integrations\Support::uuid(),range(1,8));
        $db->prepare("UPDATE parties SET source_json=? WHERE id=?")
            ->execute([json_encode(['Ref_Key'=>$partyRef],JSON_THROW_ON_ERROR),$party]);
        $legalFile=bin2hex(random_bytes(16));
        $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
            SELECT ?,'contract',?,1,'lawyer-file','Учебный согласованный договор.pdf',path,sha256,mime FROM rental_files WHERE id=?")
            ->execute([$legalFile,$id,$fileId]);
        $db->prepare("INSERT INTO rental_approvals(entity_type,entity_id,role,baseline_hash,file_id,actor_id)
            VALUES('contract',?,'lawyer',?,?,?)")->execute([$id,\Modules\Rental\Evidence::approvalSignature($db,$id,$legalFile),$legalFile,Auth::user()['id']]);
        $db->prepare("UPDATE contracts SET status='approved' WHERE id=?")->execute([$id]);
        $db->prepare("INSERT INTO rental_source_bindings VALUES('fixture','Catalog_ДоговорыКонтрагентов',?,'contract',?,'rental_contract','{}',?)")
            ->execute([$contractRef,$id,str_repeat('1',64)]);
        $bankNumber='40802810000000000001';
        $db->exec("UPDATE organization SET inn='390613939405',vat=5 WHERE id=1");
        $db->prepare("INSERT IGNORE INTO organization_bank_accounts
            VALUES('first-rent-fixture',1,'Учебный банк',?,'044525593','30101810200000000593',1,'{}')")->execute([$bankNumber]);
        $settings=['profile'=>'fixture','bank_account'=>$bank,'contracts'=>[$id=>['sample'=>$sample,'item'=>$item,'contract'=>$contractRef]]];
        $issuedInput=$contractInput()+['issued'=>$issued,'confirmed'=>'1'];
        actor('manager');
        expectDenied(fn()=>command(FirstRentInOnec::ACTION,$issuedInput),'Недостаточно прав');
        actor('accountant');
        $plan=FirstRentInOnec::confirmedPlan($db,$contract(),$issued);
        $details=FirstRentInOnec::details($db,$contract(),$plan,$settings);
        check($details['row']['from']===$start->format('Y-m').'-16' && count($plan['rows'])===3,
            'Only the first planned rent line should be selected, even when next month and security are present.');
        check(InitialInvoice::dateError($contract(),(new DateTimeImmutable($issued))->modify('-1 day')->format('Y-m-d'))!==null,
            'Dates earlier than the agreement must be refused.');
        expectDenied(fn()=>FirstRentInOnec::reserve($db,Auth::user(),$contract(),$issuedInput+['plan_token'=>'wrong'],$settings),
            'Расчёт изменился');
        if (in_array('--first-rent-browser',$argv,true)) {
            check($details['row']['period']===\Modules\Rental\JanuaryRentBilling::PERIOD,'Browser preview uses the admitted January fixture period.');
            $reflection=new ReflectionClass(\Modules\Integrations\YakovlevSandbox::class);
            $fixture=$settings+['scope'=>'yakovlev-fixed-rent-invoice-draft','period'=>$details['row']['period'],
                'base'=>$reflection->getReflectionConstant('PRODUCTION_BASE')->getValue()];
            file_put_contents(APP_ROOT.'/.local/january-preview-profile.json',json_encode($fixture,JSON_THROW_ON_ERROR));
            $db->commit();
            echo "First-rent browser fixture: $id\n";
            return;
        }

        $result=FirstRentInOnec::reserve($db,Auth::user(),$contract(),$issuedInput+['plan_token'=>$plan['token']],$settings);
        $key=$result['first_rent_key'];
        check(!$db->query('SELECT 1 FROM invoices WHERE contract_id='.(int)$id)->fetchColumn(),
            'Confirmation alone cannot create a local or remote invoice.');
        $db->commit();
        $org=\Modules\Integrations\OnecMapping::ORGANIZATION;
        $make=static fn(string $ref,array $fields): array=>$fields+['Ref_Key'=>$ref,'DeletionMark'=>false,'DataVersion'=>'AA==','IsFolder'=>false];
        $lease=$contract();
        $records=[
            $item=>$make($item,['Услуга'=>true]),
            $org=>$make($org,['ИНН'=>'390613939405']),
            $partyRef=>$make($partyRef,['ИНН'=>'7701234560','КПП'=>'770101001']),
            $currency=>$make($currency,['Code'=>'643']),
            $bank=>$make($bank,['НомерСчета'=>$bankNumber,'Банк_Key'=>$bankDirectory,'Валютный'=>false,
                'ВалютаДенежныхСредств_Key'=>$currency,'Owner'=>$org,'Owner_Type'=>'StandardODATA.Catalog_Организации']),
            $bankDirectory=>$make($bankDirectory,['Code'=>'044525593','КоррСчет'=>'30101810200000000593']),
            $header=>$make($header,[]),
            $contractRef=>$make($contractRef,['Owner_Key'=>$partyRef,'Организация_Key'=>$org,'ВалютаВзаиморасчетов_Key'=>$currency,
                'ВидДоговора'=>'СПокупателем','Номер'=>$lease['number'],'Дата'=>$lease['document_date'].'T00:00:00']),
            $sample=>$make($sample,['Posted'=>true,'ДоговорКонтрагента_Key'=>$contractRef,'Контрагент_Key'=>$partyRef,
                'Организация_Key'=>$org,'ВалютаДокумента_Key'=>$currency,'СтруктурнаяЕдиница_Key'=>$bank,
                'ЗаголовокСчета_Key'=>$header,'ОрганизацияПолучатель_Key'=>$org,
                'Услуги'=>[['Номенклатура_Key'=>$item,'СтавкаНДС'=>'НДС5','Содержание'=>'Аренда офиса за декабрь 2026 г.']]]),
        ];
        $posts=0;
        $exchange=static function(string $method,string $url,array $headers,?array $body) use
            (&$records,&$posts,$make,$key,$contractRef,$details): array {
            $path=rawurldecode(parse_url($url,PHP_URL_PATH));
            preg_match("/\(guid'([a-f0-9-]+)'\)/",$path,$matches);
            $ref=$matches[1]??'';
            if ($method==='GET') return isset($records[$ref]) ? [200,$records[$ref]] : [404,[]];
            check($method==='POST' && str_contains($path,'Document_СчетНаОплатуПокупателю'),
                'Only the invoice collection can receive writes.');
            $posts++;
            if (str_ends_with($path,'/Post')) {
                check($ref===$key,'Posting must use the original invoice.');
                $records[$key]['Posted']=true;
                return [503,[]]; // The write reached 1C but its response was lost.
            }
            check($body['Ref_Key']===$key && $body['ДоговорКонтрагента_Key']===$contractRef
                && $body['СуммаДокумента']->decimal===$details['row']['amount'] && count($body['Товары'])===1,
                'The invoice must contain the agreed first period only, under the exact 1C contract.');
            $records[$key]=\Modules\Integrations\Support::decode(\Modules\Integrations\OnecMapping::json($body))
                +$make($key,['Posted'=>false,'Number'=>'УЧ-110']);
            return [201,['Ref_Key'=>$key]];
        };
        $existing=true;
        $client=new \Modules\Rental\RentInvoiceOnec(new \Modules\Integrations\YakovlevSandbox([], $item,(int)Auth::user()['id'],
            exchange:$exchange,closing:['invoice'=>$key,'rent_invoice'=>true]));
        $local=['settings'=>$settings,'transport'=>$client,'assert_available'=>static function(
            PDO $db,array $contract,array $periods,string $ownKey
        ) use (&$existing): void {
            \Modules\Rental\FixedRentInvoiceHistory::assertCurrent($db,$contract,$periods,$ownKey);
            if ($existing) throw new RuntimeException('В 1С уже есть счёт за выбранный период.',409);
        }];
        expectDenied(fn()=>FirstRentInOnec::run($id,$key,$local),'В 1С уже есть счёт');
        check($posts===0,'A known duplicate cannot call the write transport.');
        $existing=false;
        expectDenied(fn()=>FirstRentInOnec::run($id,$key,$local),'1С не подтвердила результат');
        check($posts===2,'The acknowledgement loss must preserve the initial attempt.');
        check(str_contains(FirstRentInOnec::run($id,$key,$local),'УЧ-110') && $posts===2,
            'Retry must read the previously posted document without posting a second time.');
        check(str_contains(FirstRentInOnec::run($id,$key,$local),'уже сохранён') && $posts===2,
            'The confirmed attempt must stay idempotent.');
        $invoice=Service::get($db,'invoices',FirstRentInOnec::job($db,$id)['invoice_id']);
        check($invoice['amount']===$details['row']['amount'] && $invoice['number']==='УЧ-110'
            && $invoice['period']===$details['row']['period'] && !$contract()['signed'],
            'ERP must store only the confirmed invoice and leave the agreement unsigned.');
        $q=$db->prepare("SELECT COUNT(*) FROM rental_delivery_intents
            WHERE (entity_type='contract' AND entity_id=?) OR (entity_type='invoice' AND entity_id=?)");
        $q->execute([$id,$invoice['id']]);
        check((int)$q->fetchColumn()===0,'The new route cannot enqueue an invoice delivery.');
        echo "PASS: accountant-only first rent, duplicate check, exact 1C contract, lost response recovery and no delivery.\n";
        return;
    }


    if ($returned) {
        command('contract.return',$contractInput()+['reason'=>'Уточнить условия подписания']);
        $issue['version']=$contract()['version'];
        $issue['plan_token']=InitialInvoice::preview($db,$contract(),$issued)['token'];
    }

    actor('accountant');
    $db->prepare("UPDATE parties SET email='different@example.invalid' WHERE id=?")->execute([$party]);
    expectDenied(fn()=>Service::command(InitialInvoice::ISSUE,$issue),'Юрист должен отдельно согласовать');
    $db->prepare("UPDATE parties SET email=NULL WHERE id=?")->execute([$party]);
    $original=file_get_contents($path);
    file_put_contents($path,'changed file');
    expectDenied(fn()=>Service::command(InitialInvoice::ISSUE,$issue),'целостности документа');
    file_put_contents($path,$original);
    check(!InitialInvoice::issuedFor($db,$id),'Rejected commands must not create invoices');
    expectDenied(fn()=>Service::command(InitialInvoice::ISSUE,$issue),'Подтвердите сроки оплаты');
    command(InitialInvoice::DUE,$contractInput()+['reason'=>'Учебный индивидуальный срок','confirmed'=>'1',
        'due_part'=>'security','due'=>$start->format('Y-m-d')]);
    $issue['plan_token']=InitialInvoice::preview($db,$contract(),$issued)['token'];
    check(str_contains(InitialInvoiceCard::card(),'Зарегистрировать первый счёт'),'Accountant registration button absent after approval');

    $result=Service::command(InitialInvoice::ISSUE,$issue);
    foreach ($result['pdf_ids'] as $fileId) {
        $query=$db->prepare('SELECT path FROM rental_files WHERE id=? AND mime=?');
        $query->execute([$fileId,'application/pdf']);$path=Documents::directory().'/'.basename($query->fetchColumn());
        $files[]=$path;
        check(str_starts_with(file_get_contents($path),'%PDF-'),'Expected PDF for each issued invoice');
    }
    check(count($result['invoice_ids'])===3,'Expected three initial invoices');
    check(Service::command(InitialInvoice::ISSUE,$issue)['invoice_ids']===$result['invoice_ids'],'Exact command replay should return the original invoices');
    $issue['command_key']=bin2hex(random_bytes(16));
    check(Service::command(InitialInvoice::ISSUE,$issue)['invoice_ids']===$result['invoice_ids'],'New click must return existing invoices');
    check(count(InitialInvoice::issuedFor($db,$id))===3,'No duplicate invoices');
    $new=$contract();
    check($new['status']===($returned?'returned':'legal') && !$new['signed'],'Billing must preserve the unsigned agreement stage');
    check(!str_contains(InitialInvoiceCard::card(),'Зарегистрировать первый счёт'),'Hide registration after success');
    if (!$returned) {
        actor('lawyer');
        $beforeTerms=InitialInvoice::approvalTerms($db,$id);
        $beforeReceipt=InitialInvoice::receipt($db,$id);
        $multiple=$beforeReceipt['condition']['multiple'];
        check(str_contains(SourceCards::show(),'name="multiple" min="0" step="1" value="'.$multiple.'"'),
            'The legal form shows the registered multiplier');
        expectDenied(fn()=>command(LegalHandoff::SECURITY_MULTIPLE,$contractInput()+['multiple'=>(string)($multiple+1)]),
            'Укажите кратность из зарегистрированных первых счетов');
        command(LegalHandoff::SECURITY_MULTIPLE,$contractInput()+['multiple'=>(string)$multiple]);
        check(InitialInvoice::legalSecurityMultiple($db,$new)===$multiple && InitialInvoice::approvalTerms($db,$id)===$beforeTerms
            && InitialInvoice::receipt($db,$id)===$beforeReceipt, 'Legal confirmation preserves the issued calculation and invoice receipt');
    }
    echo 'PASS accountant issue with legal approval, denied roles and stale evidence, PDF attachments, dates/security and idempotency',PHP_EOL;
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
        foreach ($files as $path) if (is_file($path)) unlink($path);
    }
}
