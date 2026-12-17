<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB,PagePolicy,View};
use PDO;
use RuntimeException;

final class ClosingWord
{
    public const URL='/rental/closing-word';
    private const HASHES=[
        'apartment-return'=>'0e1ec4f8be78dc93f507f392111eb204d99ba4dcf7a8899e35773d6f0f889112',
        'apartment-termination'=>'d798366e073183d2cf336857d3258349db264f4efd16ce0885958e1adc02a599',
        'apartment-termination-penalty'=>'4310b4cf6029107d45add32b17bae75863253f7a632b5d1fba9b8e461769a2cf',
        'office-return'=>'c8a85ee02979b8b387bb0f3bad7c6c8ee8534006224f7f5d9319634eda285754',
        'office-termination-recontract'=>'88528cb24db230d13d1cb99a364d53aac845f48b0bd6604b113e1e5603a24cef',
        'office-termination-penalty'=>'ba6d66d7779bd9b16a181d2ef84dab2424d2b25c78a411e8fd599b1ba8021e26',
        'office-termination'=>'f6c306938f2f0f5e4153fab1432ea0ef7a5630edde9e58b51e6c144d4fe5c267',
    ];
    private const LABELS=[
        'return'=>'Скачать проект акта возврата',
        'termination'=>'Скачать проект соглашения',
        'termination-penalty'=>'Соглашение со штрафом',
        'termination-recontract'=>'Соглашение при перезаключении',
    ];
    private const BLANK='____________________';
    private const APARTMENT_OPTION='apartment-option';

    private static function allowed(array $contract): bool
    {
        $user=Auth::user();
        return FinalReview::ready($contract) && $user
            && in_array($user['role'],['manager','lawyer','admin'],true)
            && PagePolicy::level('rental.reconciliation',$user)>=1
            && (Auth::can('rental.write') || Auth::can('rental.approve.legal'));
    }

    private static function subjectKind(PDO $db,array $contract,array $objects): ?string
    {
        if (!$objects) return null;
        $partyType=DirectoryDetails::read($db,'parties',(int)$contract['party_id'])['party_type'] ?? '';
        if (ApartmentLease::applies($contract,array_column($objects,'type'))) {
            return $partyType==='person'?'apartment':null;
        }
        $first=null;
        foreach ($objects as $object) {
            $type=$object['type'];
            if (!preg_match('/^(?:офис|апартамент)/iu',$type)) return null;
            $kind=preg_match('/^апартамент/iu',$type)?'apartment':'office';
            if ($first!==null && $kind!==$first) return null;
            $first=$kind;
        }
        if ($first==='apartment') return null;
        if ($partyType==='person' && ApartmentLease::form($contract)===null
            && count($objects)===count(Occupancy::objects($db,(int)$contract['id']))) {
            return self::APARTMENT_OPTION;
        }
        return in_array($partyType,['','company','entrepreneur'],true)?'office':null;
    }

    public static function links(array $contract,bool $return): string
    {
        if (!self::allowed($contract)) return '';
        $db=DB::pdo();
        $objects=PremisesActs::subjects($db,(int)$contract['id']);
        $subject=self::subjectKind($db,$contract,$objects);
        $chooseApartment=$subject===self::APARTMENT_OPTION;
        if ($subject===null || ($chooseApartment && $return)) return '';
        $intro=$chooseApartment ? RentalUI::alert('Проекты для аренды апартаментов',
            'Используйте эти формы, если в исходном договоре указана аренда апартаментов.') : '';
        if ($chooseApartment) $subject='apartment';
        $buttons='';
        foreach (self::LABELS as $variant=>$label) {
            if (($variant==='return')!==$return || !isset(self::HASHES[$subject.'-'.$variant])) continue;
            $parameters=['id'=>$contract['id'],'kind'=>$variant];
            if ($chooseApartment) $parameters['form']='apartment';
            $href=self::URL.'?'.http_build_query($parameters);
            $buttons.='<a class="btn btn-secondary" href="'.View::e($href).'" download>'.View::e($label).'</a>';
        }
        return $buttons===''?'':$intro.'<div class="demo-row">'.$buttons.'</div>';
    }

    public static function download(): never
    {
        $contract=Access::contract((int)($_GET['id'] ?? 0));
        if (!self::allowed($contract)) throw new RuntimeException('Проекты финальной сверки недоступны.',403);
        $variant=(string)($_GET['kind'] ?? '');
        $target=tempnam(sys_get_temp_dir(),'closing-word-');
        if ($target===false) throw new RuntimeException('Не удалось подготовить проект Word.',503);
        try {
            self::build(DB::pdo(),$contract,$variant,$target,($_GET['form'] ?? '')==='apartment');
            header('Content-Type: '.DocxTemplate::MIME);
            header('Content-Disposition: attachment; filename="closing-'.$variant.'.docx"');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($target);
        } finally {
            unlink($target);
        }
        exit;
    }

    public static function build(PDO $db,array $contract,string $variant,string $target,bool $chooseApartment=false): void
    {
        $id=(int)$contract['id'];
        $objects=PremisesActs::subjects($db,$id);
        $subject=self::subjectKind($db,$contract,$objects);
        $choiceMatches=$chooseApartment===($subject===self::APARTMENT_OPTION);
        if ($chooseApartment && $variant!=='return') $subject='apartment';
        $kind=$subject.'-'.$variant;
        if (!$choiceMatches || $subject===null || !isset(self::HASHES[$kind])) {
            throw new RuntimeException('Для этого договора нет такого проекта Word.',422);
        }
        $source=__DIR__.'/templates/'.$kind.'.docx';
        if (!is_file($source) || !hash_equals(self::HASHES[$kind],hash_file('sha256',$source))) {
            throw new RuntimeException('Исходник проекта Word изменился.',409);
        }
        $party=Service::get($db,'parties',(int)$contract['party_id']);
        $details=DirectoryDetails::read($db,'parties',(int)$party['id']);
        $org=$db->query('SELECT * FROM organization WHERE id=1')->fetch();
        $bank=$db->query('SELECT * FROM organization_bank_accounts WHERE organization_id=1 AND is_primary=1 ORDER BY id LIMIT 1')->fetch() ?: [];
        $name=DirectoryRules::partyDocumentName($party,$details);
        $signer=$details['signer'] ?? '';
        $position=$details['signer_position'] ?? '';
        $basis=$details['signer_basis'] ?? '';
        $intro=$name.', именуемый далее «Арендатор»';
        if (($details['party_type'] ?? '')==='company') {
            $signerClause=$variant==='return' ? null : WordGenerationData::companySignerClause([
                'party_signer_title'=>$position,
                'party_signer_name'=>$signer,
                'party_signer_genitive'=>$details['signer_genitive'] ?? '',
                'party_authority'=>$basis,
            ]);
            $intro=$name.', именуемое далее «Арендатор», '.($signerClause ?? (
                'от имени которого действует '.(trim($position.' '.$signer) ?: self::BLANK).' на основании '.($basis ?: self::BLANK)
            ));
        }
        $data=FinalSettlement::read($db,$id);
        $objectRows=[];
        if ($variant==='return') {
            $query=$db->prepare('SELECT floor,area FROM rental_objects WHERE id=?');
            foreach ($objects as $object) {
                $query->execute([$object['id']]);
                $asset=$query->fetch();
                $objectRows[]='— помещение № '.$object['name'].', этаж '.($asset['floor'] ?? self::BLANK)
                    .', площадь '.($asset['area']===null?self::BLANK:DirectoryUi::area((string)$asset['area'])).' м²';
            }
        }
        $orgName=$org['name'];
        $values=[
            'contract_number'=>$contract['number'],
            'contract_date'=>self::date($contract['document_date']),
            'project_date'=>self::date($variant==='return' ? ($contract['return_confirmed'] ?? null) : null),
            'finish_date'=>self::date($contract['finish_date'] ?? null),
            'last_payable_day'=>self::date($data['timeline']['last_payable_day'] ?? null),
            'organization_name'=>$orgName,
            'organization_full_name'=>preg_replace('/^ИП\s+/u','Индивидуальный предприниматель ',$orgName),
            'organization_signer'=>self::initials(preg_replace('/^(?:ИП|Индивидуальный предприниматель)\s+/u','',$orgName)),
            'organization_ogrnip'=>$org['ogrnip'] ?? '',
            'organization_inn'=>$org['inn'] ?? '',
            'organization_address'=>($org['postal_address'] ?? '') ?: $org['address'],
            'account'=>$bank['account'] ?? self::BLANK,
            'bank'=>$bank['bank'] ?? self::BLANK,
            'correspondent'=>$bank['correspondent_account'] ?? self::BLANK,
            'bik'=>$bank['bik'] ?? self::BLANK,
            'party_full_name'=>$name,
            'party_intro'=>$intro,
            'party_signature'=>self::initials($signer ?: (($details['party_type'] ?? '')==='person' ? $name : self::BLANK)),
            'party_position'=>$position,
            'subjects'=>implode("\n",$objectRows),
        ];
        if ($subject==='office' && $variant!=='return') {
            $values['party_requisites']=self::tenantRequisites($db,$party,$details);
            $values['party_position']=$position ?: self::BLANK;
        }
        if ($variant==='termination-recontract') {
            $values['replacement_contract']=self::replacementContract($db,$contract);
        }
        DocxTemplate::build($source,$values,'closing',$target,['contract_number','contract_date','party_intro']);
    }

    private static function tenantRequisites(PDO $db,array $party,array $details): string
    {
        $query=$db->prepare('SELECT * FROM party_bank_accounts WHERE party_id=? AND operational=1 ORDER BY id LIMIT 2');
        $query->execute([$party['id']]);
        $accounts=$query->fetchAll();
        $bank=count($accounts)===1?$accounts[0]:[];
        $type=$details['party_type'] ?? '';
        $address=($party['legal_address'] ?? '') ?: ($party['address'] ?? '');
        $account=$bank['account'] ?? '';
        $bankName=$bank['bank'] ?? '';
        $data=[
            'party_address'=>$address,
            'party_postal_address'=>!empty($party['postal_same_as_legal'])?$address:($party['postal_address'] ?? ''),
            'party_inn'=>$party['inn'] ?? '',
            'party_kpp'=>$type==='entrepreneur'?'':($party['kpp'] ?? ''),
            'party_ogrn'=>$type==='entrepreneur'?($details['ogrnip'] ?? ''):($details['ogrn'] ?? ''),
            'party_bank_line'=>$account.($account!=='' && $bankName!==''?' в '.$bankName:''),
            'party_correspondent'=>$bank['correspondent_account'] ?? '',
            'party_bik'=>$bank['bik'] ?? '',
        ];
        return implode("\n",WordGenerationData::partyRequisiteLines($data,$type)) ?: self::BLANK;
    }

    private static function replacementContract(PDO $db,array $contract): string
    {
        $id=(int)$contract['id'];
        $deposit=SecurityDeposit::basis($db,$id);
        $continuation=$contract['end_date']?ExpiryContinuation::link($db,$id,$contract['end_date']):[];
        $targets=array_unique(array_filter([
            ($deposit['mode'] ?? '')==='transfer'?(int)($deposit['target'] ?? 0):0,
            ($continuation['kind'] ?? '')==='contract'?(int)($continuation['id'] ?? 0):0,
        ]));
        $blank='№ __________ от __________';
        if (count($targets)!==1) return $blank;
        $target=reset($targets);
        if ($target===$id || !isset(Access::readableContractIds([$target])[$target])) return $blank;
        $new=Service::get($db,'contracts',$target);
        if ((int)$new['party_id']!==(int)$contract['party_id'] || in_array($new['status'],['cancelled','draft'],true)
            || trim($new['number'])==='' || !$new['document_date']) return $blank;
        return '№ '.$new['number'].' от '.self::date($new['document_date']);
    }

    private static function initials(string $name): string
    {
        if (!preg_match('/^(\S+)\s+(\S)\S*(?:\s+(\S)\S*)?$/u',trim($name),$parts)) return $name;
        return $parts[1].' '.$parts[2].'.'.(isset($parts[3])?$parts[3].'.':'');
    }

    private static function date(?string $date): string
    {
        return $date ? Documents::dateText($date) : self::BLANK;
    }
}
