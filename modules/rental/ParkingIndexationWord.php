<?php
declare(strict_types=1);

namespace Modules\Rental;

use DateTimeImmutable;
use PDO;
use RuntimeException;

final class ParkingIndexationWord
{
    public const KIND = 'parking-indexation-addendum';
    public const RENEWAL_KIND = 'parking-renewal-indexation-addendum';
    public const EXTENSION_KIND = 'parking-renewal-addendum';

    private const HASHES = [
        self::KIND => 'bf8455ed014637d009195b3e522b5defd91bd883223808cf175bc8ceb854a9c8',
        self::RENEWAL_KIND => '868c1e5bb3fcc982d02f9b1b640ac74c591caf9c6d85448c85eac7320d57a43f',
        self::EXTENSION_KIND => '2ffc493be5f9bbcef55c01db928623d864c29b87982de7ff3f1739272d4528c2',
    ];

    private const COMMON_FIELDS = [
        'base_date', 'base_number', 'date_words', 'number', 'organization_full_name', 'organization_name',
        'organization_signer_short', 'party_full_name', 'party_intro', 'party_signer_position', 'party_signer_short',
    ];
    private const BANK_FIELDS = [
        'organization_account', 'organization_address', 'organization_bank', 'organization_bik',
        'organization_correspondent', 'organization_inn', 'organization_ogrnip',
    ];

    public static function fields(string $kind): ?array
    {
        return match ($kind) {
            self::KIND => [...self::COMMON_FIELDS, ...self::BANK_FIELDS, 'effective_date_words', 'rent_rows', 'vat_rate'],
            self::RENEWAL_KIND => [...self::COMMON_FIELDS, 'effective_date_words', 'renewal_end', 'renewal_start',
                'rent_rows', 'rent_total', 'vat_rate', 'vat_reference'],
            self::EXTENSION_KIND => [...self::COMMON_FIELDS, ...self::BANK_FIELDS, 'renewal_end', 'renewal_start'],
            default => null,
        };
    }

    public static function prepare(PDO $db,array $document,array $contract,array $terms,array $party,array $organization): ?array
    {
        if ($document['kind']!=='renewal' || !$contract['end_date'] || $document['end_date']<$contract['end_date'] || !$terms) {
            return null;
        }
        foreach ($terms as $term) {
            if (!empty($term['billing_part']) || !in_array($term['type'] ?? '',TemplateAssets::PARKING_TYPES,true)
                || ($term['start_date'] ?? $document['start_date'])!==$document['start_date']
                || ($term['end_date'] ?? $document['end_date'])!==$document['end_date']) {
                return null;
            }
        }
        $choice=AddendumIndexation::selection([],$document);
        if ($choice['scope']==='change') return null;
        $extendsLease=$document['end_date']>$contract['end_date'];
        $rateChange=$choice['percent']!==null?'higher':AddendumIndexation::rateChange($db,$document,$contract,$terms);
        $kind=match ($rateChange) {
            'higher'=>$extendsLease?self::RENEWAL_KIND:self::KIND,
            'same'=>$extendsLease?self::EXTENSION_KIND:null,
            default=>null,
        };
        if ($kind===null) return null;

        $details=DirectoryDetails::read($db,'parties',(int)$party['id']);
        $type=$details['party_type'] ?? '';
        if ($extendsLease && $type==='') {
            throw new RuntimeException('Укажите тип арендатора в карточке контрагента перед формированием ДС.',422);
        }
        $personRenewal=$type==='person' && $kind===self::EXTENSION_KIND;
        if ($type!=='company' && !$personRenewal) return null;
        $payment=LeasePaymentTerms::facts($db,(int)$contract['id']);
        if ($kind!==self::EXTENSION_KIND && isset($payment['exception']) && ($payment['decision']['decision'] ?? '')!=='self') {
            return null;
        }

        $baseDate=$document['base_date'] ?? $contract['document_date'];
        if (!$baseDate || !$document['document_date'] || !$document['effective_date']) {
            throw new RuntimeException('Укажите дату исходного договора, дату ДС и начало новых условий.',422);
        }
        $signer=$details['signer'] ?? '';
        $title=$details['signer_position'] ?? '';
        $basis=$details['signer_basis'] ?? '';
        if (!$personRenewal && ($signer==='' || $title==='' || $basis==='')) {
            throw new RuntimeException('Заполните подписанта, должность и основание полномочий в карточке арендатора.',422);
        }
        $authority=in_array(mb_strtolower(trim($basis)),['устав','устава'],true) ? 'Устава' : 'документа «'.$basis.'»';
        $name=(string)$organization['name'];
        $partyName=DirectoryRules::partyDocumentName($party,$details);
        $values=[
            'number'=>$document['number'],
            'date_words'=>WordGenerationData::dateWords($document['document_date']),
            'base_number'=>$contract['number'],
            'base_date'=>Documents::dateText($baseDate),
            'organization_full_name'=>preg_replace('/^ИП\s+/u','Индивидуальный предприниматель ',$name),
            'organization_name'=>$name,
            'organization_signer_short'=>self::shortName(preg_replace('/^(?:ИП|Индивидуальный предприниматель)\s+/u','',$name)),
            'party_full_name'=>$partyName,
            'party_intro'=>$partyName.($personRenewal ? ' (далее — «Арендатор»)'
                : ', именуемое далее по тексту «Арендатор», от имени которого действует '.$title.' '.$signer.' на основании '.$authority),
            'party_signer_position'=>$personRenewal?'Арендатор':$title,
            'party_signer_short'=>self::shortName($personRenewal?$partyName:$signer),
        ];
        if ($extendsLease) {
            $renewalStart=(new DateTimeImmutable($contract['end_date']))->modify('+1 day')->format('Y-m-d');
            $values+=[
                'renewal_start'=>Documents::dateText(max($renewalStart,$document['start_date'])),
                'renewal_end'=>Documents::dateText($document['end_date']),
            ];
        }
        if ($kind!==self::RENEWAL_KIND) {
            $bank=$db->query('SELECT * FROM organization_bank_accounts WHERE organization_id=1 AND is_primary=1 ORDER BY id LIMIT 1')
                ->fetch() ?: [];
            $values+=[
                'organization_address'=>($organization['postal_address'] ?? '') ?: $organization['address'],
                'organization_ogrnip'=>$organization['ogrnip'] ?? '',
                'organization_inn'=>$organization['inn'],
                'organization_account'=>$bank['account'] ?? '',
                'organization_bank'=>$bank['bank'] ?? '',
                'organization_correspondent'=>$bank['correspondent_account'] ?? '',
                'organization_bik'=>$bank['bik'] ?? '',
            ];
        }
        if ($kind!==self::EXTENSION_KIND) {
            $vat=rtrim(rtrim(bcadd((string)($organization['vat'] ?? '0'),'0',4),'0'),'.');
            $reference=match ($vat) {
                '5','7'=>'п. 8 ст. 164 НК РФ',
                '22'=>'п. 3 ст. 164 НК РФ',
                default=>null,
            };
            if ($reference===null) return null;
            $net='0.00';
            $tax='0.00';
            $rows=[];
            foreach ($terms as $term) {
                $rent=WordGenerationData::moneyFields($term['amount'],$vat,'rent');
                $object=preg_replace('/^(?:машино-?место\s+)?№?\s*/ui','',$term['name']);
                $rows[]='- за машино-место № '.$object.' – '.self::rentText($rent,$vat,$reference).';';
                $rowNet=$rent['rent_net'].'.'.$rent['rent_net_kopecks'];
                $net=bcadd($net,$rowNet,2);
                $tax=bcadd($tax,bcsub($term['amount'],$rowNet,2),2);
            }
            $values+=[
                'effective_date_words'=>WordGenerationData::dateWords($document['effective_date']),
                'rent_rows'=>implode("\n",$rows),
                'vat_rate'=>$vat,
                'vat_reference'=>$reference,
            ];
            if ($kind===self::RENEWAL_KIND) {
                // The total follows the displayed per-place splits, including any rounding cents.
                [$rubles,$kopecks]=explode('.',$net);
                $words=(new \NumberFormatter('ru_RU',\NumberFormatter::SPELLOUT))->format((int)$rubles);
                if ($words===false) throw new RuntimeException('Не удалось представить сумму прописью.');
                $values['rent_total']=self::rentText([
                    'rent_net'=>$rubles,'rent_net_words'=>$words,'rent_net_kopecks'=>$kopecks,
                    'rent_vat'=>Documents::amountText($tax),
                ],$vat,$reference);
            }
        }
        if (in_array('',array_map(static fn($field): string => trim((string)$field),$values),true)) {
            throw new RuntimeException('Заполните реквизиты арендатора, арендодателя и его основной банковский счёт, если он указан в форме ДС.',422);
        }
        if ($kind===self::EXTENSION_KIND) {
            $values['party_person_requisites']=$personRenewal
                ? self::personRequisites($db,(int)$party['id'],$details['passport'] ?? '') : '';
        }
        $hash=self::HASHES[$kind];
        $path=__DIR__.'/templates/'.$kind.'.docx';
        if (!is_file($path) || !hash_equals($hash,hash_file('sha256',$path))) {
            throw new RuntimeException('Исходный шаблон ДС по парковке изменился.',409);
        }
        return [
            'kind'=>$kind,
            'template'=>['id'=>0,'version'=>1,'asset'=>['path'=>$path,'sha256'=>$hash]],
            'values'=>$values,
            'phrases'=>$personRenewal?['м.п.'=>'']:[],
        ];
    }

    private static function personRequisites(PDO $db,int $partyId,string $passport): string
    {
        $query=$db->prepare('SELECT bank,account,bik,correspondent_account FROM party_bank_accounts
            WHERE party_id=? AND operational=1 ORDER BY id LIMIT 1');
        $query->execute([$partyId]);
        $bank=$query->fetch() ?: [];
        $lines=[];
        if (trim($passport)!=='') {
            $lines[]=preg_match('/^паспорт\b/iu',trim($passport)) ? trim($passport) : 'Паспорт: '.trim($passport);
        }
        foreach (['account'=>'Р/с','bank'=>'Банк','correspondent_account'=>'К/с','bik'=>'БИК'] as $field=>$label) {
            $value=trim((string)($bank[$field] ?? ''));
            if ($value!=='') $lines[]=$label.': '.$value;
        }
        return implode("\n",$lines);
    }

    private static function rentText(array $rent,string $vat,string $reference): string
    {
        return explode(',',Documents::amountText($rent['rent_net']))[0].' ('.$rent['rent_net_words'].') руб. '
            .$rent['rent_net_kopecks'].' коп., кроме того НДС по ставке '.$vat.'% в размере '.$rent['rent_vat'].' руб. ('.$reference.')';
    }

    private static function shortName(string $name): string
    {
        if (!preg_match('/^(\S+)\s+(\S)\S*(?:\s+(\S)\S*)?$/u',trim($name),$parts)) return $name;
        return $parts[1].' '.$parts[2].'.'.(isset($parts[3])?$parts[3].'.':'');
    }
}
