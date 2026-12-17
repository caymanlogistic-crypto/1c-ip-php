<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth,BillableTerms,PagePolicy};
use PDO;
use RuntimeException;

final class WordGenerationData
{
    public static function dateWords(string $date): string
    {
        Service::date($date);[$year,$month,$day]=explode('-',$date);
        return '«'.$day.'» '.['01'=>'января','02'=>'февраля','03'=>'марта','04'=>'апреля','05'=>'мая','06'=>'июня',
            '07'=>'июля','08'=>'августа','09'=>'сентября','10'=>'октября','11'=>'ноября','12'=>'декабря'][$month].' '.$year.' года';
    }

    public static function floorWords(string $floor): string
    {
        if (!preg_match('/^-?\d{1,3}$/D',trim($floor))) return '';
        $number=(int)$floor;
        $ordinal=new \NumberFormatter('ru_RU',\NumberFormatter::SPELLOUT);
        $ordinal->setTextAttribute(\NumberFormatter::DEFAULT_RULESET,'%spellout-ordinal-masculine-prepositional');
        $words=$ordinal->format(abs($number));
        return $words===false?'':($number<0?'минус ':'').$words;
    }

    public static function load(PDO $db,string $entity,int $id,int $version,bool $auxiliary=false): array
    {
        Auth::requirePermission('rental.read');Auth::requirePermission('rental.approve.legal');Service::roles(['lawyer']);
        $record=match($entity){'contract'=>Access::contract($id,$auxiliary?1:2),'document'=>Access::document($id,2),default=>throw new RuntimeException('Неизвестный документ.',403)};
        PagePolicy::requireCommand($entity==='contract'?'contract.legal':'document.legal');Service::version($record,['version'=>$version]);
        if (!($record['status']==='legal'||$record['status']==='returned'&&$record['return_to']==='lawyer'
            ||$auxiliary&&$entity==='contract'&&$record['status']==='active'))throw new RuntimeException('Формирование не назначено юристу.',409);
        $contract=$entity==='contract'?$record:Service::get($db,'contracts',(int)$record['contract_id']);
        if ($entity==='document'&&!hash_equals($record['base_hash'],Evidence::documentBase($db,(int)$contract['id'])))throw new RuntimeException('Исходные условия договора изменились.',409);
        $terms=$entity==='contract'?BillableTerms::forContract($db,$id):BillableTerms::forDocument($db,$id);
        return self::fromRecord($db,$entity,$record,$contract,$terms,$auxiliary);
    }

    public static function loadDraft(PDO $db,int $id,int $version): array
    {
        Auth::requirePermission('rental.read');
        Auth::requirePermission('rental.write');
        Service::roles(['manager']);
        PagePolicy::requireCommand('contract.edit');
        $contract=Access::contract($id,2);
        Service::version($contract,['version'=>$version]);
        $draft=ContractDraft::input($contract);
        if ($contract['status']!=='draft' || $draft===null) {
            throw new RuntimeException('Комплект проекта доступен для сохранённого черновика.',409);
        }
        if (empty($contract['party_id'])) {
            throw new RuntimeException('Выберите контрагента и сохраните черновик.',422);
        }
        if (!$contract['document_date'] || !$contract['start_date'] || !$contract['end_date']) {
            throw new RuntimeException('Заполните дату договора, начало и окончание аренды и сохраните черновик.',422);
        }
        if ($contract['start_date']>$contract['end_date']) {
            throw new RuntimeException('Окончание аренды указано раньше начала.',422);
        }
        foreach (array_keys((array)($draft['part_terms'] ?? [])) as $slot) {
            if (trim((string)($draft['term_amount'][$slot] ?? ''))!=='') {
                throw new RuntimeException('Для аренды части нужен соответствующий утверждённый шаблон.',422);
            }
        }
        $objects=ContractDraft::objects($db,$draft);
        if (!$objects) throw new RuntimeException('Добавьте и сохраните объекты аренды.',422);
        ContractDraft::assertObjectTypes(array_column($objects,'type'));
        $terms=[];
        foreach ($objects as $object) {
            $terms[]=[
                'target_kind'=>'physical-object',
                'object_id'=>(int)$object['id'],
                'name'=>$object['name'],
                'type'=>$object['type'],
                'area'=>$object['area'],
                'floor'=>$object['floor'],
                'amount'=>Service::money($object['amount'] ?? ''),
            ];
        }
        return self::fromRecord($db,'contract',$contract,$contract,$terms);
    }

    private static function fromRecord(PDO $db,string $entity,array $record,array $contract,array $terms,bool $auxiliary=false): array
    {
        $q=$db->prepare('SELECT * FROM parties WHERE id=?');$q->execute([$contract['party_id']]);$party=$q->fetch()?:throw new RuntimeException('Контрагент не найден.');
        $partyDetails=DirectoryDetails::read($db,'parties',(int)$party['id']);
        $partyType=$partyDetails['party_type'] ?? '';
        $partyName=DirectoryRules::partyDocumentName($party,$partyDetails);
        $org=$db->query('SELECT * FROM organization WHERE id=1')->fetch();
        if ($org['vat']===null)throw new RuntimeException('Укажите НДС нашей организации в реквизитах перед формированием Word.',422);
        if ($record['amount']===null||bccomp($record['amount'],'0',2)<=0)throw new RuntimeException('Нужна подтверждённая сумма договора.',422);
        if (!$terms)throw new RuntimeException('Нужен подтверждённый состав помещений.',422);
        if (array_filter($terms,static fn($t)=>$t['target_kind']!=='physical-object'))throw new RuntimeException('Эти исходники предназначены для физических помещений и машино-мест. Для иного предмета нужен соответствующий шаблон.',422);
        $q=$db->prepare('SELECT * FROM party_bank_accounts WHERE party_id=? AND operational=1 ORDER BY id LIMIT 1');$q->execute([$party['id']]);$bank=$q->fetch()?:[];
        $area='0.0000';$areaKnown=true;$numbers=[];$floors=[];$floorWords=[];$cadastres=[];
        $buildingNumbers=[];$rights=[];$rightDates=[];$parkingSubjects=[];$officeSubjects=[];$subjectWarnings=[];
        $internalOfficeNumbers=[];
        $q=$db->prepare('SELECT c.id,c.number FROM rental_objects o JOIN cadastre c ON c.id=o.cadastre_id WHERE o.id=?');
        foreach ($terms as $term) {
            if ($term['amount']===null||bccomp($term['amount'],'0',2)<=0)throw new RuntimeException('Нужна подтверждённая цена каждого помещения.',422);
            $numbers[]=$term['name'];if ($term['area']===null)$areaKnown=false;else $area=bcadd($area,$term['area'],4);
            $floor=trim((string)$term['floor']);
            $words=self::floorWords($floor);
            if ($floor!=='') {
                $floors[]=$floor;
                $floorWords[]=$words;
            }
            $object=DirectoryDetails::read($db,'rental_objects',(int)$term['object_id']);
            $buildingNumber=$object['building_room_number'] ?? '';
            $buildingNumbers[]=$buildingNumber;
            $byPlan=$entity==='contract' && $term['type']==='Офис' && $buildingNumber===''
                && !empty($object[ObjectPlan::INTERNAL_NUMBER])
                && ObjectPlan::hasRoomBoundaries(DirectoryDetails::read($db,'object_plan',(int)$term['object_id']));
            if ($byPlan) $internalOfficeNumbers[]=$term['name'];
            $floorLabel=$words!==''?'на '.$floor.' ('.$words.') этаже':'этаж '.($floor===''?'_____':$floor);
            $size=$term['area']===null?'_____':str_replace('.',',',rtrim(rtrim(bcadd((string)$term['area'],'0',4),'0'),'.'));
            $subject=$term['name'].' — площадь '.$size.' м², '.$floorLabel;
            $parkingSubjects[]=$subject;
            $recordDetails=[];
            $q->execute([$term['object_id']]);
            if ($cadastre=$q->fetch()) {
                $cadastres[]=$cadastre['number'];
                $recordDetails=DirectoryDetails::read($db,'cadastre',(int)$cadastre['id']);
                $rights[]=$recordDetails['ownership_record'] ?? '';
                $rightDates[]=empty($recordDetails['ownership_date'])?'':self::dateWords($recordDetails['ownership_date']);
            }
            $officeSubjects[]=($byPlan ? 'Внутренний №'.$subject."\nЧасть помещения с кадастровым номером ".($cadastre['number']??'_____')
                : $subject."\n№ по документам здания ".($buildingNumber?:'_____').', кадастровый номер '.($cadastre['number']??'_____'))
                ."\nЗапись ЕГРН № ".(($recordDetails['ownership_record']??'')?:'_____')
                .' от '.(!empty($recordDetails['ownership_date'])?Documents::dateText($recordDetails['ownership_date']):'_____');
            $missingGeometry=['площадь'=>$term['area']===null,'этаж'=>$floor===''];
            $missingOffice=$missingGeometry+[
                'номер по документам здания'=>$buildingNumber==='' && !$byPlan,
                'кадастровый номер'=>empty($cadastre['number']),
                'номер записи ЕГРН'=>empty($recordDetails['ownership_record']),
                'дата записи ЕГРН'=>empty($recordDetails['ownership_date']),
            ];
            $missingMixed=$missingGeometry;
            if (!in_array($term['type'],TemplateAssets::PARKING_TYPES,true)) {
                $missingMixed['кадастровый номер']=$missingOffice['кадастровый номер'];
            }
            foreach (['parking'=>$missingGeometry,'office'=>$missingOffice,'mixed'=>$missingMixed] as $type=>$checks) {
                $missing=array_keys(array_filter($checks));
                if ($missing) $subjectWarnings[$type][]='«'.$term['name'].'» — '.implode(', ',$missing);
            }
        }
        $knownList=static fn(array $items): string=>in_array('',$items,true)?'':implode(', ',array_unique($items));
        $values=['number'=>(string)$contract['number'],'date'=>$contract['document_date']?Documents::dateText($contract['document_date']):'',
            'date_words'=>$contract['document_date']?self::dateWords($contract['document_date']):'',
            'start_date_words'=>$record['start_date']?self::dateWords($record['start_date']):'',
            'end_date_words'=>$record['end_date']?self::dateWords($record['end_date']):'',
            'party_full_name'=>$partyName,'party_short_name'=>$partyName,'party_address'=>$party['address']??'',
            'party_postal_address'=>$party['postal_address']??'', 'party_email'=>$party['email']??'',
            'party_inn'=>$party['inn']??'','party_kpp'=>in_array($partyType,['','company'],true)?($party['kpp']??''):'',
            'party_ogrn'=>match($partyType) {
                'company'=>$partyDetails['ogrn']??'', 'entrepreneur'=>$partyDetails['ogrnip']??'', default=>'',
            },
            'party_signer_title'=>$partyDetails['signer_position'] ?? '',
            'party_authority'=>$partyDetails['signer_basis'] ?? '',
            'party_signer_name'=>$partyDetails['signer'] ?? '',
            'party_passport'=>$partyDetails['passport'] ?? '',
            'party_bank_line'=>!empty($bank['account'])&&!empty($bank['bank'])?$bank['account'].' в '.$bank['bank']:'',
            'party_correspondent'=>$bank['correspondent_account']??'','party_bik'=>$bank['bik']??'',
            'area'=>$areaKnown?rtrim(rtrim($area,'0'),'.'):'','room_numbers'=>implode(', ',array_unique($numbers)),
            'floor'=>implode(', ',array_unique($floors)),'cadastre_numbers'=>implode(', ',array_unique($cadastres)),
            'floor_words'=>count($floors)===count($terms)?$knownList($floorWords):'',
            'building_room_numbers'=>$knownList($buildingNumbers),
            ...(count($terms)===1 && $internalOfficeNumbers!==[]?['office_number_by_plan'=>'1']:[]),
            'ownership_record'=>count($rights)===count($terms)?$knownList($rights):'',
            'ownership_date_words'=>count($rightDates)===count($terms)?$knownList($rightDates):'',
            'office_subject_name'=>count($terms)===1?'нежилое помещение':'нежилые помещения',
            'office_subjects'=>implode("\n\n",$officeSubjects),
            'parking_subject_name'=>count($terms)===1?'машино-место':'машино-места',
            'parking_subjects'=>implode("\n",$parkingSubjects),
            'vat'=>rtrim(rtrim(bcadd((string)$org['vat'],'0',4),'0'),'.'),
            'service_start_words'=>$record['start_date']?self::dateWords($record['start_date']):'',
            'service_end_words'=>$record['end_date']?self::dateWords($record['end_date']):'',
            'addendum_date_words'=>$entity==='document'&&$record['document_date']?self::dateWords($record['document_date']):''];
        if ($entity==='contract' && !$auxiliary) $values['act_date_words']=$values['date_words'];
        if (!empty($partyDetails['signer_genitive'])) {
            $values['party_signer_genitive']=$partyDetails['signer_genitive'];
        }
        if (preg_match('/^(\S+)\s+(\S)\S*(?:\s+(\S)\S*)?$/u',$partyDetails['signer'] ?? '',$signer))
            $values['party_signer_short']=$signer[1].' '.$signer[2].'.'.(isset($signer[3])?$signer[3].'.':'');
        if (!empty($party['postal_same_as_legal'])&&$values['party_address']!=='')$values['party_postal_address']=$values['party_address'];
        $values+=self::moneyFields($record['amount'],(string)$org['vat'],'rent');
        $orgBank=$db->query('SELECT * FROM organization_bank_accounts WHERE organization_id=1 AND is_primary=1 ORDER BY id LIMIT 1')->fetch()?:[];
        $fullName=preg_replace('/^ИП\s+/u','Индивидуальный предприниматель ',(string)$org['name']);
        $values+=['organization_full_name'=>$fullName,'organization_ogrnip'=>$org['ogrnip']??'','organization_inn'=>$org['inn']??'',
            'organization_address'=>$org['address']??'','organization_postal_address'=>!empty($org['postal_same_as_legal'])?($org['address']??''):($org['postal_address']??''),
            'organization_account'=>$orgBank['account']??'','organization_bank'=>$orgBank['bank']??'','organization_correspondent'=>$orgBank['correspondent_account']??'','organization_bik'=>$orgBank['bik']??''];
        if(preg_match('/^(?:ИП|Индивидуальный предприниматель)\s+(\S+)\s+(\S)\S*\s+(\S)\S*$/u',(string)$org['name'],$m)) {
            $values['organization_signer_short']=$m[1].' '.$m[2].'.'.$m[3].'.';$values['organization_short_name']='ИП '.$values['organization_signer_short'];
        }
        $values+=['party'=>$partyName.', ИНН '.($party['inn']??'').', '.($party['address']??''),
            'organization'=>$org['name'].', ИНН '.$org['inn'].', '.$org['address'],
            'total'=>Documents::amountText($record['amount']).' руб.',
            'terms'=>implode('; ',array_map(static fn($t)=>$t['name'].' · '.$t['area'].' м²',$terms)),
            'base'=>'К договору №'.$contract['number'].' от '.Documents::dateText($contract['document_date']),
            'effective'=>$entity==='document'?Documents::dateText($record['effective_date']):Documents::dateText($record['start_date']),
            'title'=>$entity==='document'?'Дополнительное соглашение':'Договор аренды'];
        return compact('entity','record','contract','party','partyType','org','terms','values','subjectWarnings');
    }

    public static function moneyFields(string $gross,string $vat,string $prefix): array
    {
        $gross=Service::money($gross);if(bccomp($gross,'0',2)<=0)throw new RuntimeException('Сумма должна быть положительной.',422);
        $denominator=bcadd('1',bcdiv($vat,'100',8),8);
        $net=Billing::round(bcdiv($gross,$denominator,8));$tax=bcsub($gross,$net,2);[$rub,$kop]=explode('.',$net);
        $formatter=new \NumberFormatter('ru_RU',\NumberFormatter::SPELLOUT);$words=$formatter->format((int)$rub);
        if ($words===false)throw new RuntimeException('Не удалось представить сумму прописью.');
        return [$prefix.'_net'=>$rub,$prefix.'_net_kopecks'=>$kop,$prefix.'_net_words'=>$words,$prefix.'_vat'=>Documents::amountText($tax)];
    }

    private static function entrepreneurName(string $name): string
    {
        return preg_replace('/^(?:ИП|Индивидуальный предприниматель)\s+/ui','',trim($name));
    }

    private static function hasEntrepreneurRepresentative(array $values,string $partyType): bool
    {
        if ($partyType!=='entrepreneur' || trim($values['party_signer_name']??'')==='') return false;
        $normalize=static fn(string $name): string=>str_replace('ё','е',mb_strtolower(preg_replace('/\s+/u',' ',self::entrepreneurName($name))));
        return $normalize($values['party_signer_name'])!==$normalize($values['party_full_name']);
    }

    public static function directorTitleGenitive(string $title): ?string
    {
        return match(mb_strtolower(trim($title))) {
            'генеральный директор'=>'генерального директора',
            'директор'=>'директора',
            default=>null,
        };
    }

    public static function companySignerClause(array $values): ?string
    {
        $title=$values['party_signer_title_genitive']??self::directorTitleGenitive($values['party_signer_title']??'');
        if (!$title || empty($values['party_signer_genitive']) || empty($values['party_authority'])) return null;
        $authority=mb_strtolower($values['party_authority'])==='устав'?'Устава':$values['party_authority'];
        $capacity=preg_match('/(?:овна|евна|ична)$/ui',$values['party_signer_name']??'')===1?'действующей':'действующего';
        return 'в лице '.$title.' '.$values['party_signer_genitive'].', '.$capacity.' на основании '.$authority;
    }

    public static function partyRequisiteLines(array $values,string $partyType): array
    {
        $parts=[];
        $registration=$partyType==='entrepreneur'?'ОГРНИП':'ОГРН';
        foreach (['party_address'=>'Юридический адрес','party_postal_address'=>'Почтовый адрес','party_inn'=>'ИНН',
            'party_kpp'=>'КПП','party_ogrn'=>$registration,'party_bank_line'=>'Р/с','party_correspondent'=>'К/с','party_bik'=>'БИК'] as $key=>$label) {
            if (!empty($values[$key])) $parts[]=$label.': '.$values[$key];
        }
        return $parts;
    }

    public static function complete(array $values,array $input,array $fields=[],string $partyType='',bool $automatic=false): array
    {
        $allowed=[];foreach(OriginalDocuments::catalog() as $definition)foreach($definition['fields'] as $field)$allowed[$field]=true;
        foreach(['act_date','handover_deadline','ownership_date','service_date','service_gross'] as $field)$allowed[$field]=true;
        foreach($fields as $field)$allowed[$field]=true;
        foreach(['party_signer_name','party_kpp','party_ogrn'] as $field)$allowed[$field]=true;
        $allowed['contract_document_date']=true;
        foreach ($input as $key=>$value) {
            if (!isset($allowed[$key])||!is_string($value)||mb_strlen($value)>4000||str_contains($value,"\0"))throw new RuntimeException('Некорректные данные генерации.',422);
            // Current recorded facts and computed money are server-owned.
            if (!isset($values[$key])||trim($values[$key])==='')$values[$key]=trim($value);
        }
        foreach(['act_date'=>'act_date_words','handover_deadline'=>'handover_deadline_words','ownership_date'=>'ownership_date_words','service_date'=>'service_date_words'] as $key=>$target)
            if (!empty($values[$key]))$values[$target]=self::dateWords($values[$key]);
        if(!empty($values['contract_document_date'])&&empty($values['date'])){$values['date']=Documents::dateText(Service::date($values['contract_document_date']));$values['date_words']=self::dateWords($values['contract_document_date']);}
        foreach(['passes_count','parking_passes_count'] as $key)if(isset($values[$key])&&!preg_match('/^[0-9]{1,6}$/D',$values[$key]))throw new RuntimeException('Количество пропусков должно быть целым неотрицательным числом.',422);
        if (!empty($values['service_gross'])) {
            $values=array_replace($values,self::moneyFields($values['service_gross'],$values['vat'],'service'));
            $gross=Service::money($values['service_gross']);[$rub,$kop]=explode('.',$gross);
            $words=(new \NumberFormatter('ru_RU',\NumberFormatter::SPELLOUT))->format((int)$rub);
            $values['service_gross_words']=Documents::amountText($gross).' ('.$words.' рублей '.$kop.' копеек)';
        }
        if (empty($values['party_requisites'])) {
            if(!empty($values['party_inn'])&&!empty($values['party_bank_line'])&&!empty($values['party_bik']))
                $values['party_requisites']=implode("\n",self::partyRequisiteLines($values,$partyType));
        }
        $representative=self::hasEntrepreneurRepresentative($values,$partyType);
        if (array_intersect(['party_intro','party_act_intro'],$fields)) {
            if ($partyType==='entrepreneur' && !empty($values['party_ogrn'])) {
                $values['party_intro']='Индивидуальный предприниматель '.self::entrepreneurName($values['party_full_name'])
                    .', ОГРНИП '.$values['party_ogrn'].', именуемый далее по тексту «Арендатор»';
                if ($representative) {
                    if ($automatic && !empty($values['party_authority'])) {
                        $values['party_intro'].=', от имени которого действует представитель '.$values['party_signer_name']
                            .' (основание полномочий — '.$values['party_authority'].')';
                    } else {
                        $values['party_intro']=!empty($values['party_signer_genitive']) && !empty($values['party_authority'])
                            ? $values['party_intro'].', в лице представителя '.$values['party_signer_genitive'].', действующего на основании '.$values['party_authority']
                            : '';
                    }
                }
            } elseif ($partyType==='company' && ($signerClause=self::companySignerClause($values))!==null) {
                $values['party_intro']=$values['party_full_name'].', именуемое далее по тексту «Арендатор», '.$signerClause;
            } elseif ($automatic && $partyType==='company' && !empty($values['party_signer_title']) &&
                !empty($values['party_signer_name']) && !empty($values['party_authority'])) {
                $values['party_intro']=$values['party_full_name'].', именуемое далее по тексту «Арендатор», от имени которого действует '
                    .$values['party_signer_title'].' '.$values['party_signer_name'].' (основание полномочий — '.$values['party_authority'].')';
            }
            $values['party_act_intro']=$partyType==='person'
                ? $values['party_full_name'].', далее по тексту «Арендатор»'
                : ($values['party_intro']??'');
        }
        if (in_array('party_act_signature',$fields,true)) {
            $values['party_act_signature']=match($partyType) {
                'entrepreneur'=>$representative?$values['party_signer_name']:self::entrepreneurName($values['party_full_name']),
                'person'=>$values['party_full_name'],
                default=>$values['party_signer_short']??$values['party_signer_name']??'',
            };
        }
        if (in_array('party_signature_name',$fields,true)) {
            $values['party_signature_name']=$partyType==='entrepreneur'
                ? ($representative?$values['party_signer_name']:self::entrepreneurName($values['party_full_name']))
                : ($partyType==='person'?$values['party_full_name']:($values['party_signer_name']??''));
        }
        if (in_array('office_form_director',$fields,true)) {
            $values['office_form_director']=$partyType==='company' && self::directorTitleGenitive($values['party_signer_title']??'')!==null
                ? (($values['party_signer_short']??$values['party_signer_name']??'') ?: '______________')
                : '______________';
        }
        $values['party_signature_title']=$partyType==='company'?($values['party_signer_title']??''):($representative?'Представитель':'');
        $values['party_kpp_line']=empty($values['party_kpp'])?'':'КПП '.$values['party_kpp'];
        $values['party_registration_line']=empty($values['party_ogrn'])?'':($partyType==='entrepreneur'?'ОГРНИП ':'ОГРН ').$values['party_ogrn'];
        return $values;
    }

    public static function inputs(array $fields,array $values,string $partyType='',bool $automatic=false): array
    {
        $result=[];$values=self::complete($values,[], $fields,$partyType,$automatic);
        $introInputs=$automatic?['party_signer_title','party_signer_name','party_authority']:['party_signer_title_genitive','party_signer_genitive','party_authority'];
        if ($partyType==='entrepreneur') $introInputs=self::hasEntrepreneurRepresentative($values,$partyType)
            ? ($automatic?['party_ogrn','party_authority']:['party_ogrn','party_signer_genitive','party_authority'])
            : ['party_ogrn'];
        foreach($fields as $field) {
            if ($field==='office_plan' || in_array($field,OriginalDocuments::optionalFields($partyType),true)) continue;
            if(isset($values[$field])&&trim($values[$field])!=='')continue;
            $keys=match($field) {
                'party_requisites'=>['party_address','party_inn','party_bank_line','party_correspondent','party_bik'],
                'party_intro','party_act_intro'=>$introInputs,
                'party_act_signature'=>['party_signer_short'],
                'party_signature_name'=>['party_signer_name'],
                'party_signature_title'=>['party_signer_title'],
                'party_kpp_line'=>['party_kpp'],
                'party_registration_line'=>['party_ogrn'],
                default=>[$field],
            };
            foreach($keys as $key) {
                if(isset($values[$key])&&trim($values[$key])!=='')continue;
                $input=match($key){'date','date_words'=>'contract_document_date','act_date_words'=>'act_date','handover_deadline_words'=>'handover_deadline',
                    'ownership_date_words'=>'ownership_date','service_date_words'=>'service_date','service_gross_words','service_vat'=>'service_gross',default=>$key};
                $type=in_array($input,['contract_document_date','act_date','handover_deadline','ownership_date','service_date'],true)?'date':(in_array($input,['passes_count','parking_passes_count'],true)?'number':'text');
                $label=match($input){'contract_document_date'=>'Дата договора','act_date'=>'Дата акта','handover_deadline'=>'Крайний срок приёма помещения','ownership_date'=>'Дата записи ЕГРН','service_date'=>'Дата договора услуг','service_gross'=>'Услуги в месяц с НДС, ₽',default=>OriginalDocuments::label($input)};
                $result[$input]=compact('type','label');
            }
        }
        return $result;
    }
}
