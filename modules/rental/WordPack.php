<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth,BillableTerms,DB,Http,View,Audit,PagePolicy};
use PDO;
use RuntimeException;

/** Immutable Word package; no changes to contractual terms or external dispatch. */
final class WordPack
{
    public const DRAFT_ROUTE='/rental/draft-word-zip';
    private const LAYOUT_VERSION=3;
    private const OFFICE_MULTI_MONTH_SECURITY_WORDING=1;

    public static function plan(PDO $db,string $entity,int $id,int $version,array $selection=[],bool $forForm=false,bool $automatic=false): array
    {
        $auxiliary=($selection['mode']??'')==='room-change';
        if(isset($selection['mode'])&&!$auxiliary)throw new RuntimeException('Неизвестный состав пакета.',422);
        $data=WordGenerationData::load($db,$entity,$id,$version,$auxiliary);
        if (!$auxiliary && LegalReview::assigned($data['contract']) && !LegalHandoff::ready($db,$data['contract']))
            throw new RuntimeException('Сначала подтвердите контрагента и условия договора.',409);
        if($entity!=='contract')throw new RuntimeException('Этот пакет формируется из договора аренды.',422);
        return self::planFromData($db,$data,$selection,$forForm,$automatic,$auxiliary);
    }

    private static function planFromData(PDO $db,array $data,array $selection=[],bool $forForm=false,bool $automatic=false,bool $auxiliary=false,bool $draft=false): array
    {
        $security=$auxiliary || $draft ? null : WordSecurityTerms::current($db,$data['contract']);
        $needsSecurity=$draft || $security!==null;
        $primary=$draft ? TemplateAssets::kindForTypes(array_column($data['terms'],'type')) : ($automatic
            ? TemplateAssets::objectKind($db,(int)$data['contract']['id'])
            : TemplateAssets::contractKind($db,$data['contract']));
        if($auxiliary&&$primary!=='office')throw new RuntimeException('Образец смены номера помещения предназначен для договора помещений. Для парковки или смешанного договора нужен соответствующий образец ДС.',422);
        if (!$auxiliary && $primary==='mixed' && !$automatic) throw new RuntimeException('Смешанный договор доступен через скачивание ZIP.',422);
        if (!$auxiliary && $primary!=='mixed' && $data['partyType']==='person') {
            $apartment=ApartmentLease::applies($data['contract'],array_column($data['terms'],'type'));
            $primary=$apartment?'apartment-person':$primary.'-person';
        }
        $kind=$auxiliary?'room-change':$primary;
        $mixedTemplate=$kind==='mixed'?TemplateAssets::active($db,'mixed'):null;
        $choices=$mixedTemplate
            ? [(int)$mixedTemplate['id']=>$mixedTemplate['name'].' · версия '.$mixedTemplate['version']]
            : OriginalDocuments::choices($db,$kind);
        if (!$choices) throw new RuntimeException('Для этого предмета аренды нужен утверждённый Word-шаблон для физлица без плана и ссылок на него. Согласованный файл можно приложить вручную.',422);
        $required=[];
        if (in_array($kind,['office','apartment-person'],true)) $required[]='office_plan';
        if (!$auxiliary && $kind!=='mixed' && $data['partyType']==='entrepreneur') $required[]='party_intro';
        $pricedObjects=in_array($kind,['office','parking','mixed'],true);
        if ($pricedObjects && $kind!=='mixed' && count($data['terms'])>1) $required[]='rent_object_rates';
        $resolved=[];$excluded=[];
        if (!$mixedTemplate && ($required || $needsSecurity)) {
            foreach ($choices as $candidate=>$title) {
                $layout=OriginalDocuments::resolve($db,$kind,$candidate);
                if (array_diff($required,$layout['fields']) || ($needsSecurity && !WordSecurityTerms::compatible($layout))) {
                    $excluded[$candidate]=$title;
                } else $resolved[$candidate]=$layout;
            }
            $choices=array_diff_key($choices,$excluded);
        }
        $requested=$selection[$kind]??null;
        if ($requested!==null && (!is_scalar($requested) || !ctype_digit((string)$requested))) {
            throw new RuntimeException('Выберите действующий шаблон.',422);
        }
        $chosen=$requested===null?array_key_first($choices):(int)$requested;
        if ($forForm && isset($excluded[$chosen])) $chosen=array_key_first($choices);
        if (!isset($choices[$chosen])) {
            $message=$needsSecurity && !$choices
                ? 'Нужен утверждённый Word-шаблон с условием об обеспечительном платеже. Готовый договор можно приложить вручную.'
                : 'Выберите совместимый утверждённый шаблон и откройте форму заново.';
            throw new RuntimeException($message,422);
        }
        $source=$mixedTemplate
            ? $mixedTemplate['asset']+[
                'kind'=>'mixed','template_id'=>$chosen,'template_version'=>(int)$mixedTemplate['version'],
                'fields'=>DocxTemplate::fields($mixedTemplate['asset']['path']),
                'template_values'=>['base'=>'','custom_clauses'=>$mixedTemplate['body']??'',
                    'template_version'=>(string)$mixedTemplate['version']],
            ]
            : ($resolved[$chosen]??OriginalDocuments::resolve($db,$kind,$chosen));
        if ($needsSecurity && !WordSecurityTerms::compatible($source)) {
            throw new RuntimeException('Нужен утверждённый Word-шаблон с условием об обеспечительном платеже. Готовый договор можно приложить вручную.',422);
        }
        if (!$needsSecurity && !$auxiliary && in_array(WordSecurityTerms::FIELD,$source['fields'],true)) {
            throw new RuntimeException('Сначала согласуйте кратность обеспечения в карточке договора.',409);
        }
        $securityWording=$draft?WordSecurityTerms::draftWording($source):WordSecurityTerms::wording($source,$security,$data['values']['vat']);
        $fields=array_values(array_diff($source['fields'],array_keys($source['template_values']??[])));
        if (in_array('party_intro',$fields,true) && !in_array($data['partyType'],['company','entrepreneur'],true)) {
            throw new RuntimeException('Проверьте тип контрагента в карточке клиента перед формированием Word.',422);
        }
        $plans=[];$missingPlans=[];
        if (in_array($kind,['office','mixed','apartment-person'],true)) {
            $plans=WordAppendixPlan::load($db,self::roomsWithPlan($data['terms']),$missingPlans);
            if ($missingPlans && !$forForm) {
                $appendix=WordAppendixPlan::number($kind);
                throw new RuntimeException('Добавьте план в карточку объекта «'.reset($missingPlans).'» для приложения № '.$appendix.'.',422);
            }
        }
        $planProof=self::planFingerprints($plans);
        $sources=[$kind=>$source];
        $acts=$auxiliary?[]:WordHandoverDrafts::plan($db,$data['terms'],$kind==='apartment-person');
        $fields=array_values(array_unique([...$fields,...WordHandoverDrafts::commonFields($acts)]));
        $values=$data['values']+$securityWording['values'];
        if ($kind==='apartment-person') $values+=ApartmentWord::contractFields($values['vat']);
        if ($automatic && ($mixedTemplate || in_array($kind.'_subjects',$fields,true)) && !empty($data['subjectWarnings'][$kind])) {
            throw new RuntimeException('Не хватает данных объекта для Word: '.implode('; ',$data['subjectWarnings'][$kind]).'.',422);
        }
        if ($automatic && $kind==='office' && empty($values['handover_deadline_words'])) {
            $values['handover_deadline_words']=$values['start_date_words'];
        }
        if ($pricedObjects) {
            $rates=[];
            $sum='0.00';
            foreach ($data['terms'] as $term) {
                $rates[]=$term['name'].' — '.Documents::amountText($term['amount']).' руб. с НДС';
                $sum=bcadd($sum,$term['amount'],2);
            }
            if (bccomp($sum,$data['record']['amount'],2)!==0) {
                throw new RuntimeException('Сумма ставок по объектам отличается от общей аренды. Проверьте условия договора.',422);
            }
            $values['rent_object_rates']=implode("\n",$rates);
        }
        $values=WordGenerationData::complete($values,[],$fields,$data['partyType'],$automatic);
        $leaseTerms=[];
        if ($mixedTemplate) {
            [$values,$leaseTerms]=self::mixedValues($values,$data['terms'],$data['contract']);
        }
        $singleOffice=$automatic && SingleOfficeWord::applies($sources['office']['sha256']??null,count($data['terms']));
        return array_replace($data,compact('sources','acts','fields','values','plans','planProof','choices','excluded','missingPlans',
            'leaseTerms','security','securityWording','singleOffice'));
    }

    private static function mixedValues(array $values,array $terms,array $contract): array
    {
        $rows=[];
        foreach ($terms as $term) {
            $type=in_array($term['type'],TemplateAssets::PARKING_TYPES,true)?'Машино-место':'Помещение';
            $from=Documents::dateText($term['start_date']??$contract['start_date']);
            $to=Documents::dateText($term['end_date']??$contract['end_date']);
            $rows[]=[$type.' № '.$term['name'],$term['area']===null?'—':DirectoryUi::area((string)$term['area']),
                $from.' — '.$to,Documents::amountText($term['amount'])];
        }
        $notes="Приложение № 1 — поэтажные планы помещений.\nНа каждый объект составляется отдельный акт приёма-передачи.";
        $values['terms']=implode("\n",array_map(static fn(array $row): string => implode(' · ',$row),$rows))."\n".$notes;
        $values['effective']='Срок аренды: '.Documents::dateText($contract['start_date']).' — '.Documents::dateText($contract['end_date']);
        $values['vat']='В том числе НДС '.$values['vat'].'%.';
        $values['total']=rtrim($values['total'],'.');
        if (!empty($values['party_intro'])) {
            $values['party']=$values['party_intro'].'. ИНН '.$values['party_inn'].', '.$values['party_address'];
        }
        return [$values,['rows'=>$rows,'notes'=>$notes]];
    }

    private static function hidden(string $name,mixed $value): string
    {
        return '<input type="hidden" name="'.View::e($name).'" value="'.View::e($value).'">';
    }

    public static function action(array $contract): string
    {
        if(TemplateAssets::contractKind(DB::pdo(),$contract)!=='mixed')return RentalUI::button('Сформировать пакет Word','/rental/word-form?id='.$contract['id'].'&version='.$contract['version']);
        // No mixed owner sample was supplied; preserve its existing approved Word path.
        return '<form method="post" action="/rental/generate">'.self::hidden('_csrf',Http::csrf())
            .self::hidden('id',$contract['id']).self::hidden('version',$contract['version'])
            .'<button class="btn btn-secondary" name="format" value="docx">Сформировать Word смешанного договора</button></form>';
    }

    public static function form(?array $review=null): string
    {
        $entity=$review?'contract':(string)($_GET['entity_type']??'contract');
        $id=(int)($review['id']??$_GET['id']??0);$version=(int)($review['version']??$_GET['version']??0);
        $selection=is_array($_GET['template']??null)?$_GET['template']:[];
        if(($_GET['mode']??'')==='room-change')$selection['mode']='room-change';
        $db=DB::pdo();$plan=self::plan($db,$entity,$id,$version,$selection,true);$form='word-pack-'.bin2hex(random_bytes(6));
        $kind=array_key_first($plan['sources']);
        $source=$plan['sources'][$kind];
        $common=self::hidden('entity_type',$entity).self::hidden('id',$id).self::hidden('version',$version);
        $body=RentalUI::pairs([['Договор',$plan['contract']['number']],['Арендатор',$plan['party']['name']],
            ['Помещения',$plan['values']['room_numbers']],['Аренда с НДС',Documents::amountText($plan['record']['amount']).' ₽'],
            ['Шаблон Word',$plan['choices'][$source['template_id']]]]);
        if ($plan['missingPlans']) {
            $body.=RentalUI::alert('Добавьте план для приложения № 1',
                'Менеджер может загрузить PDF, PNG или JPEG в карточке объекта через «Редактировать». Если договор уже согласован в Word или PDF, загрузите готовый файл ниже.','warning');
            foreach ($plan['missingPlans'] as $objectId=>$name) {
                $body.=PagePolicy::level('rental.objects',Auth::user())>=1
                    ? '<div class="demo-row">'.RentalUI::button('Карточка объекта «'.$name.'»','/rental/object?id='.$objectId).'</div>'
                    : RentalUI::pairs([['Объект',$name]]);
            }
            if ($review) return $body;
            return RentalUI::modal('Сформировать пакет Word',$body.LegalReview::upload($plan['contract']),
                RentalUI::button('Перейти к проверке юристом','/rental/action-form?id='.$id.'&action=contract.legal'),'approvals');
        }
        if ($plan['excluded']) $body.=RentalUI::alert('Некоторые редакции пропущены',
            'Для этого пакета нужны поля плана, преамбулы ИП, ставок по объектам или условия об обеспечении. Исходники доступны в разделе «Шаблоны документов».');
        if (count($plan['choices'])>1) {
            $body.='<form class="registry-ui-modal-grid" method="get" action="'.($review?'/rental/contract':'/rental/word-form').'">'
                .$common.($review?self::hidden('word',1):'');
            if (isset($selection['mode'])) $body.=self::hidden('mode',$selection['mode']);
            $body.=DirectoryUi::select('template['.$kind.']',OriginalDocuments::TITLES[$kind],$plan['choices'],$source['template_id']);
            $body.='<div class="demo-row"><button class="btn btn-secondary">Применить выбор шаблонов</button></div></form>';
        }
        $body.='<form class="registry-ui-modal-grid" id="'.$form.'" method="post" action="/rental/generate">'.$common.self::hidden('_csrf',Http::csrf())
            .self::hidden('original_pack',1).self::hidden('request_key',bin2hex(random_bytes(16)));
        foreach($plan['sources'] as $kind=>$source)$body.=self::hidden('template['.$kind.']',$source['template_id'])
            .self::hidden('source_hash['.$kind.']',$source['sha256']);
        foreach ($plan['acts'] as $objectId=>$act) $body.=self::hidden('source_hash[act-'.$objectId.']',$act['source']['sha256']);
        if ($review) $body.=self::hidden('review_workspace',1);
        if($plan['plans'])$body.=self::hidden('source_hash[office_plan]',hash('sha256',Importer::canonicalJson($plan['planProof'])));
        if(isset($selection['mode']))$body.=self::hidden('template[mode]',$selection['mode']);
        $inputs=WordGenerationData::inputs($plan['fields'],$plan['values'],$plan['partyType']);
        if($inputs)$body.=RentalUI::alert('Нужны дополнительные данные','Заполните отсутствующие сведения. Данные договора и расчётные суммы подставляются автоматически.');
        foreach($inputs as $key=>$field)$body.=Controller::input('data['.$key.']',$field['label'],'',$field['type'],true);
        if ($review) return $body.'<div class="demo-row"><button class="btn btn-secondary" type="submit">'
            .'Сформировать документы</button></div></form>';
        $body.='</form>';
        return RentalUI::modal(isset($selection['mode'])?'Смена номера помещения · Word':'Сформировать пакет Word',$body,
            '<button class="btn btn-primary" type="submit" form="'.$form.'">Сформировать документы</button>','approvals');
    }

    public static function produce(PDO $db,string $entity,int $id,int $version,array $selection,array $input,array $hashes,string $requestKey,array &$created,bool $automatic=false): array
    {
        FileOrder::lock($db);
        $plan=self::plan($db,$entity,$id,$version,$selection,automatic:$automatic);
        if(!preg_match('/^[a-f0-9]{32}$/D',$requestKey))throw new RuntimeException('Откройте форму генерации повторно.',422);
        $request=[$entity,$id,$version,$selection,$input,$hashes];
        if ($automatic) $request[]='automatic';
        if ($plan['security']!==null) $request[]=$plan['security'];
        $fingerprint=hash('sha256',Importer::canonicalJson($request));
        $q=$db->prepare("SELECT fact_json FROM rental_facts WHERE namespace='word_request' AND source_key=?");$q->execute([$requestKey]);$previous=$q->fetchColumn();
        if ($previous) {
            $previous=Importer::decodeExact($previous);
            if ($previous['fingerprint']!==$fingerprint) throw new RuntimeException('Ключ формы уже использован.',409);
            $pack=self::evidence($db,$previous['primary']);
            $current=array_map(self::sourceProof(...),$plan['sources']);
            foreach ($plan['acts'] as $objectId=>$act) $current['act-'.$objectId]=self::sourceProof($act['source']);
            if (Importer::canonicalJson($current)!==Importer::canonicalJson($pack['sources']??[])
                || !self::signerSourceMatches($db,$plan['contract'],$pack)
                || !self::securityWordingMatches($pack,$plan['security'])) {
                throw new RuntimeException('Шаблоны изменились. Откройте форму заново.',409);
            }
            return $pack;
        }
        $values=self::packValues($plan,$input,$automatic);
        if ($plan['plans'] && (!is_string($hashes['office_plan']??null) ||
            !hash_equals(hash('sha256',Importer::canonicalJson($plan['planProof'])),$hashes['office_plan']))) {
            throw new RuntimeException('План изменился. Откройте форму заново.',409);
        }
        $proof=[];
        foreach ($plan['sources'] as $kind=>$source) {
            if (!is_string($hashes[$kind]??null) || !hash_equals($source['sha256'],$hashes[$kind]))
                throw new RuntimeException('Шаблон изменился. Откройте форму заново.',409);
            $proof[$kind]=self::sourceProof($source);
        }
        foreach ($plan['acts'] as $objectId=>$act) {
            $key='act-'.$objectId;
            $source=$act['source'];
            if (!is_string($hashes[$key]??null) || !hash_equals($hashes[$key],$source['sha256']))
                throw new RuntimeException('Состав актов изменился. Откройте форму заново.',409);
            $proof[$key]=self::sourceProof($source);
        }
        $directory=Documents::directory();
        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory))
            throw new RuntimeException('Хранилище документов недоступно.');
        $files=[];
        foreach (self::writeFiles($db,$plan,$values,$directory,$created) as $index=>$file) {
            $storedKind=match ($file['kind']) {
                'office-plan'=>'word-office-plan',
                'handover','parking-handover'=>'word-handover',
                default=>'word-'.$file['kind'],
            };
            self::attach($db,$file['id'],$entity,$id,$version,$storedKind,$file['filename'],
                $created[$file['id']],$file['sha256'],$file['mime']);
            if ($index===0) {
                WordSecurityTerms::remember($db,$plan['contract'],$file['sha256'],$plan['security']);
            }
            unset($file['mime']);
            $files[]=$file;
        }
        unset($values['party_passport']);
        $layout=$plan['singleOffice'] ? SingleOfficeWord::LAYOUT_VERSION : self::LAYOUT_VERSION;
        $pack=['primary'=>$files[0]['id'],'entity'=>$entity,'entity_id'=>$id,'version'=>$version,
            'layout_version'=>$layout,'files'=>$files,'sources'=>$proof,'values'=>$values];
        $pack['signer_source']=self::signerSource($db,$plan['contract']);
        if ($plan['planProof']) $pack['plan_sources']=$plan['planProof'];
        if ($plan['security']!==null) $pack['security']=$plan['security'];
        if (self::usesOfficeMultiMonthSecurity($pack,$plan['security'])) {
            $pack['office_security_wording']=self::OFFICE_MULTI_MONTH_SECURITY_WORDING;
        }
        $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES('word_pack',?,?,0)")->execute([$pack['primary'],Importer::json($pack)]);
        $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES('word_request',?,?,0)")->execute([$requestKey,Importer::json(['fingerprint'=>$fingerprint,'primary'=>$pack['primary']])]);
        Audit::record('document.generate-package',$entity,$id,null,['files'=>$files,'sources'=>$proof]);
        return $pack;
    }

    private static function packValues(array $plan,array $input,bool $automatic): array
    {
        $inputs=WordGenerationData::inputs($plan['fields'],$plan['values'],$plan['partyType'],$automatic);
        if (array_diff_key($input,$inputs)) {
            throw new RuntimeException('Нельзя подменять данные договора или расчётные суммы.',422);
        }
        if ($automatic && $inputs) {
            throw new RuntimeException('Не хватает данных для Word: '.implode(', ',array_column($inputs,'label')).'.',422);
        }
        $values=WordGenerationData::complete($plan['values'],$input,$plan['fields'],$plan['partyType'],$automatic);
        foreach ($plan['sources'] as $source) {
            $optional=OriginalDocuments::optionalFields($plan['partyType']);
            $fields=array_diff($source['fields'],array_keys($source['template_values']??[]),$optional,['office_plan']);
            foreach ($fields as $field) {
                if (trim((string)($values[$field]??''))==='') {
                    throw new RuntimeException('Заполните: '.OriginalDocuments::label($field),422);
                }
            }
        }
        return $values;
    }

    private static function writeFiles(PDO $db,array $plan,array $values,string $directory,array &$created,bool $draft=false): array
    {
        $files=[];
        foreach ($plan['sources'] as $kind=>$source) {
            $id=bin2hex(random_bytes(16));
            $path=$created[$id]=$directory.'/'.$id.'.docx';
            $phrases=$plan['securityWording']['phrases'];
            if ($plan['singleOffice']) {
                $phrases=array_replace($phrases,SingleOfficeWord::phrases($values,$plan['partyType'],$plan['security']));
            }
            if ($kind==='mixed') {
                $inlinePlans=in_array('office_plan',$source['fields'],true)?$plan['plans']:[];
                DocxTemplate::build($source['path'],array_replace($values,$source['template_values']),$kind,$path,null,$inlinePlans,$plan['leaseTerms'],$phrases);
            } else {
                OriginalDocuments::buildSource($source,$values,$path,$plan['plans'],$phrases);
            }
            $filename=mb_substr(OriginalDocuments::TITLES[$kind].' №'.$plan['contract']['number'],0,220).'.docx';
            $files[]=self::wordFile($id,$path,$filename,$kind,$draft);
        }
        foreach ($plan['acts'] as $act) {
            $id=bin2hex(random_bytes(16));
            $path=$created[$id]=$directory.'/'.$id.'.docx';
            $filename=WordHandoverDrafts::build($db,$plan['contract'],$act,$values,$path,isset($plan['sources']['mixed']));
            $files[]=self::wordFile($id,$path,$filename,$act['source']['kind'],$draft);
        }
        foreach ($plan['plans'] as $officePlan) {
            $extension=$officePlan['extension'];
            $id=bin2hex(random_bytes(16));
            $path=$created[$id]=$directory.'/'.$id.'.'.$extension;
            if (file_put_contents($path,$officePlan['bytes'])!==strlen($officePlan['bytes'])) {
                throw new RuntimeException('Не удалось сохранить поэтажный план объекта «'.$officePlan['name'].'».');
            }
            if ($extension==='pdf') Documents::validateFile($path,$extension);
            $appendix=WordAppendixPlan::number(array_key_first($plan['sources']));
            $filename=mb_substr('Приложение № '.$appendix.' · поэтажный план '.$officePlan['name'].' к договору №'.$plan['contract']['number'],0,220).'.'.$extension;
            $files[]=['id'=>$id,'sha256'=>$officePlan['sha256'],'filename'=>$filename,'kind'=>'office-plan','mime'=>$officePlan['mime']];
        }
        return $files;
    }

    private static function wordFile(string $id,string $path,string $filename,string $kind,bool $draft): array
    {
        if ($draft) {
            DocxTemplate::markDraft($path);
            $filename='Проект · '.$filename;
        }
        Documents::validateFile($path,'docx');
        return ['id'=>$id,'sha256'=>hash_file('sha256',$path),'filename'=>$filename,'kind'=>$kind,'mime'=>DocxTemplate::MIME];
    }

    private static function sourceProof(array $source): array
    {
        return array_intersect_key($source,array_flip(['template_id','template_version','sha256']));
    }

    private static function roomsWithPlan(array $terms): array
    {
        return array_filter($terms,static fn(array $term): bool => !in_array($term['type'],TemplateAssets::PARKING_TYPES,true));
    }

    private static function planFingerprints(array $plans): array
    {
        return array_map(static fn(array $plan): string => $plan['sha256'],$plans);
    }

    private static function signerSource(PDO $db,array $contract): array
    {
        $details=DirectoryDetails::read($db,'parties',(int)$contract['party_id']);
        return array_intersect_key($details,array_flip(['signer','signer_genitive','signer_position','signer_basis']));
    }

    private static function signerSourceMatches(PDO $db,array $contract,array $pack): bool
    {
        $current=self::signerSource($db,$contract);
        if (!isset($pack['signer_source'])) {
            return $pack['files'][0]['kind']!=='office' && empty($current['signer_genitive']);
        }
        return Importer::canonicalJson($current)===Importer::canonicalJson($pack['signer_source']);
    }

    private static function usesOfficeMultiMonthSecurity(array $pack,?array $security): bool
    {
        return ($pack['files'][0]['kind']??null)==='office' && ($security['multiple']??0)>1;
    }

    private static function securityWordingMatches(array $pack,?array $security): bool
    {
        return !self::usesOfficeMultiMonthSecurity($pack,$security)
            || ($pack['office_security_wording']??null)===self::OFFICE_MULTI_MONTH_SECURITY_WORDING;
    }

    private static function archiveSourcesMatch(PDO $db,array $contract,array $pack): bool
    {
        if (!$pack) return false;
        $kind=$pack['files'][0]['kind'];
        if (!self::securityWordingMatches($pack,$pack['security']??null)
            || !self::signerSourceMatches($db,$contract,$pack)) return false;
        $owners=OriginalDocuments::ownerKinds();
        if (isset($owners[$kind]) && ($pack['sources'][$kind]['sha256']??null)!==OwnerWordTemplates::digest($db,$kind)) return false;
        $apartment=$kind==='apartment-person';
        $terms=BillableTerms::forContract($db,(int)$contract['id']);
        $digests=[];
        foreach (array_column($terms,null,'object_id') as $id=>$object) {
            $actKind=WordHandoverDrafts::kind($object,$apartment);
            $digests[$actKind]??=OwnerWordTemplates::digest($db,$actKind);
            if (($pack['sources']['act-'.$id]['sha256']??null)!==$digests[$actKind]) return false;
        }
        if (!in_array($kind,['office','mixed','apartment-person'],true)) return true;
        $missing=[];
        $plans=WordAppendixPlan::load($db,self::roomsWithPlan($terms),$missing);
        return !$missing && Importer::canonicalJson($pack['plan_sources']??[])
            ===Importer::canonicalJson(self::planFingerprints($plans));
    }

    private static function attach(PDO $db,string $fileId,string $entity,int $id,int $version,string $kind,string $filename,string $path,string $hash,string $mime): void
    {
        $db->prepare('INSERT INTO rental_files(id,entity_type,entity_id,version,kind,filename,path,sha256,mime) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$fileId,$entity,$id,$version,$kind,$filename,basename($path),$hash,$mime]);
        FileOrder::assign($db,$fileId);
    }

    public static function generate(): never
    {
        Http::checkCsrf();$created=[];
        try{$pack=DB::transaction(function($db)use(&$created){
            foreach(['template','data','source_hash'] as $key)if(!is_array($_POST[$key]??[]))throw new RuntimeException('Некорректная форма.',422);
            return self::produce($db,(string)($_POST['entity_type']??''),(int)($_POST['id']??0),(int)($_POST['version']??0),
                $_POST['template']??[],$_POST['data']??[],$_POST['source_hash']??[],(string)($_POST['request_key']??''),$created);
        });}catch(\Throwable $e){Documents::removeUncommitted(DB::pdo(),$created);throw $e;}
        if (isset($_POST['review_workspace'])) {
            Http::redirect('/rental/contract?id='.$pack['entity_id'].'&word_file='.$pack['primary']);
        }
        Http::redirect('/rental/word-pack?file='.$pack['primary']);
    }

    public static function currentDraft(PDO $db,array $contract): string
    {
        $query=$db->prepare("SELECT id FROM rental_files WHERE entity_type='contract' AND entity_id=? AND version=?
            AND kind IN ('word-mixed','word-office','word-parking','word-office-person','word-parking-person','word-apartment-person')
            ORDER BY upload_order DESC LIMIT 1");
        $query->execute([$contract['id'],$contract['version']]);
        return (string)$query->fetchColumn();
    }

    public static function evidence(PDO $db,string $primary): array
    {
        $q=$db->prepare("SELECT fact_json FROM rental_facts WHERE namespace='word_pack' AND source_key=?");$q->execute([$primary]);$raw=$q->fetchColumn();
        if(!$raw)return [];$pack=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        foreach($pack['files'] as $item){$q=$db->prepare('SELECT * FROM rental_files WHERE id=?');$q->execute([$item['id']]);$f=$q->fetch();
            if(!$f||$f['entity_type']!==$pack['entity']||(int)$f['entity_id']!==$pack['entity_id']||(int)$f['version']!==$pack['version']||!hash_equals($item['sha256'],$f['sha256']))throw new RuntimeException('Состав пакета изменился.',409);
            Evidence::integrity($f);
        }
        return $pack;
    }

    public static function links(array $pack): string
    {
        $body='';foreach($pack['files']??[] as $file)$body.='<div class="demo-row"><a class="btn btn-secondary" href="/rental/download?id='.View::e($file['id']).'">'.View::e($file['filename']).'</a></div>';
        return $body;
    }

    public static function inherit(PDO $db,array $file): void
    {
        $q=$db->prepare("SELECT id FROM rental_files WHERE entity_type=? AND entity_id=? AND version=? AND kind='lawyer-file' AND id<>? ORDER BY upload_order DESC LIMIT 1");
        $q->execute([$file['entity_type'],$file['entity_id'],$file['version'],$file['id']]);$previous=$q->fetchColumn();
        if(!$previous||!($pack=self::evidence($db,$previous)))return;
        $pack['primary']=$file['id'];$pack['files'][0]=array_replace($pack['files'][0],array_intersect_key($file,array_flip(['id','sha256','filename'])));
        $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES('word_pack',?,?,0)")->execute([$file['id'],Importer::json($pack)]);
    }

    public static function archive(): never
    {
        if ((Auth::user()['role']??null)!=='lawyer') throw new RuntimeException('Архив доступен юристу.',403);
        Auth::requirePermission('rental.approve.legal');
        PagePolicy::requireCommand('contract.legal');
        $db=DB::pdo();
        $prepare=($_SERVER['REQUEST_METHOD']??'GET')==='POST';
        if ($prepare) {
            Http::checkCsrf();
            $id=(int)($_POST['id']??0);
            $created=[];
            try {
                [$contract,$pack]=DB::transaction(function (PDO $db) use ($id,&$created): array {
                    FileOrder::lock($db);
                    $contract=self::archiveContract($db,$id);
                    Service::version($contract,$_POST);
                    $security=WordSecurityTerms::current($db,$contract);
                    $pack=self::evidence($db,self::currentDraft($db,$contract));
                    $dated=$contract['document_date']
                        && ($pack['values']['act_date_words']??'')===WordGenerationData::dateWords($contract['document_date']);
                    $kind=$pack['files'][0]['kind']??null;
                    $layout=SingleOfficeWord::applies($pack['sources']['office']['sha256']??null,count($pack['plan_sources']??[]))
                        ? SingleOfficeWord::LAYOUT_VERSION : self::LAYOUT_VERSION;
                    $oldLayout=in_array($kind,['office','parking','mixed'],true)
                        && ($pack['layout_version']??0)!==$layout;
                    $blankOfficeDeadline=$kind==='office'
                        && ($pack['values']['handover_deadline_words']??null)==='«___» ____________ 20___ года';
                    if (!$dated || $oldLayout || $blankOfficeDeadline || !WordSecurityTerms::matches($security,$pack['security']??null)
                        || !self::archiveSourcesMatch($db,$contract,$pack)) {
                        $pack=self::prepareArchive($db,$contract,(string)($_POST['request_key']??''),$created);
                    }
                    return [$contract,$pack];
                });
            } catch (\Throwable $error) {
                Documents::removeUncommitted($db,$created);
                throw $error;
            }
        } else {
            $contract=self::archiveContract($db,(int)($_GET['id']??0));
            $security=WordSecurityTerms::current($db,$contract);
            $pack=self::evidence($db,self::currentDraft($db,$contract));
            if ($pack && !WordSecurityTerms::matches($security,$pack['security']??null)) {
                throw new RuntimeException('Кратность обеспечения изменилась. Скачайте заполненные шаблоны заново из карточки договора.',409);
            }
            if ($pack && !self::archiveSourcesMatch($db,$contract,$pack)) {
                throw new RuntimeException('Шаблон или план помещения изменился либо обновились реквизиты подписанта. Скачайте заполненные документы заново из карточки договора.',409);
            }
        }
        if (!$pack || ($pack['entity']??null)!=='contract' || $pack['entity_id']!==(int)$contract['id']
            || $pack['version']!==(int)$contract['version']) {
            throw new RuntimeException('Сначала подготовьте заполненные шаблоны для этой версии договора.',404);
        }

        $lookup=$db->prepare('SELECT path FROM rental_files WHERE id=?');
        $paths=[];
        foreach ($pack['files'] as $file) {
            $lookup->execute([$file['id']]);
            $path=$lookup->fetchColumn();
            if (!$path) throw new RuntimeException('Не удалось найти файл комплекта.');
            $paths[$file['id']]=Documents::directory().'/'.basename($path);
        }
        self::streamZip($pack['files'],$paths,'Договор №'.$contract['number'].' · заполненные шаблоны.zip','contract-templates.zip');
        exit;
    }

    public static function draftArchive(): void
    {
        Http::checkCsrf();
        $id=(int)($_POST['id']??0);
        $version=(int)($_POST['version']??0);
        $directory=sys_get_temp_dir().'/lease-draft-'.bin2hex(random_bytes(16));
        if (!mkdir($directory,0700)) throw new RuntimeException('Не удалось подготовить файлы проекта.');
        $created=[];
        try {
            [$files,$filename]=DB::transaction(static function (PDO $db) use ($id,$version,$directory,&$created): array {
                $data=WordGenerationData::loadDraft($db,$id,$version);
                $plan=self::planFromData($db,$data,automatic:true,draft:true);
                $values=self::packValues($plan,[],true);
                $files=self::writeFiles($db,$plan,$values,$directory,$created,draft:true);
                return [$files,'Проект договора №'.$data['contract']['number'].' · комплект.zip'];
            });
            self::streamZip($files,$created,$filename,'contract-draft.zip',$directory);
        } finally {
            foreach ($created as $path) {
                if (is_file($path)) unlink($path);
            }
            rmdir($directory);
        }
    }

    private static function streamZip(array $files,array $paths,string $filename,string $fallback,?string $directory=null): void
    {
        $archive=tempnam($directory ?? sys_get_temp_dir(),'lease-word-');
        if ($archive===false) throw new RuntimeException('Не удалось открыть временный файл для архива.');
        $zip=new \ZipArchive();
        try {
            if ($zip->open($archive,\ZipArchive::OVERWRITE)!==true) {
                throw new RuntimeException('Не удалось создать ZIP.');
            }
            $names=[];
            foreach ($files as $index=>$file) {
                // ZIP treats both slash forms as paths. Preserve their visual meaning in a flat filename.
                $original=str_replace(['/','\\'],'∕',$file['filename']);
                $name=$original;
                $suffix=$index+1;
                while (isset($names[$name])) $name=($suffix++).' · '.$original;
                $names[$name]=true;
                if (!$zip->addFile($paths[$file['id']],$name)) {
                    throw new RuntimeException('Не удалось включить файл в архив.');
                }
            }
            if (!$zip->close()) throw new RuntimeException('Не удалось сохранить ZIP.');
            header('Content-Type: application/zip');
            header("Content-Disposition: attachment; filename=\"".$fallback."\"; filename*=UTF-8''".rawurlencode($filename));
            header('Content-Length: '.filesize($archive));
            header('Cache-Control: private, no-store');
            readfile($archive);
        } finally {
            unset($zip);
            unlink($archive);
        }
    }

    private static function archiveContract(PDO $db,int $id): array
    {
        $contract=Access::contract($id,2);
        if (!LegalReview::assigned($contract) || !LegalHandoff::ready($db,$contract)) {
            throw new RuntimeException('Сначала подтвердите контрагента и условия договора.',409);
        }
        return $contract;
    }

    private static function prepareArchive(PDO $db,array $contract,string $key,array &$created): array
    {
        $id=(int)$contract['id'];
        $version=(int)$contract['version'];
        $plan=self::plan($db,'contract',$id,$version,automatic:true);
        $missing=WordGenerationData::inputs($plan['fields'],$plan['values'],$plan['partyType'],automatic:true);
        if ($missing) {
            throw new RuntimeException('Не хватает данных для Word: '.implode(', ',array_column($missing,'label')).'.',422);
        }
        $selection=array_map(static fn(array $source):int=>$source['template_id'],$plan['sources']);
        $hashes=array_map(static fn(array $source):string=>$source['sha256'],$plan['sources']);
        foreach ($plan['acts'] as $objectId=>$act) $hashes['act-'.$objectId]=$act['source']['sha256'];
        if ($plan['plans']) $hashes['office_plan']=hash('sha256',Importer::canonicalJson($plan['planProof']));
        return self::produce($db,'contract',$id,$version,$selection,[],$hashes,$key,$created,automatic:true);
    }

    public static function card(): string
    {
        $id=(string)($_GET['file']??'');$q=DB::pdo()->prepare('SELECT * FROM rental_files WHERE id=?');$q->execute([$id]);
        $file=$q->fetch()?:throw new RuntimeException('Файл не найден.',404);Access::file($file);
        $pack=self::evidence(DB::pdo(),$id);if(!$pack)throw new RuntimeException('Пакет не найден.',404);
        $auxiliary=$pack['files'][0]['kind']==='room-change';
        return RentalUI::modal('Документы Word сформированы',self::links($pack),RentalUI::button($auxiliary?'Вернуться к договору':'Вернуться к согласованию',
            $auxiliary?'/rental/contract?id='.$pack['entity_id']:'/rental/action-form?id='.$pack['entity_id'].'&action=contract.legal',true),'approvals');
    }
}
