<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
use App\{DB,Http,PagePolicy};
use Modules\Rental\{ContractDraft,Controller,Service,WordPack,WordGenerationData,OriginalDocuments,TemplateAssets,Importer,Evidence,DirectoryDetails,Documents,FileOrder,InitialInvoice,LegalHandoff,OwnerWordTemplates,WordDerivative,WordSecurityTerms,ClosingWord,ExpiryNotice,ExpiryNoticeWord,ObjectPlan};
set_exception_handler(static function(Throwable $e):void{fwrite(STDERR,$e->getMessage().' @ '.$e->getFile().':'.$e->getLine().PHP_EOL);exit(1);});
$db=DB::pdo();$receipt=json_decode(file_get_contents(APP_ROOT.'/.local/copy-verification.json'),true,512,JSON_THROW_ON_ERROR);
if($db->query('SELECT DATABASE()')->fetchColumn()!==$receipt['database']||!str_starts_with($receipt['database'],'ipphp_task_')||realpath($receipt['app_root'])!==APP_ROOT||!$receipt['isolated_test_data'])throw new RuntimeException('Isolated verified data required');
function ok(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);}
function assertExpiryNoticeForms(PDO $db,string $out): void
{
    $offer=[
        'template'=>'D26','number'=>'WORD-142','notice_date'=>'2026-12-09','signer'=>'Яковлев А. А.',
        'landlord'=>'ИП Яковлев Андрей Анатольевич','landlord_ids'=>'ИНН 390613939405','landlord_address'=>'Москва',
        'party'=>'ООО «Проверка уведомления»','recipient'=>'2BM-6319212219-631901001-201702010332330584195',
        'recipient_title'=>'Директору','recipient_name'=>'Петрову Петру Петровичу',
        'contract_number'=>'142','contract_date'=>'2026-01-01','old_end'=>'2026-12-31',
        'new_start'=>'2027-01-01','new_end'=>'2027-11-30','response_due'=>'2026-12-20','vat'=>'5',
        'price_basis'=>'Согласование с Яковлевым соблюдено','new_amount'=>'10500.00','security_amount'=>'21000.00',
        'renewal_basis'=>'Согласованнее с Яковлевым А.А. соблюдено','notice_basis'=>'',
        'utilities_terms'=>'оплачивается отдельным счетом после окончания отчетного периода','index_terms'=>'не более 10% в год',
    ];
    foreach (['D26','D27'] as $mode) {
        $path=$out.'/notice-'.strtolower($mode).'.docx';
        $notice=array_replace($offer,['template'=>$mode]);
        if ($mode==='D27') $notice['recipient_title']='Руководитель';
        ExpiryNoticeWord::build($db,$notice,$path);
        $text=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
        ok(str_contains($text,'преимущественным правом') && str_contains($text,'Петрову Петру Петровичу')
            && str_contains($text,'ООО «Проверка уведомления»') && !str_contains($text,'2BM-')
            && str_contains($text,'Пунктом 5.2.20.') && str_contains($text,'не чаще одного раза в год')
            && str_contains($text,'5 (пяти) банковских дней') && !str_contains($text,'соблюдено')
            && str_contains($text,'ОГРНИП') && !str_contains($text,'{{'),
            'The complete expiry form uses printable recipient and agreed dates');
        if ($mode==='D26') {
            ok(str_contains($text,'Директору') && str_contains($text,'20.12.2026')
                && str_contains($text,'остаются без изменения'),'A notice without indexation retains its dates and terms');
        } else {
            ok(str_contains($text,'Генеральному директору') && str_contains($text,'09.12.2026 г.')
                && str_contains($text,'01.01.2026 г.') && str_contains($text,'«31» декабря 2026 года')
                && str_contains($text,'«01» января 2027 года') && str_contains($text,'«30» ноября 2027 года')
                && str_contains($text,'«20» декабря 2026 года'),'D27 uses the original salutation and date formats');
            ok(str_contains($text,'НДС по ставке 5% в размере 500,00')
                && preg_match('/Обеспечительный платеж:.*?двадцать тысяч.*?НДС по ставке 5% в размере 1[\p{Z}\s]?000,00/u',$text)===1,
                'D27 prints distinct rent and confirmed deposit amounts with VAT');
        }
    }
    $path=$out.'/notice-d27-existing.docx';
    $legacy=array_replace($offer,['template'=>'D27','recipient_title'=>'','recipient_name'=>'',
        'payment_terms'=>'в Договоре аренды','security_terms'=>'в Договоре аренды','security_amount'=>null]);
    ExpiryNoticeWord::build($db,$legacy,$path);
    $legacyText=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
    ok(str_contains($legacyText,'Порядок оплаты: Арендная плата вносится ежемесячно, не позднее 25-го числа')
        && str_contains($legacyText,'Обеспечительный платеж: размер будет указан в проекте нового договора.')
        && str_contains($legacyText,'Генеральному директору') && !str_contains($legacyText,'Петрову')
        && !str_contains($legacyText,'в Договоре аренды в Договоре аренды'),
        'A saved notice prints its payment terms and leaves an unknown deposit for the new contract');

    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $contractId=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $contract=['id'=>$contractId,'status'=>'active','end_date'=>$offer['old_end'],'party_id'=>$party,
        'amount'=>'10000.00','source_json'=>'{"imported":true}'];
    $notice=['state'=>'draft','review'=>['stage'=>'legal'],'old_end'=>$offer['old_end'],'offer'=>$legacy+['party_id'=>$party]];
    DirectoryDetails::store($db,'parties',$party,['signer'=>'Первый Контакт','signer_position'=>'Менеджер']);
    ok(ExpiryNotice::wordOffer($db,$contract,$notice)===$notice['offer'],'D27 does not substitute a different position');
    DirectoryDetails::store($db,'parties',$party,['signer'=>'Петров Пётр Петрович','signer_position'=>'Генеральный Директор']);
    InitialInvoice::confirmLegalSecurityMultiple($db,['id'=>1],$contract,['multiple'=>2,'command_key'=>bin2hex(random_bytes(16))]);
    $enriched=ExpiryNotice::wordOffer($db,$contract,$notice);
    ok($enriched['recipient_name']==='Петров Пётр Петрович' && $enriched['security_amount']==='21000.00',
        'A D27 draft already with the lawyer can use verified registry fields');
    foreach (['Руководитель','Генеральному директору','Финансовому директору'] as $title) {
        $addressed=$notice;
        $addressed['offer']['recipient_title']=$title;
        $name=ExpiryNotice::wordOffer($db,$contract,$addressed)['recipient_name'];
        ok($name===($title==='Финансовому директору'?'':'Петров Пётр Петрович'),
            'A verified general director is only used for the standard or explicit general director addressee');
    }
    foreach (['accounting','approved'] as $stage) {
        $archived=array_replace($notice,['review'=>['stage'=>$stage]]);
        ok(ExpiryNotice::wordOffer($db,$contract,$archived)===$notice['offer'],
            'Later D27 review stages retain the saved offer data');
    }
}

function assertManualExpiryRecipient(PDO $db,string $out): void
{
    $id=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM contracts')->fetchColumn();
    $party=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM parties')->fetchColumn();
    $edo='00000000-0000-0000-0000-000000000075';
    $db->prepare("INSERT INTO parties(id,name,edo,edo_id,source_json) VALUES(?,'Учебный адресат','Диадок',?,'{}')")
        ->execute([$party,$edo]);
    DirectoryDetails::store($db,'parties',$party,['signer'=>'Первоначальный Подписант', 'signer_position'=>'Генеральный директор']);
    $end='2026-12-31';
    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,source_json)
        VALUES(?,?,?,'2026-01-01','2026-01-01',?,10000,'active',1,'{}')")->execute([$id,'QA-75-'.$id,$party,$end]);
    $context=['id'=>$id,'version'=>1,'notice_end'=>$end];
    $input=$context+['channel'=>'edo','recipient'=>$edo,'notice_number'=>'УВ-75','signer'=>'Учебный отправитель',
        'notice_date'=>'2026-12-01','response_due'=>'2026-12-20','new_end'=>'2027-12-31','recipient_title'=>'Генеральному директору'];
    actor('manager');
    command(ExpiryNotice::PREPARE,$input+['price_mode'=>'same','notice_version'=>0]);
    $notice=ExpiryNotice::read($db,$id,$end);
    ok($notice['offer']['recipient_name']==='Первоначальный Подписант','An empty field keeps the existing directory fallback');
    command(ExpiryNotice::SUBMIT,$context+['notice_version'=>1]);
    actor('lawyer');
    command(ExpiryNotice::BACK,$context+['notice_version'=>2,'review_reason'=>'Сверить шапку']);
    actor('accountant');
    reject(fn()=>command(ExpiryNotice::PREPARE,$input+['price_mode'=>'same','notice_version'=>3,'recipient_name_manual'=>'Проверяемому Адресату']),
        'Действие недоступно');
    actor('manager');
    foreach (['same'=>'D26','amount'=>'D27'] as $mode=>$template) {
        $before=ExpiryNotice::read($db,$id,$end);
        $payload=$input+['price_mode'=>$mode,'new_amount'=>'10500.00','notice_version'=>$before['version'],
            'recipient_name_manual'=>'Проверяемому Адресату Отчеству','command_key'=>bin2hex(random_bytes(16))];
        $result=Service::command(ExpiryNotice::PREPARE,$payload);
        $notice=ExpiryNotice::read($db,$id,$end);
        ok(Service::command(ExpiryNotice::PREPARE,$payload)===$result && $notice['version']===$before['version']+1,
            'Replaying a save does not create another notice revision');
        ok(ExpiryNotice::reviewStage($notice)==='returned' && $notice['review']['reason']==='Сверить шапку'
            && $notice['offer']['recipient']===$edo,'Editing preserves the manager task and the actual EDO recipient');
        $path=$out.'/notice-manual-'.strtolower($template).'.docx';
        $offer=ExpiryNotice::wordOffer($db,Service::get($db,'contracts',$id),$notice);
        ExpiryNoticeWord::build($db,$offer,$path);
        $text=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
        ok($offer['template']===$template && str_contains($text,'Проверяемому Адресату Отчеству')
            && !str_contains($text,'Первоначальный Подписант') && !str_contains($text,$edo),
            'The downloaded '.$template.' uses the manual heading and omits the transport identifier');
    }
    $version=$notice['version'];
    command(ExpiryNotice::SUBMIT,$context+['notice_version'=>$version]);
    $correction=$context+['notice_version'=>$version+1,'notice_clause'=>'6.2.20','command_key'=>bin2hex(random_bytes(16))];
    reject(fn()=>Service::command(ExpiryNotice::SAVE_CLAUSE,$correction),'Действие недоступно');
    actor('lawyer');
    reject(fn()=>Service::command(ExpiryNotice::SAVE_CLAUSE,array_replace($correction,['notice_clause'=>'не номер'])),
        'Укажите номер пункта договора');
    $saved=Service::command(ExpiryNotice::SAVE_CLAUSE,$correction);
    ok(Service::command(ExpiryNotice::SAVE_CLAUSE,$correction)===$saved,'Replaying the clause correction uses its original receipt');
    $corrected=ExpiryNotice::read($db,$id,$end);
    ok($corrected['version']===$version+2 && ExpiryNotice::reviewStage($corrected)==='legal'
        && $corrected['offer']['recipient']===$edo,'A clause edit does not approve the notice or change its recipient');
    $path=$out.'/notice-correct-clause.docx';
    ExpiryNoticeWord::build($db,$corrected['offer'],$path);
    $text=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
    ok(str_contains($text,'Пунктом 6.2.20.') && !str_contains($text,'Пунктом 5.2.20.')
        && str_contains($text,'Проверяемому Адресату Отчеству'),'The correct clause and manual name print together');
    command(ExpiryNotice::LEGAL,$context+['notice_version'=>$version+2]);
    reject(fn()=>command(ExpiryNotice::SAVE_CLAUSE,$context+['notice_version'=>$version+3,'notice_clause'=>'2.3']),
        'Номер пункта меняется на проверке у юриста');
    $approved=ExpiryNotice::read($db,$id,$end);
    ok($approved['offer']['recipient_name']==='Проверяемому Адресату Отчеству'
        && $approved['offer']['recipient']===$edo,'Legal approval freezes the exact manual name for the final document');
}

function assertNailForms(PDO $db,array &$created,string $out): void
{
    $id=fixture('Офис',partyType:'person',documentDate:'2026-11-18',asApartment:true);
    $contract=Service::get($db,'contracts',$id);
    ok(\Modules\Rental\ApartmentLease::marked($contract),'The contract retains the apartment form without changing the property type');
    ok(array_keys(\Modules\Rental\LeasePaymentTerms::allowedForms($db,$contract))===['D03'],'Payment facts use the selected form');
    $plan=WordPack::plan($db,'contract',$id,(int)$contract['version'],automatic:true);
    $pack=WordPack::produce($db,'contract',$id,(int)$contract['version'],[],[],hashes($plan),
        bin2hex(random_bytes(16)),$created,automatic:true);
    ok(array_column($pack['files'],'kind')===['apartment-person','apartment-handover','office-plan'],
        'Apartment Word package includes its lease, handover and plan');
    ok(str_contains($pack['files'][2]['filename'],'Приложение № 3')
        && str_contains(wordText($db,$pack['files'][0]),'для личного временного размещения')
        && str_contains(wordText($db,$pack['files'][1]),'в Приложении № 3'),
        'Apartment contract and handover refer to the correct plan');
    $longPdf=Documents::renderPdf(str_repeat('<p style="page-break-after:always">План</p>',33).'<p>Последняя страница</p>');
    $fallback=APP_ROOT.'/.local/generated/apartment-plan-fallback.docx';
    $fallbackPlan=['bytes'=>$longPdf,'sha256'=>hash('sha256',$longPdf),'mime'=>'application/pdf'];
    OriginalDocuments::buildSource($plan['sources']['apartment-person'],$plan['values'],$fallback,[$fallbackPlan],
        $plan['securityWording']['phrases']);
    $fallbackText=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($fallback),'text'));
    ok(str_contains($fallbackText,'План в PDF входит в пакет отдельным файлом приложения № 3.'),
        'A PDF that cannot be embedded still points to the apartment plan appendix');
    foreach ($pack['files'] as $generated) {
        if (!isset($created[$generated['id']]) || $generated['kind']==='office-plan') continue;
        copy($created[$generated['id']],$out.'/'.$generated['kind'].'.docx');
    }
    $db->prepare("UPDATE contracts SET status='active',signed=1 WHERE id=?")->execute([$id]);
    $base=Service::get($db,'contracts',$id);
    $object=(int)$plan['terms'][0]['object_id'];
    actor('manager');
    $renewal=command('document.create',[
        'contract_id'=>$id,'base_version'=>$base['version'],'number'=>'TEST-APARTMENT-EXTENSION','kind'=>'renewal',
        'intent'=>'draft','object_scope'=>'same','document_date'=>'2027-11-20','effective_date'=>'2027-12-01',
        'start_date'=>'2027-12-01','end_date'=>'2028-10-31','objects'=>[$object],
        'term_start'=>[$object=>'2027-12-01'],'term_end'=>[$object=>'2028-10-31'],
        'term_amount'=>[$object=>$base['amount']],'amount'=>$base['amount'],
    ]);
    $renewalId=(int)$renewal['id'];
    $record=Service::get($db,'rental_documents',$renewalId);
    $text=implode(' ',array_column(Documents::draftAddendum($renewalId,(int)$record['version']),'text'));
    ok(str_contains($text,'к Договору аренды апартаментов №') && str_contains($text,'01.12.2027 по 31.10.2028'),
        'Apartment extension uses the apartment form and preserves the rent');
    file_put_contents($out.'/apartment-extension.docx',Documents::draftAddendum($renewalId,(int)$record['version'],true));

    $officeId=fixture('Офис',documentDate:'2026-11-18');
    $officeParty=(int)Service::get($db,'contracts',$officeId)['party_id'];
    $officeDetails=DirectoryDetails::read($db,'parties',$officeParty);
    DirectoryDetails::store($db,'parties',$officeParty,array_replace($officeDetails,[
        'signer'=>'Мокрецов Юрий Васильевич',
        'signer_genitive'=>'Мокрецова Юрия Васильевича',
        'signer_position'=>'Генеральный Директор',
        'signer_basis'=>'Устав',
        'ogrn'=>'1027700123456',
    ]));
    $db->prepare("UPDATE parties SET legal_address='Москва, учебный юридический адрес',kpp='770101001' WHERE id=?")->execute([$officeParty]);
    $db->prepare("INSERT INTO party_bank_accounts(party_id,bank,account,bik,correspondent_account,operational,source_json)
        VALUES(?,'Учебный банк','40702810000000000001','044525001','30101810000000000001',1,'{}')")->execute([$officeParty]);
    foreach ([$id=>['apartment',['return','termination','termination-penalty']],$officeId=>['office',['return','termination',
        'termination-penalty','termination-recontract']]] as $contractId=>[$type,$variants]) {
        $db->prepare("UPDATE contracts SET status='reconciling',finish_date='2027-10-31' WHERE id=?")->execute([$contractId]);
        $closing=Service::get($db,'contracts',$contractId);
        actor('manager');
        ok(str_contains(ClosingWord::links($closing,true),'kind=return') && str_contains(ClosingWord::links($closing,false),'kind=termination'),
            'Manager can find both editable closing documents');
        actor('accountant');
        ok(ClosingWord::links($closing,true)==='' && ClosingWord::links($closing,false)==='',
            'Accountant stays outside the editable closing forms');
        actor('manager');
        foreach ($variants as $variant) {
            $path=$out.'/'.$type.'-'.$variant.'.docx';
            ClosingWord::build($db,$closing,$variant,$path);
            $text=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
            ok(str_contains($text,$closing['number']) && !str_contains($text,'{{'),'Closing draft fills the contract number');
            if ($variant==='return') ok(str_contains($text,'возврат') && str_contains($text,'площадь'),'Return draft lists the premises');
            else ok(str_contains($text,'31.10.2027'),'Termination draft uses recorded closing date');
            if ($variant==='termination-penalty') ok(str_contains($text,'в качестве штрафа'),'Penalty uses a separate closing template');
            if ($type==='office' && $variant!=='return') {
                ok(str_contains($text,'именуемое далее «Арендатор», в лице генерального директора Мокрецова Юрия Васильевича, действующего на основании Устава')
                    && !str_contains($text,'от имени которого действует') && str_contains($text,'Мокрецов Ю.В.'),
                    'Office termination uses the recorded genitive name in the heading and initials in the signature');
                ok(str_contains($text,'ОГРН: 1027700123456') && str_contains($text,'КПП: 770101001')
                    && str_contains($text,'Москва, учебный юридический адрес')
                    && str_contains($text,'40702810000000000001 в Учебный банк'),
                    'Every office termination form fills the tenant requisites');
                if ($variant==='termination-recontract') {
                    ok(str_contains($text,'№ __________ от __________'),'Unlinked replacement stays editable');
                    $successor=(int)$db->query('SELECT MAX(id)+1 FROM contracts')->fetchColumn();
                    $db->prepare("INSERT INTO contracts(id,number,party_id,document_date,start_date,end_date,amount,status,signed,source_json)
                        VALUES(?,'QA-86-NEXT',?,'2027-10-25','2027-11-01','2028-10-31',10000,'active',1,'{}')")
                        ->execute([$successor,$officeParty]);
                    $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)")
                        ->execute([\Modules\Rental\ExpiryContinuation::NS,\Modules\Rental\ExpiryNotice::key($contractId,$closing['end_date']),
                            Importer::json(['kind'=>'contract','id'=>$successor])]);
                    $linked=$out.'/office-termination-recontract-linked.docx';
                    ClosingWord::build($db,$closing,$variant,$linked);
                    $linkedText=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($linked),'text'));
                    ok(str_contains($linkedText,'№ QA-86-NEXT от 25.10.2027'),'A linked replacement fills its own number and date');
                    $db->prepare('UPDATE contracts SET party_id=? WHERE id=?')
                        ->execute([Service::get($db,'contracts',$id)['party_id'],$successor]);
                    $unrelated=$out.'/office-termination-recontract-unrelated.docx';
                    ClosingWord::build($db,$closing,$variant,$unrelated);
                    $unrelatedText=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($unrelated),'text'));
                    ok(!str_contains($unrelatedText,'QA-86-NEXT') && str_contains($unrelatedText,'№ __________ от __________'),
                        'A replacement with another tenant must never be printed');
                }
            }
        }
        ok(Service::get($db,'contracts',$contractId)===$closing,'Closing drafts leave contract and dates untouched');
    }

    assertLegacyApartmentTermination($db,$out);
}

function assertLegacyApartmentTermination(PDO $db,string $out): void
{
    $legacyId=fixture('Офис',partyType:'person',documentDate:'2026-05-18');
    $db->prepare("UPDATE contracts SET status='reconciling',finish_date='2027-01-30',
        source_json=JSON_REMOVE(source_json,'$.apartment_lease') WHERE id=?")->execute([$legacyId]);
    $legacy=Service::get($db,'contracts',$legacyId);
    actor('manager');
    $links=ClosingWord::links($legacy,false);
    ok(str_contains($links,'Проекты для аренды апартаментов')
        && str_contains($links,'kind=termination&amp;form=apartment')
        && str_contains($links,'kind=termination-penalty&amp;form=apartment')
        && !str_contains($links,'termination-recontract') && ClosingWord::links($legacy,true)==='',
        'An unclassified legacy office lease with an individual offers an explicit apartment agreement form only');
    foreach (['termination','termination-penalty'] as $variant) {
        $path=$out.'/legacy-apartment-'.$variant.'.docx';
        reject(fn()=>ClosingWord::build($db,$legacy,$variant,$path),'нет такого проекта Word');
        ClosingWord::build($db,$legacy,$variant,$path,true);
        $text=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
        ok(str_contains($text,'к Договору аренды апартаментов № '.$legacy['number']) && str_contains($text,'30.01.2027')
            && str_contains($text,'Петров Пётр Петрович') && !str_contains($text,'{{'),
            'The selected form prints the legacy contract details');
    }
    reject(fn()=>ClosingWord::build($db,$legacy,'return',$path,true),'нет такого проекта Word');
    ok(Service::get($db,'contracts',$legacyId)===$legacy,'Selecting a project does not reclassify the legacy contract');
    $ordinary=array_replace($legacy,['source_json'=>'{"apartment_lease":false}']);
    ok(ClosingWord::links($ordinary,false)==='','An explicit ordinary lease is not offered as an apartment lease');
    reject(fn()=>ClosingWord::build($db,$ordinary,'termination',$path,true),'нет такого проекта Word');
    $officeId=fixture('Офис',documentDate:'2026-05-18');
    $markedId=fixture('Офис',partyType:'person',documentDate:'2026-05-18',asApartment:true);
    $db->prepare("UPDATE contracts SET status='reconciling',finish_date='2027-01-30' WHERE id IN (?,?)")->execute([$officeId,$markedId]);
    $office=Service::get($db,'contracts',$officeId);
    $marked=Service::get($db,'contracts',$markedId);
    actor('manager');
    ok(str_contains(ClosingWord::links($office,false),'termination-recontract')
        && str_contains(ClosingWord::links($marked,true),'kind=return') && !str_contains(ClosingWord::links($marked,false),'form='),
        'The existing office and explicitly classified apartment forms retain their download options');
    reject(fn()=>ClosingWord::build($db,$office,'termination',$path,true),'нет такого проекта Word');
    actor('accountant');
    ok(ClosingWord::links($legacy,false)==='','The apartment option does not widen access to closing projects');
}
function actor(string $role):void{$q=DB::pdo()->prepare('SELECT u.id,u.auth_version FROM users u JOIN role_profiles p ON p.role_id=u.role WHERE p.kind=? AND u.active=1 ORDER BY u.id LIMIT 1');$q->execute([$role]);$u=$q->fetch();ok((bool)$u,'Role exists '.$role);$_SESSION=['user_id'=>$u['id'],'auth_version'=>$u['auth_version']];}
function reject(callable $f,string $part):void{try{$f();}catch(RuntimeException $e){ok(str_contains($e->getMessage(),$part),'Unexpected rejection: '.$e->getMessage());return;}throw new RuntimeException('Expected rejection '.$part);}
function command(string $action,array $input):array{return Service::command($action,$input+['command_key'=>bin2hex(random_bytes(16))]);}
function fixture(string $type,bool $withPlan=true,array $rates=['10500.01'],string $partyType='company',array $planFormats=[],
    bool $confirmSecurity=true,?string $documentDate=null,bool $draft=false,bool $asApartment=false):int{
    $db=DB::pdo();actor('manager');
    $pid=(int)$db->query('SELECT MAX(id)+1 FROM parties')->fetchColumn();
    $oid=(int)$db->query('SELECT MAX(id)+1 FROM rental_objects')->fetchColumn();
    $cid=(int)$db->query('SELECT MAX(id)+1 FROM cadastre')->fetchColumn();
    [$name,$inn,$attributes]=match ($partyType) {
        'entrepreneur'=>['ИП Петров Пётр Петрович','770123456789',['ogrnip'=>'326770000012345']],
        'person'=>['Петров Пётр Петрович','770123456789',['passport'=>'Учебные паспортные сведения']],
        default=>['ООО «Новый арендатор»','7701234560',['ogrn'=>'1027700123456','signer'=>'Иванов Иван Иванович',
            'signer_position'=>'Генеральный директор','signer_basis'=>'Устава']],
    };
    $db->prepare("INSERT INTO parties(id,name,inn,address,source_json) VALUES(?,?,?,'Москва, ул. Примерная, д. 1','{}')")->execute([$pid,$name,$inn]);
    DirectoryDetails::store($db,'parties',$pid,['party_type'=>$partyType]+$attributes);
    $objects=[];
    $sum='0.00';
    foreach ($rates as $index=>$rate) {
        $db->prepare("INSERT INTO cadastre(id,number,area,type,source_json) VALUES(?,?,20,?,'{}')")->execute([$cid,'77:01:000000:'.$cid,$type]);
        $db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) VALUES(?,?,?,20,?,'{}')")->execute([$oid,$type.' '.$oid,$type,$cid]);
        if ($type==='Апартаменты' || $asApartment) $db->prepare("UPDATE rental_objects SET floor='2' WHERE id=?")->execute([$oid]);
        if (in_array($type,['Офис','Апартаменты'],true) && $withPlan) {
            $format=$planFormats[$index]??'pdf';
            $bytes=match ($format) {
                'pdf'=>Documents::renderPdf('<p>Synthetic plan for '.$oid.'</p>'),
                'png'=>base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAIAAAA7ljmRAAAAFElEQVR42mP8//8/AwwwMSABFA4Aby0DA/PM5D8AAAAASUVORK5CYII='),
                'jpg'=>base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwc'
                    .'KDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy'
                    .'MjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAADAAQDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEA'
                    .'AAAAAAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAAAP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhED'
                    .'EQA/AL+AD//Z'),
            };
            $mime=match ($format) {'pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg'};
            DirectoryDetails::store($db,'object_plan',$oid,['name'=>'plan.'.$format,'mime'=>$mime,'sha256'=>hash('sha256',$bytes),'content'=>base64_encode($bytes)]);
        }
        $objects[$oid++]=$rate;
        $cid++;
        $sum=bcadd($sum,$rate,2);
    }
    $r=command('contract.create',['party_id'=>$pid,'start_date'=>'2026-12-01','end_date'=>'2027-11-30','amount'=>$sum,
        'objects'=>array_keys($objects),'term_amount'=>$objects,'intent'=>$draft?'draft':'submit']
        +($asApartment?['apartment_lease'=>'1']:[])+($documentDate===null?[]:['document_date'=>$documentDate]));
    $id=(int)$r['id'];
    if (!$draft) {
        actor('lawyer');
        confirmChecks(Service::get($db,'contracts',$id),$confirmSecurity);
    }
    return $id;
}
function confirmChecks(array $record,bool $confirmSecurity=true): void {
    foreach ([LegalHandoff::PARTY,LegalHandoff::TERMS] as $check) {
        command($check,['id'=>$record['id'],'version'=>$record['version'],
            'party_basis'=>LegalHandoff::partyBasis(DB::pdo(),$record)]);
    }
    if ($confirmSecurity) command(LegalHandoff::SECURITY_MULTIPLE,
        ['id'=>$record['id'],'version'=>$record['version'],'multiple'=>'1']);
}
function inputFor(array $plan):array{
    $sample=['party_postal_address'=>'Москва, ул. Примерная, д. 1','party_email'=>'lawyer@example.test','party_kpp'=>'770101001','party_ogrn'=>'1027700123456',
        'party_bank_line'=>'40702810000000000001 в АО Банк','party_correspondent'=>'30101810000000000001','party_bik'=>'044525001',
        'party_signer_title'=>'Генеральный директор','party_signer_title_genitive'=>'Генерального директора','party_signer_genitive'=>'Иванова Ивана Ивановича',
        'party_signer_short'=>'Иванов И.И.','party_authority'=>'Устава','floor'=>'2','floor_words'=>'втором','building_room_numbers'=>'I, 201',
        'ownership_record'=>'77-77-01/001/2026-1','ownership_date'=>'2026-01-15','organization_signer_genitive'=>'Яковлева Андрея Анатольевича',
        'organization_registration_date'=>'08.11.2019','contract_document_date'=>'2026-11-18','handover_deadline'=>'2026-12-01','act_date'=>'2026-12-01',
        'service_date'=>'2026-11-18','service_number'=>'У-2026-201','service_gross'=>'1050.01','meter_readings'=>'Счётчик №123: 15,25 кВт·ч',
        'passes_count'=>'2','parking_passes_count'=>'1','addendum_date_words'=>'«18» ноября 2026 года','clause_reference'=>'2.1',
        'purpose'=>'Размещение офиса'];
    $result=[];foreach(WordGenerationData::inputs($plan['fields'],$plan['values'],$plan['partyType']) as $key=>$field){if(!isset($sample[$key]))throw new RuntimeException('Need explicit sample '.$key);$result[$key]=$sample[$key];}return$result;
}
function hashes(array $plan): array {
    $hashes=array_map(static fn($s)=>$s['sha256'],$plan['sources']);
    foreach ($plan['acts'] as $objectId=>$act) $hashes['act-'.$objectId]=$act['source']['sha256'];
    if ($plan['plans']) $hashes['office_plan']=hash('sha256',Importer::canonicalJson($plan['planProof']));
    return $hashes;
}
function wordText(PDO $db,array $file): string {
    $q=$db->prepare('SELECT path FROM rental_files WHERE id=?');
    $q->execute([$file['id']]);
    $zip=new ZipArchive();
    ok($zip->open(APP_ROOT.'/.local/documents/'.$q->fetchColumn())===true,'Generated Word opens');
    try {
        $parsed=new DOMDocument();
        ok($parsed->loadXML($zip->getFromName('word/document.xml')),'Valid Word document XML');
        return preg_replace('/[\p{Z}\s]+/u',' ',$parsed->textContent);
    } finally {$zip->close();}
}
function checkOfficeForm(string $lease,string $signer=''): void {
    ok(substr_count($lease,'ПРИЛОЖЕНИЕ № 3')===1,'The office contract contains one handover form');
    $start=strpos($lease,'ПРИЛОЖЕНИЕ № 3');
    $end=strpos($lease,'ПРИЛОЖЕНИЕ № 4');
    ok(strpos($lease,'ПРИЛОЖЕНИЕ № 2') < $start && $start < $end,'Appendix 3 appears in order');
    $form=substr($lease,$start,$end-$start);
    ok(str_contains($form,'(ФОРМА)') && str_contains($form,'Директора _______________________')
        && str_contains($form,'Помещение № _____') && str_contains($form,'площадь ____________')
        && str_contains($form,'№ __ от «__» ______ 20__ года')
        && str_contains($form,'Стоимость за единицу (руб.)') && !str_contains($form,'{{'),
        'The original form retains its title, inventory table and unfilled data');
    if ($signer!=='') {
        ok(str_contains($form,'/'.$signer.'/') && substr_count($form,$signer)===1,'Only the signature line has the director name');
    } else {
        ok(str_contains($form,'/______________/'),'Without a known director the signature line remains blank');
    }
}
function checkOfficeAct(string $text,string $unit): void {
    ok(str_contains($text,'пунктом 3.1.2. Договора аренды')&&str_contains($text,'п. 2.2. Договора'),
        'Office deed refers to the handover and purpose clauses');
    ok(str_contains($text,'Помещение № '.$unit)&&str_contains($text,'поэтажном плане (Приложение №1)'),
        'Office deed identifies the object and points to its plan');
    ok(str_contains($text,'следующее имущество:')&&str_contains($text,'Стоимость за единицу (руб.)'),
        'Office deed has the agreed inventory table');
    ok(!preg_match('/сч[её]тчик|показани[яй]\s+прибор/u',$text)&&!str_contains($text,'брелок'),
        'Office deed omits meter readings and parking accessories');
}
function stageGeneratedWord(PDO $db,array $contract,array $pack,array &$created,bool $zip): array {
    $draft=LegalHandoff::files($db,$contract);
    ok($draft===[],'Use a fresh synthetic contract attachment list');
    $query=$db->prepare('SELECT * FROM rental_files WHERE id=?');
    $query->execute([$pack['primary']]);
    $source=$query->fetch();
    $id=bin2hex(random_bytes(16));
    $path=Documents::directory().'/'.$id.($zip?'.zip':'.docx');
    $created[$id]=$path;
    if ($zip) {
        $archive=new ZipArchive();
        ok($archive->open($path,ZipArchive::CREATE)===true,'Create synthetic ZIP');
        ok($archive->addFile(Documents::directory().'/'.$source['path'],$source['filename']),'Use the generated primary as the first ZIP entry');
        ok($archive->close(),'Write synthetic ZIP');
    } else {
        ok(copy(Documents::directory().'/'.$source['path'],$path),'Copy generated Word to the lawyer attachment');
    }
    $filename=$zip?'Синтетический комплект.zip':$source['filename'];
    $sha256=hash_file('sha256',$path);
    $db->prepare("INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime)
        VALUES(?,'contract',?,?,'lawyer-file',?,?,?,?)")
        ->execute([$id,$contract['id'],$contract['version'],$filename,basename($path),$sha256,$zip?'application/zip':$source['mime']]);
    FileOrder::assign($db,$id);
    $files=[compact('id','filename','sha256')];
    $db->prepare("UPDATE rental_facts SET fact_json=JSON_SET(fact_json,'$.files',CAST(? AS JSON))
        WHERE namespace='legal_handoff_draft' AND source_key=?")->execute([Importer::json($files),$contract['id']]);
    return ['id'=>$contract['id'],'version'=>$contract['version'],'packet_fingerprint'=>LegalHandoff::fingerprint($files)];
}

function assertWordSecurity(PDO $db,array &$created): void {
    foreach (['office'=>'Офис','parking'=>'Машиноместо'] as $kind=>$type) {
        $partyType=$kind==='office'?'company':'entrepreneur';
        $gross=$kind==='office'?'284742.40':'10500.01';
        $id=fixture($type,rates:[$gross],partyType:$partyType,confirmSecurity:false,documentDate:date('Y-m-d'));
        $contract=Service::get($db,'contracts',$id);
        if ($kind==='office') {
            $objectId=(int)\App\BillableTerms::forContract($db,$id)[0]['object_id'];
            $object=Service::get($db,'rental_objects',$objectId);
            $db->prepare("UPDATE rental_objects SET floor='2' WHERE id=?")->execute([$objectId]);
            DirectoryDetails::store($db,'rental_objects',$objectId,['building_room_number'=>'201']);
            DirectoryDetails::store($db,'cadastre',(int)$object['cadastre_id'],
                ['ownership_record'=>'77-77-01/001/2026-1','ownership_date'=>'2026-01-15']);
            $db->prepare("UPDATE parties SET postal_same_as_legal=1,email='office@example.test' WHERE id=?")
                ->execute([$contract['party_id']]);
            $db->prepare("INSERT INTO party_bank_accounts(party_id,bank,account,bik,correspondent_account,operational,source_json)
                VALUES(?,'Учебный банк','40702810000000000001','044525001','30101810000000000001',1,'{}')")
                ->execute([$contract['party_id']]);
            confirmChecks($contract,false);
        }
        $version=(int)$contract['version'];
        $selection=[$kind=>0];
        $input=['id'=>$id,'version'=>$version];
        reject(fn()=>WordPack::plan($db,'contract',$id,$version,$selection),'Сначала согласуйте кратность');
        reject(fn()=>Documents::export($db,'contract',$id,$version,'docx'),'Сначала согласуйте кратность');
        $priorRequest=null;
        foreach ([1,0,2] as $multiple) {
            command(LegalHandoff::SECURITY_MULTIPLE,$input+['multiple'=>(string)$multiple]);
            $plan=WordPack::plan($db,'contract',$id,$version,$selection);
            $data=inputFor($plan);
            $hashes=hashes($plan);
            if ($priorRequest!==null) {
                reject(fn()=>WordPack::produce($db,'contract',$id,$version,$selection,$data,$hashes,$priorRequest,$created),
                    'Ключ формы уже использован');
            }
            reject(fn()=>WordPack::produce($db,'contract',$id,$version,$selection,
                $data+['security_clause'=>'Подставная сумма'],$hashes,bin2hex(random_bytes(16)),$created),
                'Нельзя подменять');
            $request=bin2hex(random_bytes(16));
            $pack=WordPack::produce($db,'contract',$id,$version,$selection,$data,$hashes,$request,$created);
            ok($pack['primary']===WordPack::produce($db,'contract',$id,$version,$selection,$data,$hashes,$request,$created)['primary'],
                'Same calculation and request reuse the original generated file');
            $doc=wordText($db,$pack['files'][0]);
            $calc=InitialInvoice::preview($db,$contract,date('Y-m-d'));
            $amount=InitialInvoice::securityAmount($gross,$multiple);
            $security=array_values(array_filter($calc['rows'],static fn(array $row): bool =>
                $row['kind']==='Обеспечительный платёж'));
            ok(WordSecurityTerms::matches(['multiple'=>$multiple,'amount'=>$amount],$pack['security']),
                'Pack records effective security');
            ok(!str_contains($doc,'{{vat}}') && !str_contains($doc,'арендной платы за один месяц аренды'),
                'Replaced approved clause has no placeholder or hard-coded original amount');
            if ($multiple===0) {
                ok(!$security && str_contains($doc,'Обеспечительный платёж по настоящему Договору не предусмотрен.')
                    && str_contains($doc,'Условия Договора об обеспечительном платеже не применяются.'),
                    'Zero has no security invoice and neutralizes payment obligations in the contract');
            } else {
                $expected=preg_replace('/[\p{Z}\s]+/u',' ',Documents::amountText($amount));
                ok(count($security)===1 && $security[0]['amount']===$amount,
                    'The first calculation uses the exact gross security amount');
                if ($kind!=='office' || $multiple!==2) {
                    ok(str_contains($doc,$expected.' руб. с НДС (кратность к месячной арендной плате — '.$multiple.')'),
                        'The other security clauses still print the calculated gross amount');
                }
                if ($kind==='office' && $multiple===2) {
                    $clause='в размере постоянной арендной платы за два месяца аренды (кроме того НДС по ставке 5% (п. 8 ст. 164 НК))';
                    ok(str_contains($doc,$clause)
                        && !str_contains($doc,'кратность к месячной арендной плате')
                        && !str_contains($doc,'всего с НДС — '.$expected.' руб.'),
                        'Office lease uses the original clause for security equal to two months of rent');
                    $legacyPack=$pack;
                    $legacyPack['office_security_wording']=1;
                    $archiveSourcesMatch=new ReflectionMethod(WordPack::class,'archiveSourcesMatch');
                    ok(!$archiveSourcesMatch->invoke(null,$db,$contract,$legacyPack)
                        && $archiveSourcesMatch->invoke(null,$db,$contract,$pack),
                        'Archive download refreshes an older multi-month office clause with the same amount');
                    $db->exec('SAVEPOINT before_legacy_security_word');
                    $db->prepare("UPDATE rental_facts SET fact_json=? WHERE namespace='word_pack' AND source_key=?")
                        ->execute([Importer::json($legacyPack),$pack['primary']]);
                    reject(fn()=>WordPack::produce($db,'contract',$id,$version,$selection,$data,$hashes,$request,$created),
                        'Откройте форму заново');
                    $prepareArchive=new ReflectionMethod(WordPack::class,'prepareArchive');
                    $fresh=$prepareArchive->invokeArgs(null,[$db,$contract,bin2hex(random_bytes(16)),&$created]);
                    ok($fresh['primary']!==$legacyPack['primary'] && $archiveSourcesMatch->invoke(null,$db,$contract,$fresh),
                        'Rebuilding the automatic ZIP stores a fresh office package');
                    $freshDoc=wordText($db,$fresh['files'][0]);
                    ok(str_contains($freshDoc,$clause) && !str_contains($freshDoc,'всего с НДС — '.$expected.' руб.'),
                        'The automatic ZIP contains the revised multi-month clause');
                    ok(Importer::canonicalJson(WordPack::evidence($db,$legacyPack['primary']))===Importer::canonicalJson($legacyPack),
                        'The old office package remains available in history');
                    $db->exec('ROLLBACK TO SAVEPOINT before_legacy_security_word');
                }
                ok(str_contains(mb_strtolower($doc),$kind==='office'?'в течение 2 (двух) рабочих дней с момента подписания настоящего договора':
                    'одновременно с первым платежом вносит обеспечительный платёж'), 'Keep the original payment deadline');
            }
            if ($multiple===1) {
                $oldPack=$pack;
                $attach=stageGeneratedWord($db,$contract,$oldPack,$created,$kind==='parking');
            }
            $priorRequest=$request;
        }

        reject(fn()=>command('contract.legal',$attach+['security_multiple'=>2]),'Сформируйте договор заново');
        if ($kind==='office') {
            $old=LegalHandoff::files($db,$contract)[0];
            reject(fn()=>WordDerivative::produce($db,$old['id']),'Сформируйте договор заново');
        }
        $db->prepare("UPDATE rental_facts SET fact_json=JSON_SET(fact_json,'$.files',JSON_ARRAY())
            WHERE namespace='legal_handoff_draft' AND source_key=?")->execute([$id]);
        $attach=stageGeneratedWord($db,$contract,$pack,$created,$kind==='parking');
        ok(command('contract.legal',$attach+['security_multiple'=>2])['status']==='accounting',
            'Current generated Word and ZIP pass the normal handoff');
    }
}

function ownerSourceBytes(string $kind,string $label,array &$created): string {
    $temp=tempnam(APP_ROOT.'/runtime','owner-template-test-');
    $created[]=$temp;
    copy(OriginalDocuments::source($kind)['path'],$temp);
    $zip=new ZipArchive();
    ok($zip->open($temp)===true,'Open fixture DOCX');
    $doc=new DOMDocument();
    $doc->loadXML($zip->getFromName('word/document.xml'));
    $ns='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $body=$doc->getElementsByTagNameNS($ns,'body')->item(0);
    $paragraph=$doc->createElementNS($ns,'w:p');
    $paragraph->appendChild($doc->createElementNS($ns,'w:r'))->appendChild($doc->createElementNS($ns,'w:t'))->textContent=$label;
    $body->insertBefore($paragraph,$body->firstChild);
    $zip->addFromString('word/document.xml',$doc->saveXML());
    $zip->close();
    return file_get_contents($temp);
}

function assertOwnerTemplates(PDO $db,array &$created): void {
    $proofs=[];
    foreach (['office','parking','mixed','addendum'] as $kind) $proofs[$kind]=TemplateAssets::signature(TemplateAssets::active($db,$kind));
    $id=fixture('Офис',documentDate:date('Y-m-d'));
    $version=(int)Service::get($db,'contracts',$id)['version'];
    $before=WordPack::plan($db,'contract',$id,$version);
    $requestKey=bin2hex(random_bytes(16));
    $inputs=inputFor($before);
    $hashes=hashes($before);
    $old=WordPack::produce($db,'contract',$id,$version,[],$inputs,$hashes,$requestKey,$created);
    $beforeEvidence=Evidence::approvalSignature($db,$id,$old['primary']);
    $db->exec('SAVEPOINT before_plan_replacement');
    $archiveSourcesMatch=new ReflectionMethod(WordPack::class,'archiveSourcesMatch');
    $contract=Service::get($db,'contracts',$id);
    $withoutAppendix=$old;
    unset($withoutAppendix['signer_source']);
    ok(!$archiveSourcesMatch->invoke(null,$db,$contract,$withoutAppendix),'An office ZIP from before the form and signer changes needs regeneration');
    ok($archiveSourcesMatch->invoke(null,$db,$contract,$old),'A saved archive can be reused with its original plan');
    $partyId=(int)$contract['party_id'];
    $db->exec('SAVEPOINT before_signer_change');
    DirectoryDetails::store($db,'parties',$partyId,['signer_genitive'=>'Иванова Ивана Ивановича']
        +DirectoryDetails::read($db,'parties',$partyId));
    ok(!$archiveSourcesMatch->invoke(null,$db,$contract,$old),'A change to the signer in the card invalidates the old office archive');
    $db->exec('ROLLBACK TO SAVEPOINT before_signer_change');

    $objectId=(int)array_key_first($before['planProof']);
    $pdf=Documents::renderPdf('<p>Replacement plan for the same office</p>');
    $newPlanHash=hash('sha256',$pdf);
    DirectoryDetails::store($db,'object_plan',$objectId,[
        'name'=>'updated-plan.pdf','mime'=>'application/pdf','sha256'=>$newPlanHash,'content'=>base64_encode($pdf),
    ]);
    ok(!$archiveSourcesMatch->invoke(null,$db,$contract,$old),'A changed plan makes the existing ZIP stale');
    $currentPlan=WordPack::plan($db,'contract',$id,$version);
    $updated=WordPack::produce($db,'contract',$id,$version,[],inputFor($currentPlan),hashes($currentPlan),
        bin2hex(random_bytes(16)),$created);
    $newPlans=array_column(array_filter($updated['files'],static fn(array $file): bool => $file['kind']==='office-plan'),'sha256');
    ok($newPlans===[$newPlanHash] && $archiveSourcesMatch->invoke(null,$db,$contract,$updated),
        'The new package contains the replacement PDF and can be reused');
    ok(WordPack::evidence($db,$old['primary'])['plan_sources']===$old['plan_sources'],'The former archive keeps its original proof');
    $db->exec('ROLLBACK TO SAVEPOINT before_plan_replacement');

    $expected=OwnerWordTemplates::digest($db,'office');
    $replacement=ownerSourceBytes('office','Учебная проверка исходника А',$created);
    $newHash=hash('sha256',$replacement);
    $upload=['kind'=>'office','content'=>base64_encode($replacement),'expected_sha256'=>$expected,'command_key'=>bin2hex(random_bytes(16))];
    actor('director');
    reject(fn()=>Service::command(OwnerWordTemplates::REPLACE,$upload),'прав');
    actor('lawyer');
    $result=Service::command(OwnerWordTemplates::REPLACE,$upload);
    ok(Service::command(OwnerWordTemplates::REPLACE,$upload)===$result,'Exact upload replay is idempotent');
    ok(OriginalDocuments::source('office',$db)['bytes']===$replacement
        && OriginalDocuments::resolve($db,'office',0)['sha256']===$newHash,'Download and generation use exact replacement');
    reject(fn()=>WordPack::produce($db,'contract',$id,$version,[],$inputs,$hashes,$requestKey,$created),'Шаблоны изменились');
    $plan=WordPack::plan($db,'contract',$id,$version);
    $officePack=WordPack::produce($db,'contract',$id,$version,[],inputFor($plan),hashes($plan),bin2hex(random_bytes(16)),$created);
    $main=wordText($db,$officePack['files'][0]);
    ok(str_contains($main,'Учебная проверка исходника А') && str_contains($main,'кратность к месячной арендной плате — 1'),
        'Edited owner original still renders the legal security clause');
    ok(Importer::canonicalJson(WordPack::evidence($db,$old['primary'])['sources'])===Importer::canonicalJson($old['sources'])
        && Evidence::approvalSignature($db,$id,$old['primary'])===$beforeEvidence,'Frozen original package/proof is unchanged');

    $bad=ownerSourceBytes('office','{{unknown_task_field}}',$created);
    reject(fn()=>command(OwnerWordTemplates::REPLACE,['kind'=>'office','expected_sha256'=>$newHash,'content'=>base64_encode($bad)]),
        'Поля не поддерживаются');
    $second=ownerSourceBytes('office','Учебная проверка исходника Б',$created);
    reject(fn()=>command(OwnerWordTemplates::REPLACE,['kind'=>'office','expected_sha256'=>$expected,'content'=>base64_encode($second)]),
        'Шаблон уже заменили');
    ok(OwnerWordTemplates::digest($db,'office')===$newHash,'Rejected upload leaves the active bytes');
    command(OwnerWordTemplates::REPLACE,['kind'=>'office','expected_sha256'=>$newHash,'content'=>base64_encode($second)]);
    ok((int)$db->query("SELECT COUNT(*) FROM rental_facts WHERE namespace='owner_word_template' AND source_key='office'")->fetchColumn()===1
        && OriginalDocuments::source('office',$db)['bytes']===$second,'Second replacement overwrites the only stored source');

    $act=ownerSourceBytes('handover','Учебная проверка исходника акта',$created);
    command(OwnerWordTemplates::REPLACE,['kind'=>'handover','expected_sha256'=>OwnerWordTemplates::digest($db,'handover'),
        'content'=>base64_encode($act)]);
    $plan=WordPack::plan($db,'contract',$id,$version);
    $actPack=WordPack::produce($db,'contract',$id,$version,[],inputFor($plan),hashes($plan),bin2hex(random_bytes(16)),$created);
    ok(str_contains(wordText($db,$actPack['files'][1]),'Учебная проверка исходника акта'),'Generated act reads the replacement slot');
    foreach ($proofs as $kind=>$proof) {
        ok(TemplateAssets::signature(TemplateAssets::active($db,$kind))===$proof,'Legacy source signature unchanged: '.$kind);
    }
}

function assertDraftDownload(PDO $db,string $partyType='entrepreneur',bool $officeByPlan=false): void
{
    $id=fixture('Офис',partyType:$partyType,documentDate:'2026-11-18',draft:true);
    ok(Controller::completionTarget('contract.create',['intent'=>'draft'],['id'=>$id])===null,
        'New draft save keeps the created card open instead of completing in the registry');
    $contract=Service::get($db,'contracts',$id);
    $object=(int)ContractDraft::input($contract)['objects'][0];
    $db->prepare("UPDATE rental_objects SET name='115Н/12',floor='12' WHERE id=?")->execute([$object]);
    DirectoryDetails::store($db,'rental_objects',$object,['building_room_number'=>'115']);
    $pdf=Documents::renderPdf('<p>Plan page 1</p><p style="page-break-before:always">Plan page 2</p>');
    DirectoryDetails::store($db,'object_plan',$object,[
        'name'=>'plan.pdf','mime'=>'application/pdf','sha256'=>hash('sha256',$pdf),'content'=>base64_encode($pdf),
    ]);
    $cadastre=(int)Service::get($db,'rental_objects',$object)['cadastre_id'];
    DirectoryDetails::store($db,'cadastre',$cadastre,[
        'ownership_record'=>'77-77-01/001/2026-1','ownership_date'=>'2026-01-15',
    ]);
    $db->prepare("UPDATE parties SET postal_same_as_legal=1,email='draft-office@example.test' WHERE id=?")
        ->execute([$contract['party_id']]);
    if ($partyType==='company') {
        $partyId=(int)$contract['party_id'];
        $details=DirectoryDetails::read($db,'parties',$partyId);
        $withGenitive=\Modules\Rental\DirectoryRules::partyDetails(['signer_genitive'=>'Иванова Ивана Ивановича'],$details);
        ok($withGenitive['signer']===$details['signer'],'The saved ordinary name is unchanged');
        $afterChange=\Modules\Rental\DirectoryRules::partyDetails(['signer'=>'Петров Пётр Петрович'],$withGenitive);
        ok(!isset($afterChange['signer_genitive']),'A replacement signer cannot inherit the prior spelling');
        DirectoryDetails::store($db,'parties',$partyId,$withGenitive);
    }

    if ($partyType==='company') {
        $db->prepare("UPDATE parties SET kpp='770101001' WHERE id=?")->execute([$contract['party_id']]);
    }
    $db->prepare("INSERT INTO party_bank_accounts(party_id,bank,account,bik,correspondent_account,operational,source_json)
        VALUES(?,'Учебный банк','40702810000000000001','044525001','30101810000000000001',1,'{}')")
        ->execute([$contract['party_id']]);
    if ($officeByPlan) {
        DirectoryDetails::store($db,'rental_objects',$object,[]);
        $post=$_POST;
        $_POST=['id'=>$id,'version'=>$contract['version'],'_csrf'=>Http::csrf()];
        try {
            reject(fn()=>WordPack::draftArchive(),'номер по документам здания');
            DirectoryDetails::store($db,'rental_objects',$object,[ObjectPlan::INTERNAL_NUMBER=>true]);
            $goodPlan=DirectoryDetails::read($db,'object_plan',$object);
            DirectoryDetails::store($db,'object_plan',$object,array_replace($goodPlan,['name'=>'plan-placeholder.pdf']));
            reject(fn()=>WordPack::draftArchive(),'номер по документам здания');
            DirectoryDetails::store($db,'object_plan',$object,$goodPlan);
        } finally {
            $_POST=$post;
        }
    }
    $affectedTables=['contract_terms','contract_objects','invoices','rental_files','rental_facts','rental_approvals','rental_delivery_intents'];
    $tableCounts=static fn(): array => array_map(static fn(string $table): int =>
        (int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(),$affectedTables);
    $before=$tableCounts();
    ok(ContractDraft::deletable($db,$contract),'Synthetic saved draft is deletable before the download');

    $path=WordPack::DRAFT_ROUTE;
    $routes=(static fn()=>require APP_ROOT.'/modules/rental/module.php')()['routes'];
    PagePolicy::guard($path,'POST');
    $post=$_POST;
    $_POST=['id'=>$id,'version'=>$contract['version'],'_csrf'=>Http::csrf()];
    ob_start();
    try {
        $routes[$path]();
        $bytes=ob_get_contents();
    } finally {
        ob_end_clean();
        $_POST=$post;
    }
    $archive=tempnam(sys_get_temp_dir(),'test-draft-word-');
    try {
        file_put_contents($archive,$bytes);
        $zip=new ZipArchive();
        ok($zip->open($archive)===true,'Saved draft route returns a valid ZIP');
        try {
            ok($zip->numFiles===3&&str_starts_with($zip->getNameIndex(0),'Проект · Договор аренды'),
                'Office draft includes a marked lease, a separate act and a plan');
            ok(str_starts_with($zip->getNameIndex(1),'Проект · Акт приёма-передачи помещений 115Н∕12'),
                'The act filename keeps both parts of the office number');
            ok(str_starts_with($zip->getNameIndex(2),'Приложение № 1 · поэтажный план 115Н∕12'),
                'The flat ZIP entry for the plan keeps both parts of the office number');
            ok($zip->getFromIndex(2)===$pdf,'The original multipage PDF is preserved in the ZIP');
            $wordPath=tempnam(sys_get_temp_dir(),'test-office-appendix-');
            $word=new ZipArchive();
            try {
                file_put_contents($wordPath,$zip->getFromIndex(0));
                ok($word->open($wordPath)===true,'The lease is a valid DOCX');
                $leaseXml=new DOMDocument();
                ok($leaseXml->loadXML($word->getFromName('word/document.xml')),'The contract XML is readable');
                $lease=preg_replace('/[\p{Z}\s]+/u',' ',$leaseXml->textContent);
                $start=WordGenerationData::dateWords('2026-12-01');
                ok(preg_match('/3\.1\.2\..{0,240}не позднее '.preg_quote($start,'/').'/u',$lease)===1
                    && preg_match('/6\.2\.1\..{0,150}не позднее '.preg_quote($start,'/').'/u',$lease)===1,
                    'Both office handover clauses default to the lease start date');
                ok(preg_match('/2\.1\..{0,250}пом\. 115Н\/12.{0,190}на 12-м этаже.{0,450}сделана запись № 77-77-01\/001\/2026-1/u',$lease)===1,
                    'Single office and its registered right appear in the subject clause');
                if ($officeByPlan) {
                    ok(str_contains($lease,'внутренний номер помещения, присвоенный Арендодателем')
                        && str_contains($lease,'входящее в состав нежилого помещения с кадастровым номером')
                        && !str_contains($lease,'номер помещения по документам здания'),
                        'The plan-based wording identifies a part of the cadastral unit without pretending its number is in the building documents');
                }
                ok(str_contains($lease,'4.2. Постоянная арендная плата за Помещение составляет')
                    && !str_contains($lease,'Всего в месяц с НДС')
                    && !str_contains($lease,'Перечень объектов аренды')
                    && !str_contains($lease,'Месячная арендная плата по объектам'),
                    'One office uses the original rent wording without duplicate lists or total');
                if ($partyType==='company') {
                    $opening=explode('ПРИЛОЖЕНИЕ № 3',$lease,2)[0];
                    ok(str_contains($opening,'в лице генерального директора Иванова Ивана Ивановича, действующего на основании Устава')
                        && !str_contains($opening,'(Иванов Иван Иванович)'),

                        'An authorized corporate director and the charter appear in the opening wording');
                }
                checkOfficeForm($lease,$partyType==='company'?'Иванов И.И.':'');
                $planPictures=0;
                for ($i=0;$i<$word->numFiles;$i++) {
                    if (str_starts_with($word->getNameIndex($i),'word/media/office-plan-')) $planPictures++;
                }
                ok($planPictures===2 && substr_count($word->getFromName('word/_rels/document.xml.rels'),'Target="media/office-plan-')===2,
                    'Both PDF pages are embedded as images in the Word appendix');
                $word->close();
            } finally {
                unset($word);
                unlink($wordPath);
            }
        } finally {
            $zip->close();
        }
    } finally {
        unlink($archive);
    }

    ok($tableCounts()===$before,'Draft download writes no terms, occupancy, files, evidence, invoices, approvals or delivery intents');
    ok(Service::get($db,'contracts',$id)===$contract&&ContractDraft::deletable($db,$contract),
        'Draft is untouched and deletable after the download');
}

function assertParkingIndexationWord(PDO $db,array &$createdFiles): void
{
    $db->exec('SAVEPOINT parking_indexation_word');
    $db->exec('UPDATE organization SET vat=22 WHERE id=1');
    $contractId=fixture('Машиноместо',rates:['10500.00'],documentDate:'2026-11-18');
    $db->prepare("UPDATE contracts SET status='active',signed=1 WHERE id=?")->execute([$contractId]);
    $base=Service::get($db,'contracts',$contractId);
    $query=$db->prepare('SELECT object_id FROM contract_objects WHERE contract_id=?');
    $query->execute([$contractId]);
    $object=(int)$query->fetchColumn();
    actor('manager');
    $input=[
        'contract_id'=>$contractId,'base_version'=>$base['version'],'number'=>'TEST-INDEXATION','kind'=>'renewal',
        'intent'=>'draft','object_scope'=>'same','indexation'=>'1','index_percent'=>'10',
        'document_date'=>'2026-12-06','effective_date'=>'2027-01-01','start_date'=>'2027-01-01',
        'end_date'=>$base['end_date'],'objects'=>[$object],
        'term_start'=>[$object=>'2027-01-01'],'term_end'=>[$object=>$base['end_date']],
        'term_amount'=>[$object=>'11550.00'],'amount'=>'11550.00',
    ];
    $created=command('document.create',$input);
    $id=(int)$created['id'];
    $draft=Service::get($db,'rental_documents',$id);
    $file=tempnam(sys_get_temp_dir(),'test-parking-indexation-');
    try {
        file_put_contents($file,Documents::draftAddendum($id,(int)$draft['version'],true));
        $zip=new ZipArchive();
        ok($zip->open($file)===true,'Parking indexation preview is a DOCX');
        try {
            $document=new DOMDocument();
            ok($document->loadXML($zip->getFromName('word/document.xml')),'Parking indexation has valid Word XML');
            $text=preg_replace('/[\p{Z}\s]+/u',' ',$document->textContent);
        } finally {
            $zip->close();
        }
        ok(str_contains($text,'TEST-INDEXATION') && str_contains($text,'«01» января 2027 года')
            && str_contains($text,'машино-место № '.$object),'Nail template fills dates, number and parking place');
        ok(str_contains($text,'9 467 (') && str_contains($text,'руб. 21 коп.')
            && str_contains($text,'НДС по ставке 22% в размере 2 082,79 руб. (п. 3 ст. 164 НК РФ)'),
            'Stored gross amount splits into exact rent and VAT');
        ok(str_contains($text,'не позднее 25-го') && str_contains($text,'5 (Пяти) банковских дней'),
            'Nail template preserves the wording of both payment deadlines');
        ok(!str_contains($text,'{{') && Service::get($db,'rental_documents',$id)===$draft
            && Service::get($db,'contracts',$contractId)===$base,'Preview fills the slots and leaves both records untouched');
        $db->exec('UPDATE organization SET vat=5 WHERE id=1');
        $text=implode(' ',array_column(Documents::draftAddendum($id,(int)$draft['version']),'text'));
        ok(str_contains($text,'НДС по ставке 5% в размере 550,00 руб. (п. 8 ст. 164 НК РФ)'),
            'The original 5% rate keeps its statutory reference');
        if (is_dir(APP_ROOT.'/.local/generated')) copy($file,APP_ROOT.'/.local/generated/parking-indexation-sample.docx');
        command('document.cancel',['id'=>$id,'version'=>$draft['version'],'reason'=>'Учебная проверка']);

        $extension=command('document.create',array_replace($input,[
            'number'=>'TEST-EXTENSION','indexation'=>'0','effective_date'=>'2027-12-01','start_date'=>'2027-12-01',
            'end_date'=>'2028-10-31','term_start'=>[$object=>'2027-12-01'],
            'term_end'=>[$object=>'2028-10-31'],'term_amount'=>[$object=>'10500.00'],'amount'=>'10500.00',
        ]));
        $extensionId=(int)$extension['id'];
        $extensionDraft=Service::get($db,'rental_documents',$extensionId);
        $text=implode(' ',array_column(Documents::draftAddendum($extensionId,(int)$extensionDraft['version']),'text'));
        ok(str_contains($text,'продлить Договор на срок с 01.12.2027 г. по 31.10.2028 г. включительно')
            && !str_contains($text,'доплату обеспечительного платежа') && !str_contains($text,'увеличить размер арендной платы'),
            'Extension only uses the template that preserves the rent');
        if (is_dir(APP_ROOT.'/.local/generated')) file_put_contents(APP_ROOT.'/.local/generated/parking-extension-sample.docx',
            Documents::draftAddendum($extensionId,(int)$extensionDraft['version'],true));
        command('document.cancel',['id'=>$extensionId,'version'=>$extensionDraft['version'],'reason'=>'Учебная проверка']);

        $renewal=command('document.create',array_replace($input,[
            'number'=>'TEST-RENEWAL','index_percent'=>'7','effective_date'=>'2027-11-20','start_date'=>'2027-11-20',
            'end_date'=>'2028-10-31','term_start'=>[$object=>'2027-11-20'],
            'term_end'=>[$object=>'2028-10-31'],'term_amount'=>[$object=>'11235.00'],'amount'=>'11235.00',
        ]));
        $renewalId=(int)$renewal['id'];
        $project=Service::get($db,'rental_documents',$renewalId);
        $text=preg_replace('/[\p{Z}\s]+/u',' ',implode(' ',array_column(Documents::draftAddendum($renewalId,(int)$project['version']),'text')));
        ok(str_contains($text,'продлить Договор на срок с 01.12.2027 г. по 31.10.2028 г. включительно')
            && str_contains($text,'с «20» ноября 2027 года читать его в следующей редакции:'),
            'The renewal template uses the extended term and the separate indexation date');
        ok(str_contains($text,'не позднее 25-го (двадцать пятого) числа месяца, предшествующего оплачиваемому месяцу аренды')
            && str_contains($text,'НДС по ставке 5% в размере 535,00 руб.')
            && str_contains($text,'производит доплату обеспечительного платежа')
            && str_contains($text,'на основании Устава') && !str_contains($text,'Ромашка') && !str_contains($text,'{{'),
            'The approved renewal wording uses real payment, signer and VAT values');
        ok(Service::get($db,'rental_documents',$renewalId)===$project,'Renewal preview keeps the draft intact');
        if (is_dir(APP_ROOT.'/.local/generated')) file_put_contents(APP_ROOT.'/.local/generated/parking-renewal-sample.docx',
            Documents::draftAddendum($renewalId,(int)$project['version'],true));
        $db->exec('SAVEPOINT parking_manual_rate');
        $manual=Importer::decodeExact($project['source_json']);
        $manual['addendum_choice']=['scope'=>'same'];
        $db->prepare('UPDATE rental_documents SET source_json=? WHERE id=?')->execute([Importer::json($manual),$renewalId]);
        $manualText=implode(' ',array_column(Documents::draftAddendum($renewalId,(int)$project['version']),'text'));
        ok(str_contains($manualText,'производит доплату обеспечительного платежа'),
            'A saved rate increase with no percent still uses the indexed renewal form');
        $db->exec('ROLLBACK TO SAVEPOINT parking_manual_rate');
        $db->exec('SAVEPOINT parking_party_type');
        $partyId=(int)$base['party_id'];
        $details=DirectoryDetails::read($db,'parties',$partyId);
        DirectoryDetails::store($db,'parties',$partyId,['party_type'=>'']+$details);
        reject(fn()=>Documents::draftAddendum($renewalId,(int)$project['version']),'Укажите тип арендатора');
        DirectoryDetails::store($db,'parties',$partyId,['signer_basis'=>'']+$details);
        reject(fn()=>Documents::draftAddendum($renewalId,(int)$project['version']),'Заполните подписанта');
        $db->exec('ROLLBACK TO SAVEPOINT parking_party_type');
        $db->exec('SAVEPOINT parking_invoice_exception');
        $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative)
            VALUES('rental_payment_terms',?,'{}',1)")->execute([$contractId.':exception']);
        $text=implode(' ',array_column(Documents::draftAddendum($renewalId,(int)$project['version']),'text'));
        ok(!str_contains($text,'без выставления счета'),'An unresolved invoice exception keeps the general addendum template');
        $db->exec('ROLLBACK TO SAVEPOINT parking_invoice_exception');
        command('document.submit',['id'=>$renewalId,'version'=>$project['version']]);
        $review=Service::get($db,'rental_documents',$renewalId);
        reject(fn()=>Documents::produce($db,'document',$renewalId,(int)$review['version']),'Недостаточно прав');
        actor('lawyer');
        $generated=Documents::produce($db,'document',$renewalId,(int)$review['version']);
        $createdFiles[]=$generated['path'];
        ok(str_contains(wordText($db,$generated),'продлить Договор на срок с 01.12.2027 г. по 31.10.2028 г. включительно'),
            'The lawyer generates the same renewal template during review');
        command('document.legal',['id'=>$renewalId,'version'=>$review['version']]);
        actor('accountant');
        $accounting=Service::get($db,'rental_documents',$renewalId);
        $files=$db->prepare("SELECT id,sha256 FROM rental_files WHERE entity_type='document' AND entity_id=? ORDER BY upload_order");
        $files->execute([$renewalId]);
        $before=$files->fetchAll();
        reject(fn()=>Documents::draftAddendum($renewalId,(int)$accounting['version'],true),'Предпросмотр проекта недоступен');
        actor('lawyer');
        $download=Documents::draftAddendum($renewalId,(int)$accounting['version'],true);
        ok(str_starts_with($download,'PK'),'Lawyer can download the new draft while reviewing an existing accounting-stage addendum');
        $files->execute([$renewalId]);
        ok($files->fetchAll()===$before && Service::get($db,'rental_documents',$renewalId)===$accounting,
            'Preview does not replace the approved file or change the workflow status');
        actor('accountant');
        command('document.return',['id'=>$renewalId,'version'=>$accounting['version'],'reason'=>'Учебная проверка срока оплаты']);
        actor('lawyer');
        $returned=Service::get($db,'rental_documents',$renewalId);
        $replacement=Documents::produce($db,'document',$renewalId,(int)$returned['version']);
        $createdFiles[]=$replacement['path'];
        ok(wordText($db,$generated)===wordText($db,$replacement),'The returned agreement uses the same renewal template');
        $version=(int)$returned['version'];
        $fileCount=$db->prepare("SELECT COUNT(*) FROM rental_files WHERE entity_type='document' AND entity_id=? AND kind='lawyer-file'");
        $fileCount->execute([$renewalId]);
        $beforeRepeat=(int)$fileCount->fetchColumn();
        $repeat=Documents::export($db,'document',$renewalId,$version,'docx');
        $fileCount->execute([$renewalId]);
        ok($repeat['id']===$replacement['id'] && (int)$fileCount->fetchColumn()===$beforeRepeat,
            'Repeated generation keeps the saved revision without creating another file');
        reject(fn()=>command('document.legal',['id'=>$renewalId,'version'=>$version,'approval_file_id'=>$generated['id']]),
            'Редакция ДС изменилась');
        command('document.legal',['id'=>$renewalId,'version'=>$version,'approval_file_id'=>$replacement['id']]);
        ok(Evidence::addendumApprovalFile($db,$renewalId)['id']===$replacement['id'],
            'The accountant sees the exact revision confirmed by the lawyer');
        actor('manager');
    } finally {
        unlink($file);
        $db->exec('ROLLBACK TO SAVEPOINT parking_indexation_word');
    }
}

function assertPersonParkingRenewal(PDO $db,string $out,array &$createdFiles): void
{
    $contractId=fixture('Машиноместо',rates:['24000.00'],partyType:'person',documentDate:'2026-02-11');
    $db->prepare("UPDATE contracts SET status='active',signed=1,end_date='2027-01-10' WHERE id=?")->execute([$contractId]);
    $db->prepare("UPDATE contract_terms SET end_date='2027-01-10' WHERE contract_id=?")->execute([$contractId]);
    $contract=Service::get($db,'contracts',$contractId);
    $bank=$db->prepare('INSERT INTO party_bank_accounts(party_id,bank,account,bik,correspondent_account,operational,source_json)
        VALUES(?,?,?,?,?,?,\'{}\')');
    $bank->execute([$contract['party_id'],'Учебный банк арендатора','40817810000000000001','044525555','30101810000000000005',1]);
    $bank->execute([$contract['party_id'],'Прежний банк арендатора','40817810000000000002','044525556','30101810000000000006',0]);
    $query=$db->prepare('SELECT object_id FROM contract_objects WHERE contract_id=?');
    $query->execute([$contractId]);
    $object=(int)$query->fetchColumn();
    actor('manager');
    $result=command('document.create',[
        'contract_id'=>$contractId,'base_version'=>$contract['version'],'number'=>'TEST-PERSON-PARKING',
        'kind'=>'renewal','intent'=>'draft','object_scope'=>'same','document_date'=>'2026-12-11',
        'effective_date'=>'2027-01-11','start_date'=>'2027-01-11','end_date'=>'2027-12-10',
        'objects'=>[$object],'term_start'=>[$object=>'2027-01-11'],'term_end'=>[$object=>'2027-12-10'],
        'term_amount'=>[$object=>'24000.00'],'amount'=>'24000.00',
    ]);
    $id=(int)$result['id'];
    $draft=Service::get($db,'rental_documents',$id);
    $path=$out.'/person-parking-renewal.docx';
    file_put_contents($path,Documents::draftAddendum($id,(int)$draft['version'],true));
    $text=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($path),'text'));
    ok(str_contains($text,'к Договору аренды машино-места №')
        && str_contains($text,'с 11.01.2027 г. по 10.12.2027 г. включительно')
        && str_contains($text,'Остальные условия Договора являются действующими и остаются без изменений.'),
        'A private parking tenant receives the extension-only Word with the new term');
    ok(str_contains($text,'Петров Пётр Петрович') && str_contains($text,'Петров П.П.')
        && !str_contains($text,'на основании Устава') && !str_contains($text,'м.п.')
        && !str_contains($text,'доплату обеспечительного платежа') && !str_contains($text,'{{'),
        'The private tenant signs in their own name and the form leaves rent and security intact');
    $requisites=['Паспорт: Учебные паспортные сведения','Р/с: 40817810000000000001','Банк: Учебный банк арендатора',
        'К/с: 30101810000000000005','БИК: 044525555'];
    foreach ($requisites as $line) ok(str_contains($text,$line),'The project uses the tenant requisites from the directory');
    ok(!str_contains($text,'Прежний банк арендатора'),'The inactive bank account is omitted');
    ok(Service::get($db,'rental_documents',$id)===$draft
        && Service::get($db,'contracts',$contractId)===$contract,'Downloading Word leaves both records intact');

    command('document.submit',['id'=>$id,'version'=>$draft['version']]);
    actor('lawyer');
    $review=Service::get($db,'rental_documents',$id);
    $generated=Documents::produce($db,'document',$id,(int)$review['version']);
    $createdFiles[]=$generated['path'];
    $reviewText=implode(' ',array_column(\Modules\Rental\DocxTemplate::previewBlocks($generated['path']),'text'));
    foreach ($requisites as $line) ok(str_contains($reviewText,$line),'The saved review edition uses the same requisites');
}

$created=[];$db->beginTransaction();
try{
    $out=APP_ROOT.'/.local/generated';
    if (!is_dir($out)) mkdir($out,0700,true);
    if (in_array('--legacy-termination-only',$argv,true)) {
        assertLegacyApartmentTermination($db,$out);
        echo "PASS: explicit apartment termination forms for a legacy physical-person lease, role and form boundaries, no changes to contract\n";
        return;
    }
    if (in_array('--office-by-plan-only',$argv,true)) {
        assertDraftDownload($db,'company',true);
        assertDraftDownload($db,'company');
        echo "PASS: an office identified by its internal number and real plan, normal office requirements, Word and ZIP\n";
        return;
    }
    if (in_array('--expiry-notice-only',$argv,true)) {
        assertExpiryNoticeForms($db,$out);
        assertManualExpiryRecipient($db,$out);
        echo "PASS: D26, indexed D27, and legacy D27 with unconfirmed data\n";
        return;
    }
    if (in_array('--owner-template-only',$argv,true)) {
        assertOwnerTemplates($db,$created);
        echo "PASS: owner replacement, permissions, replay, single slot, stale Word request, new act, frozen generated evidence and legacy signatures\n";
        return;
    }
    assertWordSecurity($db,$created);
    if (in_array('--security-only',$argv,true)) {
        echo "PASS: confirmed 0/1/2, exact first-invoice amounts, office/parking deadlines, regenerated Word, stale direct DOCX/ZIP/PDF and current handoff\n";
        return;
    }
    assertDraftDownload($db);
    assertDraftDownload($db,'company');
    assertParkingIndexationWord($db,$created);
    assertPersonParkingRenewal($db,$out,$created);
    assertExpiryNoticeForms($db,$out);
    assertManualExpiryRecipient($db,$out);
    assertNailForms($db,$created,$out);

    ok(WordGenerationData::floorWords('-1')==='минус первом'&&WordGenerationData::floorWords('0')==='нулевом'
        &&WordGenerationData::floorWords('2')==='втором'&&WordGenerationData::floorWords('')==='','Floor numerals include the levels below ground');
    foreach(['Офис','Машиноместо'] as $type){
        $selection=['office'=>0,'parking'=>0];
        $id=fixture($type);$c=Service::get($db,'contracts',$id);actor('lawyer');$plan=WordPack::plan($db,'contract',$id,(int)$c['version'],$selection);
        ok(str_contains(WordPack::action($c),'Сформировать пакет Word'),'Supplied subject uses new package');
        $mixed=array_replace($c,['template_type'=>'mixed']);$mixedAction=WordPack::action($mixed);
        ok(str_contains($mixedAction,'action="/rental/generate"')&&!str_contains($mixedAction,'original_pack'),'Unsupplied mixed subject retains approved legacy generation');
        $input=inputFor($plan);$hashes=hashes($plan);$key=bin2hex(random_bytes(16));
        ok(!array_intersect(['service_number','service_date','service_gross','meter_readings'],array_keys($input)),'No service or actual meter reading input');
        if ($type==='Офис') reject(fn()=>WordPack::produce($db,'contract',$id,(int)$c['version'],$selection,$input,array_replace($hashes,['office_plan'=>str_repeat('0',64)]),$key,$created),'План изменился');
        reject(fn()=>WordPack::produce($db,'contract',$id,(int)$c['version'],$selection,[],$hashes,$key,$created),'Заполните');
        $pack=WordPack::produce($db,'contract',$id,(int)$c['version'],$selection,$input,$hashes,$key,$created);
        ok(array_column($pack['files'],'kind')===($type==='Офис'?['office','handover','office-plan']:['parking','parking-handover']),'Lease, object act, and applicable plan');
        $deed=wordText($db,$pack['files'][1]);
        ok(!preg_match('/сч[её]тчик|показани[яй]\s+прибор/u',$deed),'Office and parking acts omit meter readings');
        ok(str_contains($deed,'именуемое далее по тексту «Арендатор», в лице Генерального директора'),'Manual mode retains the corporate preamble');
        if ($type==='Офис') {
            $unit=$plan['terms'][0]['name'];
            checkOfficeAct($deed,$unit);
            $main=wordText($db,$pack['files'][0]);
            checkOfficeForm($main,'Иванов И.И.');
            ok(!str_contains($main,$deed),'The filled act is distinct from the office contract form');
            foreach (['ПРИЛОЖЕНИЕ № 1','ПРИЛОЖЕНИЕ № 2','ПРИЛОЖЕНИЕ № 3','ПРИЛОЖЕНИЕ № 4','ПРИЛОЖЕНИЕ № 5','ПРИЛОЖЕНИЕ № 6'] as $appendix)
                ok(str_contains($main,$appendix),'Contract retains '.$appendix);
        } else {
            $main=wordText($db,$pack['files'][0]);
            ok(!str_contains($main,'приема-передачи машино-места (ФОРМА)')
                &&str_contains($main,'отдельным документом на каждое машино-место'),'Parking contract references its separate act');
        }
        ok(WordPack::produce($db,'contract',$id,(int)$c['version'],$selection,$input,$hashes,$key,$created)['primary']===$pack['primary'],'Repeat does not duplicate');
        reject(fn()=>WordPack::produce($db,'contract',$id,(int)$c['version'],$selection,$input+['rent_net'=>'1'],$hashes,bin2hex(random_bytes(16)),$created),'Нельзя подменять');
        reject(fn()=>WordPack::plan($db,'contract',$id,(int)$c['version']-1),'Запись изменена');
        $proof=Evidence::approvalSignature($db,$id,$pack['primary']);ok(strlen($proof)===64,'Package signature');
        $values=$pack['values'];ok(bcadd($values['rent_net'].'.'.$values['rent_net_kopecks'],str_replace([' ',','],['','.'],$values['rent_vat']),2)==='10500.01','Exact net + tax equals gross');
        $out=APP_ROOT.'/.local/generated';if(!is_dir($out))mkdir($out,0700,true);
        foreach($pack['files'] as $f){$q=$db->prepare('SELECT path FROM rental_files WHERE id=?');$q->execute([$f['id']]);$file=$q->fetchColumn();copy(APP_ROOT.'/.local/documents/'.$file,$out.'/'.$f['kind'].'.'.pathinfo($file,PATHINFO_EXTENSION));}
        actor('manager');reject(fn()=>WordPack::plan($db,'contract',$id,(int)$c['version']),'Недостаточно');actor('lawyer');
        if($type==='Офис'){
            $selection=['mode'=>'room-change'];$p=WordPack::plan($db,'contract',$id,(int)$c['version'],$selection);$h=array_map(static fn($s)=>$s['sha256'],$p['sources']);
            $a=WordPack::produce($db,'contract',$id,(int)$c['version'],$selection,inputFor($p),$h,bin2hex(random_bytes(16)),$created);
            $q=$db->prepare('SELECT path FROM rental_files WHERE id=?');$q->execute([$a['primary']]);copy(APP_ROOT.'/.local/documents/'.$q->fetchColumn(),$out.'/room-change.docx');
            ok(WordPack::currentDraft($db,$c)===$pack['primary'] && !LegalHandoff::files($db,$c),'Word projects remain distinct from the final handoff');
        }else reject(fn()=>WordPack::plan($db,'contract',$id,(int)$c['version'],['mode'=>'room-change']),'предназначен для договора помещений');
        // A missing or changed companion invalidates the same signature used at legal approval.
        if ($type==='Офис') {
            $q=$db->prepare('SELECT path FROM rental_files WHERE id=?');$q->execute([$pack['files'][2]['id']]);$path=APP_ROOT.'/.local/documents/'.$q->fetchColumn();$bytes=file_get_contents($path);
            ok(hash('sha256',$bytes)===reset($plan['planProof']),'PDF plan unchanged');
            file_put_contents($path,$bytes.'x');
            reject(fn()=>Evidence::approvalSignature($db,$id,$pack['primary']),'целостности');file_put_contents($path,$bytes);
        }
    }
    foreach (['Офис'=>'office','Машиноместо'=>'parking'] as $type=>$kind) {
        $id=fixture($type,true,['10000.00','12500.00'],'entrepreneur',['png','jpg']);
        $contract=Service::get($db,'contracts',$id);
        $selection=[$kind=>0];
        $subjects=[];
        foreach (App\BillableTerms::forContract($db,$id) as $index=>$term) {
            $objectId=(int)$term['object_id'];
            $db->prepare('UPDATE rental_objects SET area=?,floor=? WHERE id=?')
                ->execute([['20.254','21.75'][$index],[-1,0][$index],$objectId]);
            $cadastre=$db->query('SELECT c.id,c.number FROM rental_objects o JOIN cadastre c ON c.id=o.cadastre_id WHERE o.id='.$objectId)->fetch();
            $building='I, '.(201+$index);
            $entry='77:01:000001-77/001/2026-0'.($index+1);
            $date=['2026-01-15','2026-02-20'][$index];
            DirectoryDetails::store($db,'rental_objects',$objectId,['building_room_number'=>$building]);
            DirectoryDetails::store($db,'cadastre',(int)$cadastre['id'],['ownership_record'=>$entry,'ownership_date'=>$date]);
            $subjects[]=['building'=>$building,'number'=>$cadastre['number'],'entry'=>$entry,'date'=>Documents::dateText($date)];
        }
        confirmChecks($contract);
        $plan=WordPack::plan($db,'contract',$id,(int)$contract['version'],$selection);
        $input=inputFor($plan);
        ok(!array_intersect(['rent_object_rates','party_signer_short','party_signer_genitive','party_signer_title_genitive','party_authority'],array_keys($input)),
            'Object rates are sourced from the contract and an IP needs no director data');
        $pack=WordPack::produce($db,'contract',$id,(int)$contract['version'],$selection,$input,hashes($plan),bin2hex(random_bytes(16)),$created);
        $fileKinds=array_column($pack['files'],'kind');
        ok($fileKinds===($kind==='office'?['office','handover','handover','office-plan','office-plan']:['parking','parking-handover','parking-handover']),
            'Different rates do not change the package structure');
        if ($kind==='office') {
            foreach (array_values($plan['plans']) as $index=>$officePlan) {
                $archivePlan=$pack['files'][$index+3];
                $lookup=$db->prepare('SELECT path,mime FROM rental_files WHERE id=?');
                $lookup->execute([$archivePlan['id']]);
                $saved=$lookup->fetch();
                ok(str_ends_with($archivePlan['filename'],'.'.$officePlan['extension'])
                    &&str_contains($archivePlan['filename'],$officePlan['name'])
                    &&$saved['mime']===$officePlan['mime']
                    &&hash_file('sha256',Documents::directory().'/'.$saved['path'])===$officePlan['sha256'],
                    'PNG or JPEG for each office has the original bytes and acts as its own appendix file');
            }
        }
        $main=wordText($db,$pack['files'][0]);
        ok(str_contains($main,'Перечень объектов аренды')
            &&str_contains($main,$kind==='office'?'нежилые помещения':'машино-места'),'Contract identifies the plural subject and its list');
        foreach (array_values($plan['terms']) as $index=>$term) {
            $amount=['10 000,00','12 500,00'][$index];
            ok(str_contains($main,$term['name'].' — '.$amount.' руб. с НДС'),'Object name and its own rate appear in Word');
            $subject=$term['name'].' — площадь '.['20,254 м², на -1 (минус первом) этаже','21,75 м², на 0 (нулевом) этаже'][$index];
            if ($kind==='office') {
                ['building'=>$building,'number'=>$number,'entry'=>$entry,'date'=>$date]=$subjects[$index];
                $subject.='№ по документам здания '.$building.', кадастровый номер '.$number.'Запись ЕГРН № '.$entry.' от '.$date;
            }
            ok(str_contains($main,$subject),'Subject prints the matching area, floor, and office registry details for each object');
            $act=wordText($db,$pack['files'][$index+1]);
            ok(str_contains($act,'Индивидуальный предприниматель Петров Пётр Петрович, ОГРНИП 326770000012345, именуемый далее по тексту «Арендатор»'),
                'IP act preamble identifies the independent party');
            ok(!str_contains($act,'«Арендатор», в лице')&&!str_contains($act,'Генерального директора')&&substr_count($act,'Петров Пётр Петрович')>=2,
                'IP signs independently under own full name');
            if ($kind==='office') {
                checkOfficeAct($act,$term['name']);
                ok(!str_contains($main,$act),'No completed act is copied into the office form for '.$term['name']);
            } else ok(str_contains($act,'пунктом 3.1.1. Договора аренды машино-места')
                &&str_contains($act,'машино-место №'.$term['name']),'Parking deed retains its agreed clause and own parking spot');
        }
        if ($kind==='office') checkOfficeForm($main);
        ok(str_contains($main,'Всего в месяц с НДС — 22 500,00 руб.'),'Separate gross total is printed');
        ok(!str_contains($main,'Размер арендной платы в месяц за машино-место составляет:'),'Combined rent cannot be read as the price of one parking space');
        $missing=$plan['terms'][0];
        $db->prepare('UPDATE rental_objects SET floor=NULL WHERE id=?')->execute([$missing['object_id']]);
        confirmChecks($contract);
        reject(fn()=>WordPack::plan($db,'contract',$id,(int)$contract['version'],$selection,automatic:true),
            '«'.$missing['name'].'» — этаж');
        $db->prepare('UPDATE rental_objects SET floor=-1 WHERE id=?')->execute([$missing['object_id']]);
        if ($kind==='office') {
            $cadastre=(int)$db->query('SELECT cadastre_id FROM rental_objects WHERE id='.(int)$missing['object_id'])->fetchColumn();
            $registry=DirectoryDetails::read($db,'cadastre',$cadastre);
            DirectoryDetails::store($db,'cadastre',$cadastre,[]);
            confirmChecks($contract);
            reject(fn()=>WordPack::plan($db,'contract',$id,(int)$contract['version'],$selection,automatic:true),
                '«'.$missing['name'].'» — номер записи ЕГРН, дата записи ЕГРН');
            DirectoryDetails::store($db,'cadastre',$cadastre,$registry);
        }
        $db->prepare('UPDATE contracts SET amount=? WHERE id=?')->execute(['22500.01',$id]);
        confirmChecks(Service::get($db,'contracts',$id));
        reject(fn()=>WordPack::plan($db,'contract',$id,(int)$contract['version'],$selection),'Сумма ставок по объектам отличается');
    }
    $id=fixture('Машиноместо',true,['10000.00'],'entrepreneur');
    $contract=Service::get($db,'contracts',$id);
    $partyId=(int)$contract['party_id'];
    DirectoryDetails::store($db,'parties',$partyId,DirectoryDetails::read($db,'parties',$partyId)+[
        'signer'=>'Сидоров Сергей Сергеевич','signer_basis'=>'доверенности № 42']);
    confirmChecks($contract);
    $selection=['parking'=>0];
    $plan=WordPack::plan($db,'contract',$id,(int)$contract['version'],$selection);
    $input=inputFor($plan);
    ok(isset($input['party_signer_genitive'])&&!isset($input['party_signer_title_genitive']),'Known representative needs their name in the manual preamble');
    $input['party_signer_genitive']='Сидорова Сергея Сергеевича';
    $pack=WordPack::produce($db,'contract',$id,(int)$contract['version'],$selection,$input,hashes($plan),bin2hex(random_bytes(16)),$created);
    $act=wordText($db,$pack['files'][1]);
    ok(str_contains($act,'в лице представителя Сидорова Сергея Сергеевича, действующего на основании доверенности № 42')
        && str_contains($act,'Сидоров Сергей Сергеевич'),'Representative appears with their authority and signature');

    // An old contract has real persisted relations, independent of template_type.
    $id=fixture('Офис',documentDate:'2026-11-21');$c=Service::get($db,'contracts',$id);
    $office=(int)$db->query("SELECT object_id FROM contract_objects WHERE contract_id=$id")->fetchColumn();
    $parking=(int)$db->query('SELECT MAX(id)+1 FROM rental_objects')->fetchColumn();
    $db->prepare("INSERT INTO rental_objects(id,name,type,area,cadastre_id,source_json) SELECT ?,'Парковка legacy','Машино-место',area,cadastre_id,'{}' FROM rental_objects WHERE id=?")->execute([$parking,$office]);
    $db->prepare("INSERT INTO contract_objects(contract_id,object_id) VALUES(?,?)")->execute([$id,$parking]);
    $db->prepare("INSERT INTO contract_terms(contract_id,object_id,start_date,end_date,amount,source_json) VALUES(?,?,?,?,?,'{}')")->execute([$id,$parking,$c['start_date'],$c['end_date'],'5000.00']);
    $db->prepare("UPDATE contracts SET template_type=NULL,amount='15500.01' WHERE id=?")->execute([$id]);
    $c=Service::get($db,'contracts',$id);
    actor('lawyer');
    ok(TemplateAssets::contractKind($db,$c)==='mixed','An untyped legacy contract resolves to mixed from its real objects');
    ok(str_contains(WordPack::action($c),'Сформировать Word смешанного договора'),'Untyped legacy uses the mixed Word route');
    $update=['party_id'=>$c['party_id'],'document_date'=>'2026-11-21','start_date'=>$c['start_date'],'end_date'=>$c['end_date'],
        'amount'=>'15500.01','objects'=>[$office,$parking],'term_amount'=>[$office=>'10500.01',$parking=>'5000.00']];
    actor('manager');
    foreach (['draft','submit'] as $intent) {
        reject(fn()=>command('contract.create',['intent'=>$intent]+$update),Modules\Rental\ContractDraft::OBJECT_TYPE_ERROR);
    }
    actor('lawyer');
    confirmChecks($c);
    reject(fn()=>WordPack::plan($db,'contract',$id,(int)$c['version'],automatic:true),'Парковка legacy» — этаж');
    $db->prepare('UPDATE rental_objects SET floor=2 WHERE id=?')->execute([$office]);
    $db->prepare('UPDATE rental_objects SET floor=-1 WHERE id=?')->execute([$parking]);
    confirmChecks($c);
    $mixedPlan=WordPack::plan($db,'contract',$id,(int)$c['version'],automatic:true);
    ok(array_keys($mixedPlan['plans'])===[$office] && count($mixedPlan['acts'])===2,
        'Mixed lease requires an office plan and one act for each object');
    ok(WordGenerationData::inputs($mixedPlan['fields'],$mixedPlan['values'],$mixedPlan['partyType'],true)===[],
        'Mixed ZIP uses the saved contract and counterparties');
    $mixedPack=WordPack::produce($db,'contract',$id,(int)$c['version'],[],[],hashes($mixedPlan),bin2hex(random_bytes(16)),$created,true);
    ok(array_column($mixedPack['files'],'kind')===['mixed','handover','parking-handover','office-plan'],
        'Mixed ZIP contains the approved contract, separate acts and the office plan');
    $mixedText=wordText($db,$mixedPack['files'][0]);
    ok(str_contains($mixedText,'10 500,01') && str_contains($mixedText,'5 000,00') && str_contains($mixedText,'15 500,01')
        && str_contains($mixedText,'Приложение № 1 — поэтажные планы помещений'), 'Mixed Word identifies its rates, total and appendix');
    foreach (array_slice($mixedPack['files'],1,2) as $act) {
        $text=wordText($db,$act);
        ok(str_contains($text,'«21» ноября 2026 года'),'Mixed acts use the contract date');
        ok(str_contains($text,'В соответствии с Договором аренды') && !preg_match('/3\.1\.[12]|п\. 2\.2\./u',$text),
            'Mixed acts reference the contract without clauses from the single-type templates');
    }
    ok(WordPack::currentDraft($db,$c)===$mixedPack['primary'],'The mixed archive can be downloaded again');
    $file=Documents::export($db,'contract',$id,(int)$c['version'],'docx');
    $created[]=APP_ROOT.'/.local/documents/'.basename($file['path']);
    confirmChecks($c);
    $files=[array_intersect_key($file,['id'=>true,'filename'=>true,'sha256'=>true])];
    $db->prepare("UPDATE rental_facts SET fact_json=JSON_SET(fact_json,'$.files',CAST(? AS JSON))
        WHERE namespace='legal_handoff_draft' AND source_key=?")->execute([Importer::json($files),$id]);
    command(LegalHandoff::SECURITY_MULTIPLE,['id'=>$id,'version'=>(int)$c['version'],'multiple'=>'1']);
    command('contract.legal',['id'=>$id,'version'=>(int)$c['version'],'security_multiple'=>1,'packet_fingerprint'=>LegalHandoff::fingerprint($files)]);
    ok(Service::get($db,'contracts',$id)['status']==='accounting','Legacy mixed Word can be approved again');

    $missing=fixture('Офис',false);$c=Service::get($db,'contracts',$missing);actor('lawyer');
    $preview=WordPack::plan($db,'contract',$missing,(int)$c['version'],[],true);
    ok(count($preview['missingPlans'])===1,'Word form identifies the object missing its plan');
    reject(fn()=>WordPack::produce($db,'contract',$missing,(int)$c['version'],[],[],[],bin2hex(random_bytes(16)),$created),'Добавьте план');

    // An approved, intact legacy source stays in the template library.
    $id=fixture('Офис');$c=Service::get($db,'contracts',$id);actor('lawyer');
    $oldId=901099;
    $oldAsset=TemplateAssets::store($db,$oldId,1,dirname(__DIR__).'/modules/rental/templates/office.docx','Архивный офис.docx');
    if ($oldAsset['created']) $created[]=$oldAsset['path'];
    command('template.edit',['id'=>$oldId,'new_template'=>1,'version'=>1,'name'=>'Архивный офис','generation_kind'=>'office','word_file_id'=>$oldAsset['id']]);
    actor('director');command('template.approve',['id'=>$oldId,'version'=>2]);actor('lawyer');
    $plan=WordPack::plan($db,'contract',$id,(int)$c['version'],[],true);
    ok(array_keys($plan['choices'])===[0],'The owner slot is the only office candidate');
    reject(fn()=>WordPack::plan($db,'contract',$id,(int)$c['version'],['office'=>$oldId]),'совместимый');
    ok(TemplateAssets::file($db,$oldId,$oldAsset['id'])['sha256']===$oldAsset['sha256'],
        'Previously approved file is retained for independent legacy evidence');

    echo "PASS: draft download route without writes, Word packages, object rates, IP signers, role/version guards, idempotency, exact money, plan integrity, compatible sources and legacy mixed review\n";
}finally{if($db->inTransaction())$db->rollBack();foreach(array_unique($created) as $path)if(is_file($path))unlink($path);}
