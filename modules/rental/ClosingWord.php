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
        'office-termination-recontract'=>'971ab712507e86e396bb80363d179fd322b3d52cc136fd8fbd078982864c1e59',
        'office-termination-penalty'=>'0fc80cf1e9bf7ee44e312e541d99660a0c53b82ed1b6f5e4e64cfb2c7a36495c',
        'office-termination'=>'671d049a4e6cddd3418bbe46c47e95a75800ede7938f267069d9efa7eadbb253',
    ];
    private const LABELS=[
        'return'=>'Скачать проект акта возврата',
        'termination'=>'Скачать проект соглашения',
        'termination-penalty'=>'Соглашение со штрафом',
        'termination-recontract'=>'Соглашение при перезаключении',
    ];
    private const BLANK='____________________';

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
        if (ApartmentLease::applies($contract,array_column($objects,'type'))) return $partyType==='person'?'apartment':null;
        $first=null;
        foreach ($objects as $object) {
            $type=$object['type'];
            if (!preg_match('/^(?:офис|апартамент)/iu',$type)) return null;
            $kind=preg_match('/^апартамент/iu',$type)?'apartment':'office';
            if ($first!==null && $kind!==$first) return null;
            $first=$kind;
        }
        if ($first==='apartment') return null;
        return in_array($partyType,['','company','entrepreneur'],true)?'office':null;
    }

    public static function links(array $contract,bool $return): string
    {
        if (!self::allowed($contract)) return '';
        $db=DB::pdo();
        $objects=PremisesActs::subjects($db,(int)$contract['id']);
        $subject=self::subjectKind($db,$contract,$objects);
        if ($subject===null) return '';
        $links='';
        foreach (self::LABELS as $variant=>$label) {
            if (($variant==='return')!==$return || !isset(self::HASHES[$subject.'-'.$variant])) continue;
            $href=self::URL.'?'.http_build_query(['id'=>$contract['id'],'kind'=>$variant]);
            $links.='<a class="btn btn-secondary" href="'.View::e($href).'" download>'.View::e($label).'</a>';
        }
        return $links===''?'':'<div class="demo-row">'.$links.'</div>';
    }

    public static function download(): never
    {
        $contract=Access::contract((int)($_GET['id'] ?? 0));
        if (!self::allowed($contract)) throw new RuntimeException('Проекты финальной сверки недоступны.',403);
        $variant=(string)($_GET['kind'] ?? '');
        $target=tempnam(sys_get_temp_dir(),'closing-word-');
        if ($target===false) throw new RuntimeException('Не удалось подготовить проект Word.',503);
        try {
            self::build(DB::pdo(),$contract,$variant,$target);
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

    public static function build(PDO $db,array $contract,string $variant,string $target): void
    {
        $id=(int)$contract['id'];
        $objects=PremisesActs::subjects($db,$id);
        $subject=self::subjectKind($db,$contract,$objects);
        $kind=$subject.'-'.$variant;
        if ($subject===null || !isset(self::HASHES[$kind])) throw new RuntimeException('Для этого договора нет такого проекта Word.',422);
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
            'replacement_contract'=>'№ __________ от __________',
        ];
        DocxTemplate::build($source,$values,'closing',$target,['contract_number','contract_date','party_intro']);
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
