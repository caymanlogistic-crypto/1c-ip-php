<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\{Auth,DB};
use Modules\Integrations\{Config,OnecMapping,Support};
use Modules\Rental\{Documents,Importer,Service,VariableExpensePrint,VariableExpenseInvoice,VariableExpenseIssue,VariableExpensePartTwo,VariableExpensePrimary,VariableExpenseReport,VariableExpenseRules,VariableExpenseWasteDocument,
    VariableExpenseInvoiceLines,VariableExpenseRulesPage,VariableExpenseScope,VariableExpenses,VariableExpensesPage,VariableExpenseUpd};

function expectPartTwo(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function expectSettingsForbidden(callable $request,string $message): void
{
    try {
        $request();
    } catch (RuntimeException $error) {
        expectPartTwo($error->getCode()===403,$message);
        return;
    }
    throw new RuntimeException($message);
}

$db=DB::pdo();
expectPartTwo(PHP_SAPI==='cli' && !getenv('APP_STAND') && !getenv('IPPHP_ALLOW_EXTERNAL')
    && in_array($db->query('SELECT DATABASE()')->fetchColumn(),
        ['ip_ya_php_scratch_variable_expenses_test','ip_ya_php_scratch_waste_diadoc'],true),
    'Use a separate variable expenses fixture database without provider profiles.');
$scope=VariableExpenseScope::Second;
$month=VariableExpenses::MONTH;
$browser=($argv[1] ?? '')==='--browser-fixture';
$wasteBrowser=($argv[1] ?? '')==='--waste-archive-browser-fixture';
$settingsPath=APP_ROOT.'/.local/onec-yakovlev-variable-expenses-2026-11-part-2.json';
expectPartTwo(!is_file($settingsPath),'Remove the local provider profile before running the fixtures.');
$db->beginTransaction();
try {
    $actor=$db->prepare('INSERT INTO users(username,name,password_hash,role) VALUES(?,?,?,?)');
    $password=password_hash('variable-fixture-local',PASSWORD_DEFAULT);
    $actor->execute(['variable-2-accountant','Бухгалтер · учебные данные',$password,'accountant']);
    $accountant=(int)$db->lastInsertId();
    $db->exec("INSERT IGNORE INTO role_permissions(role_id,permission_key) VALUES('accountant','integrations.read')");
    $actor->execute(['variable-2-manager','Менеджер · учебные данные',$password,'manager']);
    $manager=(int)$db->lastInsertId();
    $actor->execute(['variable-2-admin','Системный администратор · учебные данные',$password,'admin']);
    $admin=(int)$db->lastInsertId();
    $db->exec("INSERT INTO roles(id,name) VALUES('variable-2-delegated','Учебный администратор с делегированными правами')");
    $db->exec("INSERT INTO role_profiles(role_id,kind) VALUES('variable-2-delegated','accountant')");
    $db->exec("INSERT INTO role_permissions(role_id,permission_key) VALUES('variable-2-delegated','*')");
    $actor->execute(['variable-2-delegate','Делегированный администратор · учебные данные',$password,'variable-2-delegated']);
    $delegate=(int)$db->lastInsertId();

    $positions=VariableExpensePartTwo::offices();
    $cadastre=$db->prepare("INSERT INTO cadastre(id,number,area,source_json) VALUES(?,?,1500,'{}')");
    $object=$db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES(?,?,'Офис',?,?,'{}')");
    $party=$db->prepare("INSERT INTO parties(id,name,source_json) VALUES(?,?,'{}')");
    $contract=$db->prepare("INSERT INTO contracts(id,number,party_id,start_date,end_date,status,source_json) VALUES(?,?,?,?,?,'active','{}')");
    $rel=$db->prepare('INSERT INTO contract_objects(contract_id,object_id) VALUES(?,?)');
    $known=[
        201=>[['127',1,18],['159',19,30]],206=>[['153',1,30]],207=>[['134',1,30]],208=>[['138',1,30]],304=>[['143',1,30]],
        '301-303 и 305-315'=>[['120',1,30]],413=>[['130',1,30]],414=>[['142',1,30]],409=>[['125',1,10],['158',11,30]],
        404=>[['133',1,30]],412=>[['135',1,30]],407=>[['156',1,30]],408=>[['128',1,28],['160',29,30]],
        403=>[['150',1,30]],411=>[['146',1,30]],406=>[['141',1,30]],402=>[['150',1,30]],410=>[['151',1,30]],401=>[['115',1,30]],
    ];
    $byCadastre=$byContract=[];
    $exact=['125'=>[1033,1004],'158'=>[1053,1004],'141'=>[1040,1027],'142'=>[1032,1025]];
    $ruleSources=[];
    $index=420000;
    foreach ($positions as $position) {
        $index++;
        $name=$position['name'];
        $number=$position['cadastre'];
        if (!isset($byCadastre[$number])) {
            $cadastre->execute([$index,$number]);
            $byCadastre[$number]=$index;
        }
        $object->execute([$index,$name,$name==='404'?'77.6':$position['area'],$byCadastre[$number]]);
        foreach ($known[$name] ?? [] as [$number,$from,$until]) {
            if (!isset($byContract[$number])) {
                [$id,$owner]=$exact[$number] ?? [425000+(int)$number,426000+(int)$number];
                if ($number!=='158') $party->execute([$owner,'Учебный арендатор №'.$number]);
                $contract->execute([$id,$number,$owner,sprintf('2026-11-%02d',$from),sprintf('2026-11-%02d',$until)]);
                $byContract[$number]=$id;
            }
            $rel->execute([$byContract[$number],$index]);
        }
        foreach ($position['rules'] as $rule) {
            if (($rule['mode'] ?? '')==='excluded') continue;
            $ruleSources[VariableExpensePartTwo::sourceId($rule)]=$rule;
        }
    }

    $doc=$db->prepare("INSERT INTO external_documents(id,provider,source_id,document_date,number,title,amount,raw_sha256,raw_path,batch_id)
        VALUES(?,?,?,?,?,'Учебный оригинал',?,?,?,?)");
    $details=$db->prepare("INSERT INTO external_document_details(document_id,account_display,search_text) VALUES(?,?,'')");
    $file=$db->prepare("INSERT INTO external_files(id,document_id,source_id,filename,mime,sha256,byte_size,private_path,provenance)
        VALUES(?,?,?,'receipt.pdf','application/pdf',?,?,?,'native')");
    $store=Config::store();
    $cache=APP_ROOT.'/runtime/variable-expense-pdf-v1';
    if (!is_dir($cache)) mkdir($cache,0700,true);
    $documents=[];
    foreach ($ruleSources as $key=>$rule) {
        $provider=$rule['provider'];
        if ($rule['key']==='77660001012162') continue;
        $imported=$provider==='ecotechprom'?'diadoc':$provider;
        $uuid=Support::uuid();
        $raw=Importer::json(['period'=>'2026-11-01','charge'=>'300.00','charge_correct'=>'0.00','total'=>'900.00']);
        $pdf='%PDF-fixture-'.$uuid;
        $sha=hash('sha256',$pdf);
        $date=$provider==='pik'?'2026-11-01':'2026-12-03';
        $amount=$provider==='mosvodokanal'?'122.00':'300.00';
        $doc->execute([$uuid,$imported,$uuid,$date,$rule['key'],$amount,hash('sha256',$raw),$store->put('raw',$raw),$uuid]);
        $details->execute([$uuid,$rule['key']]);
        $file->execute([$uuid,$uuid,$uuid,$sha,strlen($pdf),$store->put('native',$pdf)]);
        if ($provider==='pik') {
            $electricity=$rule['key']==='110505600168'?'Электроэнергия':'Электроэнергия пик';
            $layout="Виды услуг\nСодержание помещения 100,00 м2 1,00 100,00\n"
                ."Горячее водоснабжение 100,00 м3 1,00 100,00\n"
                .$electricity." 100,00 кВт.ч 1,00 100,00\nВсего к оплате за Услуги\n";
        } elseif ($provider==='mosvodokanal') {
            $layout="Водоснабжение (учебное) куб.м 100.00 1.00 100.00 0.00 22.00 122.00\n";
        } else {
            $layout='';
            $documents[$key]=['period'=>$month,'pdf'=>$uuid,'sha256'=>$sha,'rows'=>[
                ['amount'=>'300.00','rate'=>'1.00','quantity'=>'300.00','correction'=>'0.00'],
            ]];
        }
        if ($layout!=='') {
            $signature=hash_hmac('sha256','variable-expense-pdf-v1:'.$sha.':'.$layout,Config::key());
            file_put_contents($cache.'/'.$sha,$signature.$layout);
        }
    }
    $fact=$db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
        ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)');
    $fact->execute(['rental_variable_expense_part_two_evidence',$month,Importer::json(['documents'=>$documents])]);

    $first=VariableExpenses::registry($db,$month);
    $second=VariableExpenses::registry($db,$month,$scope);
    expectPartTwo(count($second['rooms'])===22 && $second['summary']['rented']===19 && count($second['groups'])===21
        && $second['summary']['vacant']===3 && count($first['rooms'])===23,'The two November registries retain their own occupancy.');
    expectPartTwo($second['summary']['expected']===27 && $second['summary']['received']===26,'Supplier documents are counted once.');
    expectPartTwo($second['groups'][$byContract['127']]['rooms'][201]['days']===range(1,18)
        && $second['groups'][$byContract['159']]['rooms'][201]['days']===range(19,30)
        && $second['groups'][1053]['rooms'][409]['days']===range(11,30)
        && $second['groups'][$byContract['160']]['rooms'][408]['days']===range(29,30),'The contract periods cover each day once.');
    $office=$second['groups'][1032]['rooms'][414];
    $main=array_filter($office['explanation'],static fn(array $item): bool=>$item['rule']['key']==='110505600223');
    $common=array_filter($office['explanation'],static fn(array $item): bool=>$item['rule']['key']==='110505600203' && $item['rule']['kind']==='corridor');
    expectPartTwo(reset($main)['rule']['denominator']==='118.9' && reset($common)['rule']['denominator']==='1311',
        '414 keeps separate main and corridor receipts.');
    $floor=array_filter($second['ruleState']['rules'],static fn(array $rule): bool=>$rule['key']==='110505600192' && $rule['kind']==='main');
    $row=reset($floor);
    expectPartTwo(bcadd(bcdiv(bcmul(bcadd($positions[304]['area'],$positions['301-303 и 305-315']['area'],4),'100',8),$row['base'],8),
        '0.005',2)==='101.77','The original over-allocation is left intact.');
    $noMes=array_filter($second['rooms'][201]['explanation'],static fn(array $item): bool=>$item['rule']['provider']==='mosenergo');
    $pik201=array_filter($second['groups'][$byContract['127']]['rooms'][201]['line_allocations'],
        static fn(array $line): bool=>$line['service']==='electricity');
    expectPartTwo(reset($noMes)['rule']['mode']==='excluded' && reset($noMes)['source']===null
        && count($pik201)===1 && reset($pik201)['key']==='110505600168'
        && $second['groups'][1032]['ready'] && !$second['groups'][$byContract['143']]['ready']
        && !$second['groups'][$byContract['133']]['ready'],'Explicit zero, missing electricity and area review are distinct.');

    $layout168="Виды услуг\nСодержание помещения 1,00 м2 15659,22 15659,22\n"
        ."Электроэнергия 1,00 кВт.ч 2325,07 2325,07\nВсего к оплате за Услуги\n";
    $parsed168=VariableExpenseInvoiceLines::fromLayout('pik',$layout168,'17984.29','0.00');
    expectPartTwo($parsed168[1]['service']==='electricity' && $parsed168[1]['amount']==='2325.07',
        'PIK electricity without a tariff suffix is included in the documented total.');
    try {
        VariableExpenseInvoiceLines::fromLayout('pik',$layout168,'17984.31','0.00');
        throw new LogicException('A mismatching supplier total was accepted.');
    } catch (RuntimeException $error) {
        expectPartTwo($error->getCode()===409,'Supplier reconciliation remains strict.');
    }
    $wrapped="Виды услуг\nЭЭ_ОДН расчет по КПУ 2248,990\n  кВт-ч 7,48 16822,45 0,00 0,00 0,00\n"
        ."1314,200\nCодержание помещения м2 63,49 83438,56 0,00 0,00 0,00\n0\n"
        ."1314,200\nМытье окон м2 4,95 6505,29 0,00 0,00 0,00\n0\n"
        ."1314,200\nОбеспечение безопасности м2 30,00 39426,00 0,00 0,00 0,00\n0\n"
        ."Содержание придомовой 1314,200\nм2 12,64 16611,49 0,00 0,00 -5,40\nтерритории 0\nВсего к оплате за Услуги\n";
    $parsed=VariableExpenseInvoiceLines::fromLayout('pik',$wrapped,'162803.79','-5.40',partTwo:true);
    expectPartTwo(array_column($parsed,'service')===['common_electricity','maintenance','windows','security','territory']
        && $parsed[0]['quantity']==='2248.990' && $parsed[4]['correction']==='-5.40',
        'Part two restores wrapped electricity and area rows with their quantities and corrections.');
    foreach ([[false,'162803.79'],[true,'162803.81']] as [$partTwo,$total]) {
        try {
            VariableExpenseInvoiceLines::fromLayout('pik',$wrapped,$total,'-5.40',partTwo:$partTwo);
            throw new LogicException('A wrapped table was accepted without a matching part-two total.');
        } catch (RuntimeException $error) {
            expectPartTwo($error->getCode()===409,'Part one and the supplier total check keep their existing behavior.');
        }
    }

    $rules404=array_filter($second['ruleState']['rules'],static fn(array $rule): bool=>
        $rule['mode']==='area' && in_array('404',$rule['offices'],true));
    $corridor404=array_filter($rules404,static fn(array $rule): bool=>
        $rule['provider']==='pik' && $rule['kind']==='corridor' && $rule['key']==='110505600203');
    $corridor404Id=array_key_first($corridor404);
    $proposed=$second['ruleState'];
    $proposed['rules'][$corridor404Id]=array_replace($rules404[$corridor404Id],
        ['areas'=>['404'=>'77.6'],'reference'=>'Учебное основание только для ЛС 203','revision'=>1]);
    $partial404=VariableExpenses::registry($db,$month,$scope,$proposed)['rooms'][404];
    expectPartTwo(isset($partial404['area_review']) && !str_contains($partial404['area_review'],'110505600203 (Общий расход ПИК)')
        && str_contains($partial404['area_review'],'ТКО') && $partial404['allocations'][0]['allocated_total']===null,
        'A documented exception resolves only its rule and retains the remaining scope of review.');
    foreach ($rules404 as $id=>$rule) $proposed['rules'][$id]=array_replace($rule,
        ['areas'=>['404'=>'77.6'],'reference'=>'Учебное основание для конкретного правила','revision'=>1]);
    $confirmed404=VariableExpenses::registry($db,$month,$scope,$proposed)['rooms'][404];
    expectPartTwo(!isset($confirmed404['area_review']),'The area review clears when all area rules have documented exceptions.');

    if ($browser) {
        $db->commit();
        echo "Local browser fixture ready. Contract 142 internal ID 1032.\n";
        exit;
    }

    $_SESSION=['user_id'=>$manager,'auth_version'=>1];
    try {
        Modules\Rental\VariableExpensesPage::page($month,$scope);
        throw new LogicException('Manager reached a finance registry.');
    } catch (RuntimeException $error) {
        expectPartTwo($error->getCode()===403,'Manager receives a server-side refusal.');
    }
    $_GET=['export'=>'xlsx'];
    try {
        VariableExpensesPage::page($month,$scope);
        throw new LogicException('Manager downloaded the calculation.');
    } catch (RuntimeException $error) {
        expectPartTwo($error->getCode()===403,'The direct workbook route enforces finance access.');
    }
    $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
    foreach ([[$month,VariableExpenseScope::First],['2026-12',$scope]] as [$exportMonth,$exportScope]) {
        try {
            VariableExpensesPage::page($exportMonth,$exportScope);
            throw new LogicException('Downloaded an unsupported calculation workbook.');
        } catch (RuntimeException $error) {
            expectPartTwo($error->getCode()===404,'The export is limited to the configured part-two period.');
        }
    }
    $workbook=VariableExpensesPage::page($month,$scope);
    expectPartTwo(str_starts_with($workbook,"PK\x03\x04"),'An accountant can download an XLSX package.');
    $workbookPath=tempnam(sys_get_temp_dir(),'variable-expense-excel-test-');
    try {
        file_put_contents($workbookPath,$workbook);
        $zip=new ZipArchive();
        expectPartTwo($zip->open($workbookPath)===true,'Verify the workbook views in the original package.');
        try {
            $book=new DOMDocument();
            expectPartTwo($book->loadXML($zip->getFromName('xl/workbook.xml'),LIBXML_NONET),'Workbook XML is readable.');
            $tabs=iterator_to_array($book->getElementsByTagName('sheet'));
            $view=$book->getElementsByTagName('workbookView')->item(0);
            expectPartTwo(array_map(static fn(DOMElement $tab): string=>$tab->getAttribute('name'),$tabs)
                ===['Распределение','Строки расчёта']
                && in_array($tabs[0]->getAttribute('state'),['','visible'],true)
                && $view?->getAttribute('showSheetTabs')==='1'
                && $view->getAttribute('activeTab')==='0',
                'The workbook opens on the visible allocation sheet.');
        } finally {
            $zip->close();
        }
    } finally {
        unlink($workbookPath);
    }
    $_GET=[];
    $exportButton='export=xlsx';
    expectPartTwo(str_contains(VariableExpensesPage::page($month,$scope),$exportButton)
        && !str_contains(VariableExpensesPage::page($month,VariableExpenseScope::First),$exportButton)
        && !str_contains(VariableExpensesPage::page('2026-12',$scope),$exportButton),
        'The export button appears only on the configured part-two registry.');
    $templates=[];
    foreach ([
        'Переменная часть арендной платы (содержание помещения)',
        'Переменная часть арендной платы (электроэнергия)',
        'Переменная часть арендной платы (горячее водоснабжение)',
        'Переменная часть арендной платы (холодное водоснабжение)',
        'Возмещение расходов по приему, транспортированию, обработке, обезвреживанию, утилизации, захоронению ТКО',
    ] as $label) {
        $templates[]=['item'=>Support::uuid(),'item_name'=>$label,'unit'=>'м³','print_label'=>$label];
    }
    file_put_contents($settingsPath,Importer::json(['type'=>$scope->value,'scope'=>'yakovlev-variable-expense-invoice-draft',
        'month'=>$month,'invoice_header'=>Support::uuid(),'contracts'=>[],
        'billing'=>array_fill_keys(array_keys($second['groups']),['lines'=>$templates])]));
    try {
        putenv('APP_STAND=ui');
        $groups=VariableExpenses::registry($db,$month,$scope)['groups'];
        $ready=VariableExpenseIssue::selection($groups,[],'mass');
        expectPartTwo(count($ready)>5 && isset($ready[$byContract['127']]) && !isset($ready[$byContract['143']]),
            'Canonical pricing enables invoice selection only for contracts with complete evidence and reconciled lines.');

        $db->exec('SAVEPOINT office_404_revisions');
        $fullProfiles=file_get_contents($settingsPath);
        try {
            $controls=array_fill_keys([$byContract['127'],$byContract['159']],true);
            $profiles=Importer::decodeExact($fullProfiles);
            $profiles['billing']=array_intersect_key($profiles['billing'],$controls);
            file_put_contents($settingsPath,Importer::json($profiles));
            $withExactTariff=$documents;
            $withExactTariff['mosenergo:77660001012119']['rows']=[
                ['amount'=>'49134.01','rate'=>'8.042960','quantity'=>'6108.946','correction'=>'0.00'],
            ];
            $fact->execute([VariableExpensePrimary::FACT,$month,Importer::json(['documents'=>$withExactTariff])]);
            $initial=VariableExpenses::registry($db,$month,$scope);
            $_SESSION=['user_id'=>$admin,'auth_version'=>1];
            $saveArea=static function(string $id,string $office,string $area)use($db,$month,$scope): void {
                $state=VariableExpenseRules::read($db,$month);
                $rule=$state['rules'][$id];
                $input=['month'=>$month,'type'=>$scope->value,'rule'=>$id,'version'=>(string)$state['version'],
                    'provider'=>$rule['provider'],'account'=>$rule['key'],'kind'=>$rule['kind'],'service'=>$rule['service'],
                    'mode'=>$rule['mode'],'base'=>$rule['base'],'offices'=>$rule['offices'],'area_office'=>$office,'area'=>$area,
                    'command_key'=>Support::uuid()];
                [,,$proposed]=VariableExpenseRules::validate($db,$month,$input,$state);
                $input['preview']=VariableExpenseRules::signature($month,$id,$proposed);
                Service::command(VariableExpenseRules::SAVE,$input);
            };
            foreach (array_keys($rules404) as $id) $saveArea($id,'404','77.6');
            $ruleFact='rental_variable_expense_part_two_rules';
            $raw=\Modules\Rental\UpdEvidence::fact($db,$ruleFact,$month);
            foreach ($rules404 as $id=>$rule) $raw['changed'][$id]=$rule['offices'];
            $fact->execute([$ruleFact,$month,Importer::json($raw)]);
            $revisionFive=VariableExpenses::registry($db,$month,$scope);
            $officeId=$byContract['133'];
            $current404=$revisionFive['groups'][$officeId];
            expectPartTwo($revisionFive['ruleState']['version']===5 && $current404['ready'] && $current404['rule_review']
                && $current404['invoice_format_problem']===null,
                'Five old-style area exceptions affect the 404 calculation. Its supplier VAT tariff fits the invoice format.');
            foreach ($revisionFive['groups'] as $id=>$group) {
                if ($id===$officeId) continue;
                expectPartTwo(empty($group['rule_review']) && ($group['calculated_gross'] ?? null)===($initial['groups'][$id]['calculated_gross'] ?? null),
                    'A shared revision does not ask other offices to review unchanged applied terms.');
            }
            $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
            Service::command(VariableExpenses::REVIEW,['month'=>$month,'type'=>$scope->value,'id'=>$officeId,
                'basis'=>$current404['basis'],'version'=>'0','command_key'=>Support::uuid()]);
            $accepted404=VariableExpenses::registry($db,$month,$scope)['groups'][$officeId];
            expectPartTwo(!$accepted404['rule_review'] && $accepted404['saved']['review_basis']===$current404['basis']
                && $accepted404['invoice_format_problem']===null
                && array_keys(VariableExpenseIssue::selection(array_intersect_key($revisionFive['groups'],$controls),[],'mass'))===array_keys($controls),
                'The existing review fingerprint coexists with the two eligible office 201 contracts.');
            $reviewNamespace=$scope->namespace('rental_variable_expenses_part_one');
            $legacyReview=$accepted404['saved'];
            unset($legacyReview['effective_review_basis']);
            $fact->execute([$reviewNamespace,$month.':'.$officeId,Importer::json($legacyReview)]);
            expectPartTwo(!VariableExpenses::registry($db,$month,$scope)['groups'][$officeId]['rule_review'],
                'An approval from before the new fingerprint still matches the unchanged original basis.');
            $fact->execute([$reviewNamespace,$month.':'.$officeId,Importer::json($accepted404['saved'])]);
            $mes=array_values(array_filter($accepted404['rooms'][404]['line_allocations'],
                static fn(array $line): bool=>$line['provider']==='mosenergo'))[0];
            $mesQuote=VariableExpensePartTwo::pricing([404=>[$mes]],['electricity'=>['item'=>'fixture']],[],'0.00',$month);
            expectPartTwo($mes['source_amount']==='59943.49' && $mes['source_amount_without_supplier_vat']==='49134.01'
                && $mes['rate']==='8.042960' && $mes['quantity']==='6108.946' && $mes['amount']==='3547.27' && $mes['allocated_quantity']==='361.597'
                && $mes['vat']==='177.36' && $mesQuote['lines'][0]['tariff']==='9.81'
                && $mesQuote['total']==='3724.63' && $mesQuote['rounding']['allowed'],
                'The source with 22% supplier VAT follows the office share, and invoicing uses 9.81 with separate 5% VAT.');
            $_SESSION=['user_id'=>$admin,'auth_version'=>1];
            $wasteRule=array_key_first(array_filter($rules404,static fn(array $rule): bool=>$rule['kind']==='waste'));
            $saveArea($wasteRule,'413','70');
            $anotherOffice=VariableExpenses::registry($db,$month,$scope);
            expectPartTwo(!$anotherOffice['groups'][$officeId]['rule_review']
                && $anotherOffice['groups'][$officeId]['basis']!==$current404['basis']
                && $anotherOffice['groups'][$officeId]['saved']['review_basis']===$current404['basis']
                && $anotherOffice['groups'][$byContract['130']]['rule_review'],
                'A prior approval remains valid after an unrelated edit of the same shared rule.');
            $replacement=$withExactTariff;
            $replacementId=Support::uuid();
            $replacementPdf='%PDF-fixture-'.$replacementId;
            $replacementSha=hash('sha256',$replacementPdf);
            $oldRaw=Importer::json(['period'=>'2026-11-01','charge'=>'49134.01']);
            $doc->execute([$replacementId,'mosenergo',$replacementId,'2026-12-03','NOV-MES-NEW','49134.01',
                hash('sha256',$oldRaw),$store->put('raw',$oldRaw),$replacementId]);
            $details->execute([$replacementId,'77660001012119']);
            $file->execute([$replacementId,$replacementId,$replacementId,$replacementSha,strlen($replacementPdf),$store->put('native',$replacementPdf)]);
            $replacement['mosenergo:77660001012119']['pdf']=$replacementId;
            $replacement['mosenergo:77660001012119']['sha256']=$replacementSha;
            $fact->execute([VariableExpensePrimary::FACT,$month,Importer::json(['documents'=>$replacement])]);
            expectPartTwo(VariableExpenses::registry($db,$month,$scope)['groups'][$officeId]['rule_review'],
                'Replacing the original PDF invalidates an approval even when the amounts and rule terms are unchanged.');
            $fact->execute([VariableExpensePrimary::FACT,$month,Importer::json(['documents'=>$withExactTariff])]);
            $saveArea($wasteRule,'404','78');
            expectPartTwo(VariableExpenses::registry($db,$month,$scope)['groups'][$officeId]['rule_review'],
                'A later real change to the already approved office requires another review.');
        } finally {
            $db->exec('ROLLBACK TO SAVEPOINT office_404_revisions');
            $db->exec('RELEASE SAVEPOINT office_404_revisions');
            file_put_contents($settingsPath,$fullProfiles);
            $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
        }
        $_GET=['upd'=>'1'];
        $updDialog=VariableExpensesPage::page($month,$scope);
        expectPartTwo(str_contains($updDialog,'Сначала выпустите счёт в 1С.') && !str_contains($updDialog,'Р‑СТРОЙ'),
            'The part-two UPD dialog explains its invoice prerequisite without mentioning a part-one contract.');
        $_GET=[];
        $firstId=$byContract['127'];
        $priced=$ready[$firstId];
        $items=[];
        foreach ($templates as $template) {
            $items[$template['item']]=['Ref_Key'=>$template['item'],'Description'=>$template['item_name'],
                'Услуга'=>true,'DataVersion'=>'fixture','IsFolder'=>false,'DeletionMark'=>false];
        }
        $textBasis='Договор аренды нежилых помещений № 127 от 01.11.2026';
        [$invoiceLines,$units]=(new ReflectionMethod(VariableExpenseInvoice::class,'invoiceLines'))->invoke(null,
            $priced['invoice_lines'],$items,[201=>range(1,18)],$textBasis);
        $reference=static fn(string $kind,string $key): array=>['type'=>OnecMapping::REFS[$kind],'key'=>$key,'version'=>'fixture'];
        $org=$reference('organization',OnecMapping::ORGANIZATION);
        $buyer=$reference('counterparty',Support::uuid());
        $gross=$priced['invoice_total'];
        $plan=['key'=>Support::uuid(),'contract'=>$firstId,'amount'=>$gross,'header'=>Support::uuid(),'units'=>$units,
            'description'=>'Переменные расходы за ноябрь', 'payer'=>['name'=>'Учебный покупатель'],'print_basis'=>$textBasis,
            'payee'=>['name'=>'Учебный поставщик','bankDetails'=>['account'=>str_repeat('1',20),'bank'=>'Банк',
                'bik'=>str_repeat('2',9),'correspondent_account'=>str_repeat('3',20)]],
            'data'=>['organization'=>$org,'counterparty'=>$buyer,'currency'=>$reference('currency',Support::uuid()),
                'contract'=>$reference('contract',Support::uuid())+['organization_key'=>$org['key'],'counterparty_key'=>$buyer['key']],
                'date'=>'2026-12-15','prices_include_vat'=>false,'total'=>$gross,'lines'=>$invoiceLines]];
        $adapter=new VariableExpenseInvoice($db,[],0);
        $body=(new ReflectionMethod(VariableExpenseInvoice::class,'body'))->invoke($adapter,$plan);
        $print=(new ReflectionMethod(VariableExpenseInvoice::class,'printData'))->invoke(null,$plan,$body,'');
        $readback=Importer::decodeExact(OnecMapping::json($body));
        $basis=VariableExpenseUpd::basis($readback);
        $previewHtml=VariableExpensePrint::html($db,$print,$priced['invoice_rounding']);
        expectPartTwo($basis['amount']===$gross && count($basis['lines'])===count($priced['invoice_lines'])
            && str_contains($previewHtml,'18.11.2026') && str_starts_with(Documents::renderPdf($previewHtml),'%PDF-'),
            'The same amount, line data and dates feed the actual PDF renderer, 1C payload and UPD basis.');
        $params=['month'=>$month,'type'=>$scope->value,'batch'=>'','mode'=>'one','party'=>$groups[$firstId]['contract']['party_id'],
            'command_key'=>Support::uuid()];
        $started=Service::command(VariableExpenseIssue::START,$params);
        expectPartTwo($started['suppress_notice']===true,'The issue dialog provides status without a duplicate success notice.');
        expectPartTwo(Service::command(VariableExpenseIssue::START,$params)===$started
            && VariableExpenseIssue::current($db,$scope)['targets']===[(int)$firstId]
            && VariableExpenseIssue::current($db)===[],'One trial is scoped and the same command returns the same batch.');
        $batch=VariableExpenseIssue::current($db,$scope);
        $transport=new class($db,[],0) extends VariableExpenseInvoice {
            public int $issued=0;
            public int $drafts=0;
            public int $rollbacks=0;
            public bool $failFirst=true;
            public function prepare(array $job): array
            {
                expectPartTwo(OnecMapping::expenseInvoiceTotal($job['calculated_lines'])===$job['amount'],
                    'The queue uses the same canonical lines and total.');
                return $job+['data'=>['verified'=>true]];
            }
            public function issue(array $job): array
            {
                $this->issued++;
                return ['number'=>'TRAIN-127','date'=>'2026-12-15','version'=>'fixture'];
            }
            public function draft(array $job,callable $save): array
            {
                if ($this->failFirst) {
                    $this->failFirst=false;
                    throw new RuntimeException('DIADOC_LOCAL_RECEIPT');
                }
                $this->drafts++;
                return $job+['edo'=>'draft','draft'=>'fixture-draft'];
            }
            public function rollback(array $job): void
            {
                $this->rollbacks++;
            }
        };
        $process=new ReflectionMethod(VariableExpenseIssue::class,'process');
        $process->invokeArgs(null,[$db,&$batch,(int)$firstId,$transport]);
        expectPartTwo($batch['jobs'][$firstId]['state']==='failed' && isset($batch['jobs'][$firstId]['invoice']),
            'A failed draft retains the read-back invoice receipt.');
        $batch['state']='finished';
        $fact->execute([$scope->namespace('rental_variable_expense_issue'),$month,Importer::json($batch)]);
        $resumed=Service::command(VariableExpenseIssue::RESUME,array_replace($params,['batch'=>$batch['key'],'command_key'=>Support::uuid()]));
        expectPartTwo($resumed['suppress_notice']===true,'Continuing issuance also leaves status in the dialog.');
        $batch=VariableExpenseIssue::current($db,$scope);
        $process->invokeArgs(null,[$db,&$batch,(int)$firstId,$transport]);
        expectPartTwo($transport->issued===1 && $transport->drafts===1 && $batch['jobs'][$firstId]['state']==='complete',
            'Continuing reuses the invoice and completes a single draft.');
        $batch['state']='finished';
        $fact->execute([$scope->namespace('rental_variable_expense_issue'),$month,Importer::json($batch)]);
        $updInput=['month'=>$month,'type'=>$scope->value,'batch'=>'','mode'=>'one','party'=>$groups[$firstId]['contract']['party_id'],
            'command_key'=>Support::uuid()];
        Service::command(VariableExpenseUpd::START,$updInput);
        $upd=VariableExpenseUpd::current($db,$scope);
        $invoiceKey=$batch['jobs'][$firstId]['key'];
        expectPartTwo($upd['targets']===[$invoiceKey] && $upd['jobs'][$invoiceKey]['date']==='2026-11-18'
            && VariableExpenseUpd::current($db)===[],'The scoped UPD uses the same posted invoice and the last day.');
        $upd['state']='finished';
        $upd['jobs'][$invoiceKey]['state']='complete';
        $upd['jobs'][$invoiceKey]['case']=['fixture'=>true];
        $fact->execute([$scope->namespace('rental_variable_expense_upd'),$month,Importer::json($upd)]);
        try {
            VariableExpenseUpd::assertCanUndoInvoices($db,$batch['jobs'],[(int)$firstId],$scope);
            throw new LogicException('Invoice rollback should preserve a linked UPD.');
        } catch (RuntimeException $error) {
            expectPartTwo($error->getCode()===409,'Invoice rollback is blocked while its UPD exists.');
        }
        Service::command(VariableExpenseUpd::ROLLBACK,array_replace($updInput,
            ['batch'=>$upd['key'],'upd_targets'=>[$invoiceKey],'command_key'=>Support::uuid()]));
        expectPartTwo(VariableExpenseUpd::current($db,$scope)['targets']===[$invoiceKey]
            && VariableExpenseIssue::current($db,$scope)['jobs'][$firstId]['invoice']['number']==='TRAIN-127',
            'UPD rollback reserves only the selected UPD and leaves the invoice in place.');
        $upd=VariableExpenseUpd::current($db,$scope);
        $upd['state']='finished';
        $upd['jobs'][$invoiceKey]['state']='rolled_back';
        $fact->execute([$scope->namespace('rental_variable_expense_upd'),$month,Importer::json($upd)]);
        $undo=Service::command(VariableExpenseIssue::ROLLBACK,array_replace($params,
            ['batch'=>$batch['key'],'invoice_targets'=>[(string)$firstId],'command_key'=>Support::uuid()]));
        expectPartTwo($undo['suppress_notice']===false,'The rollback still reports its own outcome.');
        $batch=VariableExpenseIssue::current($db,$scope);
        $process->invokeArgs(null,[$db,&$batch,(int)$firstId,$transport]);
        expectPartTwo($transport->rollbacks===1 && $batch['jobs'][$firstId]['state']==='rolled_back',
            'Addressed invoice rollback follows the existing provider path.');
        foreach (['five','mass'] as $mode) {
            $batch['state']='finished';
            $fact->execute([$scope->namespace('rental_variable_expense_issue'),$month,Importer::json($batch)]);
            $expected=VariableExpenseIssue::selection($groups,$batch['jobs'],$mode);
            Service::command(VariableExpenseIssue::START,array_replace($params,
                ['batch'=>$batch['key'],'mode'=>$mode,'party'=>0,'command_key'=>Support::uuid()]));
            $batch=VariableExpenseIssue::current($db,$scope);
            expectPartTwo($batch['targets']===array_keys($expected) && count($expected)>0,
                'The stored batch matches the selected five or all eligible recipients.');
            foreach ($batch['targets'] as $id) $batch['jobs'][$id]['state']='rolled_back';
        }
    } finally {
        putenv('APP_STAND');
        unlink($settingsPath);
    }
    $ruleId=array_key_first($main);
    $rule=$second['ruleState']['rules'][$ruleId];
    $command=['month'=>$month,'type'=>$scope->value,'rule'=>$ruleId,'version'=>'0','provider'=>'pik','account'=>$rule['key'],
        'kind'=>'main','service'=>'','mode'=>'area','base'=>'120','offices'=>$rule['offices'],'reference'=>'Учебное основание',
        'reason'=>'Проверка изменения базы','command_key'=>Support::uuid()];
    foreach ([$accountant,$manager,$delegate] as $operator) {
        $_SESSION=['user_id'=>$operator,'auth_version'=>1];
        foreach ([['settings'=>'1'],['settings'=>'1','rule'=>$ruleId],['settings'=>'1','rule'=>$ruleId,'revision'=>'0']] as $query) {
            $_GET=$query;
            expectSettingsForbidden(static fn()=>VariableExpensesPage::page($month,$scope),'The settings list, editor and history require the system admin.');
        }
        expectSettingsForbidden(static fn()=>VariableExpenseRulesPage::preview($command),'A direct settings preview requires the system admin.');
        expectSettingsForbidden(static fn()=>Service::command(VariableExpenseRules::SAVE,$command),'A direct settings save requires the system admin.');
    }
    foreach ([$accountant,$delegate,$admin] as $operator) {
        $_SESSION=['user_id'=>$operator,'auth_version'=>1];
        $_GET=[];
        $registryHtml=VariableExpensesPage::page($month,$scope);
        $_GET=['contract'=>'1032','explain'=>'414'];
        $explanation=VariableExpensesPage::page($month,$scope);
        expectPartTwo(str_contains($registryHtml,'Отчёт') && str_contains($explanation,'110505600223')
            && str_contains($explanation,'118,9 м²') && str_contains($explanation,'/integrations/file?')
            && str_contains($registryHtml,'Настройки расчёта')===($operator===$admin)
            && str_contains($explanation,'&amp;settings=1')===($operator===$admin),
            'Accountants keep the registry and the original evidence; only the system admin sees settings links.');
    }
    $_SESSION=['user_id'=>$admin,'auth_version'=>1];
    $_GET=['settings'=>'1','rule'=>$ruleId];
    expectPartTwo(str_contains(VariableExpensesPage::page($month,$scope),'Проверить изменения')
        && str_contains(VariableExpenseRulesPage::preview($command),'Проверка изменений'),
        'The system admin can open the editor and preview changes.');
    $_GET=[];
    $draft=VariableExpenseRules::draft($db,$month,$command);
    expectPartTwo($draft['oldRegistry']['groups'][1032]['calculated_gross']!==$draft['newRegistry']['groups'][1032]['calculated_gross']
        && VariableExpenseRules::read($db,$month)['version']===0,'A pending settings change previews amounts without saving.');
    $percentCommand=array_diff_key($command,['reason'=>true,'reference'=>true])
        +['percentages'=>['413'=>'0','414'=>'55,2575']];
    $percentDraft=VariableExpenseRules::draft($db,$month,$percentCommand);
    expectPartTwo($percentDraft['next']['percentages']===[413=>'0',414=>'55.2575']
        && str_contains(VariableExpenseRulesPage::preview($percentCommand),'414 · 55,2575%')
        && $percentDraft['newRegistry']['groups'][1032]['calculated_gross']!==$draft['newRegistry']['groups'][1032]['calculated_gross'],
        'Per-office percentages use precise manual values without requiring audit text.');
    $manualOffices=VariableExpensePartTwo::offices([$ruleId=>$percentDraft['next']]);
    $source=['pik:110505600223'=>['provider'=>'pik','account'=>'223','pdf'=>'fixture',
        'rows'=>[['amount'=>'1000.00','correction'=>'0.00','service'=>'maintenance','quantity'=>'100','rate'=>'10']]]];
    foreach ([413=>'0.00',414=>'552.58'] as $office=>$expected) {
        $lines=VariableExpensePartTwo::allocate($manualOffices[$office]['rules'],$source,0,30,30)['lines'];
        expectPartTwo($lines['pik:110505600223:0']['amount']===$expected,'An office receives its own manual share without redistribution.');
    }
    $command['preview']=VariableExpenseRules::signature($month,$ruleId,$draft['next']);

    $snapshot=$second['groups'][1032]['rooms'];
    $invoice=['key'=>Support::uuid(),'state'=>'complete','contract'=>1032,'party'=>1025,'number'=>'142','amount'=>'350.00',
        'data'=>['verified'=>true],'invoice'=>['number'=>'TEST-142','date'=>'2026-12-15'],
        'room_days'=>[414=>range(1,30)],'calculation'=>['rooms'=>$snapshot,'amount'=>'350.00']];
    $fact->execute([$scope->namespace('rental_variable_expense_issue'),$month,Importer::json(['state'=>'finished','jobs'=>[1032=>$invoice]])]);
    Service::command(VariableExpenseRules::SAVE,$command);
    Service::command(VariableExpenseRules::SAVE,$command);
    $changed=VariableExpenses::registry($db,$month,$scope);
    expectPartTwo($changed['groups'][$byContract['130']]['rule_review']
        && count(VariableExpenseRules::history($db,$month,$ruleId))===1
        && VariableExpenseIssue::current($db,$scope)['jobs'][1032]['calculation']['rooms'][414]['explanation'][$ruleId]['rule']['denominator']==='118.9'
        && !VariableExpenseIssue::current($db),'A rule revision preserves the invoice snapshot and leaves the other part independent.');

    $_GET=['settings'=>'1','rule'=>$ruleId,'revision'=>'0'];
    expectPartTwo(str_contains(VariableExpensesPage::page($month,$scope),'118,9 м²'),'The system admin can open the saved historical revision.');
    $_GET=[];
    $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
    expectSettingsForbidden(static fn()=>Service::command(VariableExpenseRules::SAVE,$command),'A previous save cannot be replayed by an accountant.');
    $group=$changed['groups'][$byContract['130']];
    $_GET=['contract'=>(string)$byContract['130']];
    $available=VariableExpensesPage::page($month,$scope);
    expectPartTwo(str_contains($available,'exclude=confirm') && !str_contains($available,VariableExpenses::EXCLUDE),
        'A ready calculation opens confirmation before it can be excluded.');
    $_GET['exclude']='confirm';
    $confirmation=VariableExpensesPage::page($month,$scope);
    expectPartTwo(str_contains($confirmation,'Счёт по договору не попадёт в выпуск')
        && str_contains($confirmation,VariableExpenses::EXCLUDE),'The confirmation explains the effect and owns the exclusion command.');
    $_GET=['contract'=>(string)$byContract['133']];
    $blocked=VariableExpensesPage::page($month,$scope);
    expectPartTwo(str_contains($blocked,'Площадь подтверждает администратор') && !str_contains($blocked,'exclude=confirm'),
        'A blocked calculation identifies the next step without offering an exclusion.');
    $_GET=['contract'=>(string)$byContract['143']];
    $withoutMes=VariableExpensesPage::page($month,$scope);
    expectPartTwo(str_contains($withoutMes,'Передайте администратору номер лицевого счёта')
        && str_contains($withoutMes,'/connections/mosenergo'),'An accountant can find the archive while the administrator loads the document.');
    $_SESSION=['user_id'=>$admin,'auth_version'=>1];
    expectPartTwo(str_contains(VariableExpensesPage::page($month,$scope),'Получите документ за ноябрь в архиве'),
        'The administrator can load the document and confirm it in the calculation settings.');
    $_SESSION=['user_id'=>$accountant,'auth_version'=>1];
    $_GET=[];
    $choice=['month'=>$month,'type'=>$scope->value,'id'=>$byContract['130'],'basis'=>$group['basis'],'version'=>'0','command_key'=>Support::uuid()];
    Service::command(VariableExpenses::EXCLUDE,$choice);
    expectPartTwo(VariableExpenses::confirmedAmount(VariableExpenses::registry($db,$month,$scope)['groups'][$byContract['130']])==='0.00',
        'A finance operator can exclude a contract.');
    Service::command(VariableExpenses::WITHDRAW,array_replace($choice,['version'=>'1','command_key'=>Support::uuid()]));
    expectPartTwo(!VariableExpenses::canWithdraw(VariableExpenses::registry($db,$month,$scope)['groups'][$byContract['130']],[]),
        'The exclusion can be withdrawn.');

    $report=VariableExpenseReport::read($db,$second,[],'2026-12-15',[]);
    expectPartTwo($report['providers']['mosvodokanal']['expected']===4 && $report['providers']['pik']['expected']===19,
        'The report counts archived receipts, not repeated customer shares.');
    expectPartTwo(VariableExpenseUpd::closingDate([201=>range(1,18)])==='2026-11-18','UPD uses the last billable day.');
    $primaryRule=array_key_first(array_filter($changed['ruleState']['rules'],static fn(array $entry): bool=>
        $entry['key']==='77660001012119' && $entry['mode']==='area'));
    $primary=['month'=>$month,'type'=>$scope->value,'rule'=>$primaryRule,'version'=>'1','source_version'=>'0',
        'pdf'=>$documents['mosenergo:77660001012119']['pdf'],'confirmed_period'=>'1',
        'primary_reference'=>'Учебный ноябрьский оригинал','primary_rows'=>"200 1 200 0\n100 1 100 0",
        'command_key'=>Support::uuid()];
    foreach ([$accountant,$manager,$delegate] as $operator) {
        $_SESSION=['user_id'=>$operator,'auth_version'=>1];
        expectSettingsForbidden(static fn()=>Service::command(VariableExpensePrimary::SAVE,$primary),'Only the system admin can confirm a supplier original.');
    }
    $_SESSION=['user_id'=>$admin,'auth_version'=>1];
    Service::command(VariableExpensePrimary::SAVE,$primary);
    $fromArchive=VariableExpenses::registry($db,$month,$scope)['supplierSources']['mosenergo:77660001012119'];
    expectPartTwo(count($fromArchive['rows'])===2 && $fromArchive['amount']==='366.00'
        && array_column($fromArchive['rows'],'amount_without_supplier_vat')===['200.00','100.00']
        && $fromArchive['pdf']===$primary['pdf'],'Primary confirmation retains source rows and projects the amount with supplier VAT.');

    $current=\Modules\Rental\UpdEvidence::fact($db,VariableExpensePrimary::FACT,$month);
    unset($current['documents'][VariableExpenseWasteDocument::SOURCE]);
    $fact->execute([VariableExpensePrimary::FACT,$month,Importer::json($current)]);
    $wasteXml=<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Файл ВерсФорм="5.03">
  <Документ Функция="ДОП">
    <СвСчФакт НомерДок="ЗАО-0069328" ДатаДок="30.11.2026">
      <СвПрод><ИдСв><СвЮЛУч ИННЮЛ="9706038813"/></ИдСв></СвПрод>
      <СвПокуп><ИдСв><СвИП ИННФЛ="390613939405"/></ИдСв></СвПокуп>
    </СвСчФакт>
    <ТаблСчФакт>
      <СведТов НаимТов="Услуги по обращению с ТКО за ноябрь 2026 г." КолТов="20.86670" ЦенаТов="976.49"
          СтТовБезНДС="20376.12" НалСт="без НДС" СтТовУчНал="20376.12"/>
      <ВсегоОпл СтТовБезНДСВсего="20376.12" СтТовУчНалВсего="20376.12"/>
    </ТаблСчФакт>
  </Документ>
</Файл>
XML;
    $xmlFile=$db->prepare("INSERT INTO external_files
        (id,document_id,source_id,filename,mime,sha256,byte_size,private_path,provenance)
        VALUES(?,?,?,'original.xml','application/xml',?,?,?,'original')");
    $archiveOriginal=static function(string $source,string $number,string $xml) use($doc,$xmlFile,$store): array {
        $id=Support::uuid();
        $name=Support::uuid();
        $raw=Importer::json(['amount'=>'20376.12']);
        $doc->execute([$id,'diadoc',$source,'2026-12-01',$number,'20376.12',hash('sha256',$raw),$store->put('raw',$raw),$id]);
        $xmlFile->execute([$name,$id,$name,hash('sha256',$xml),strlen($xml),$store->put('native',$xml)]);
        return [$id,$name];
    };
    $archiveOriginal(Support::uuid().'/'.Support::uuid(),'Счёт к УПД',$wasteXml);
    expectPartTwo(VariableExpenseWasteDocument::read($db)===null,'The invoice with the same amount cannot become the waste source.');
    [$wasteDocument,$original]=$archiveOriginal('27996b1d-d58a-42e4-a081-fdcf0aba99e5/b2ef0621-6af9-4033-a128-37eefba88faa',
        'ЗАО-0069328',str_replace('390613939405','390613939406',$wasteXml));
    expectPartTwo(VariableExpenseWasteDocument::read($db)===null,'A primary document with a different buyer does not enter the calculation.');
    $db->prepare('UPDATE external_files SET sha256=?,private_path=?,byte_size=? WHERE id=?')
        ->execute([hash('sha256',$wasteXml),$store->put('native',$wasteXml),strlen($wasteXml),$original]);
    $waste=VariableExpenses::registry($db,$month,$scope);
    $source=$waste['supplierSources'][VariableExpenseWasteDocument::SOURCE];
    $lines=array_values(array_filter($waste['groups'][1032]['rooms'][414]['line_allocations'],
        static fn(array $line): bool=>$line['service']==='waste'));
    expectPartTwo($source['received'] && $source['amount']==='20376.12' && $source['payable']==='20376.12'
        && $source['rows'][0]['quantity']==='20.866700' && $source['rows'][0]['rate']==='976.49'
        && $source['document']===$wasteDocument && $source['original']===$original
        && count($lines)===1 && $lines[0]['gross']==='399.51','The selected source contributes the exact rate, volume and one allocated line: '
        .Importer::json(['amount'=>$source['amount'],'rows'=>$source['rows'],'gross'=>array_column($lines,'gross')]));
    $_GET=[];
    $html=VariableExpensesPage::page($month,$scope);
    expectPartTwo(str_contains($html,'УПД № ЗАО-0069328 · 20 376,12 ₽')
        && str_contains($html,'/connections/diadoc?document='.$wasteDocument),
        'The registry links to the original archive record next to the waste amount.');
    if ($wasteBrowser) {
        $db->commit();
        echo "Local browser fixture ready with the archived waste document.\n";
        exit;
    }
    $db->prepare("UPDATE external_documents SET status='Аннулирован' WHERE id=?")->execute([$wasteDocument]);
    expectPartTwo(VariableExpenseWasteDocument::read($db)===null,'An annulled primary document cannot supply the waste amount.');
    echo "Part two: sources, formulas, dates, roles, settings, PDF and 1C/UPD totals, queue and rollback, supplier report OK\n";
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().':'.$error->getLine().PHP_EOL);
    exit(1);
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
