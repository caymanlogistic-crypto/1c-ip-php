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
    private const SHA256 = '3747e4af47dd138813876f6afee842945bf32e3266571c0014df6a62c8ea659e';
    private const RENEWAL_SHA256 = '307056df7c3479ea0f9e04fc01a3cc22a8c0607df5c4280b4eb5c8ad782ac10f';

    public const FIELDS = [
        'base_date_words', 'base_number', 'date_words', 'effective_date_words', 'number', 'object_number',
        'organization_account', 'organization_address', 'organization_bank', 'organization_bik',
        'organization_correspondent', 'organization_full_name', 'organization_inn', 'organization_name',
        'organization_ogrnip', 'organization_signer_short', 'party_address', 'party_full_name',
        'party_intro', 'party_signer_short', 'rent_net', 'rent_net_kopecks', 'rent_net_words', 'rent_vat',
        'vat_rate', 'vat_reference',
    ];

    private const RENEWAL_FIELDS = [
        'base_date', 'base_number', 'date_words', 'effective_date_words', 'indexation_percent', 'number',
        'organization_full_name', 'organization_name', 'organization_signer_short', 'party_full_name',
        'party_signer_caption', 'party_signer_position', 'party_signer_short', 'renewal_end', 'renewal_start',
        'rent_net', 'rent_net_kopecks', 'rent_net_words', 'rent_vat', 'vat_rate', 'vat_reference',
    ];

    public static function fields(string $kind): ?array
    {
        return match ($kind) {
            self::KIND => self::FIELDS,
            self::RENEWAL_KIND => self::RENEWAL_FIELDS,
            default => null,
        };
    }

    public static function prepare(PDO $db,array $document,array $contract,array $terms,array $party,array $organization): ?array
    {
        if ($document['kind'] !== 'renewal' || !$contract['end_date'] || $document['end_date'] < $contract['end_date']
            || count($terms) !== 1 || !empty($terms[0]['billing_part'])
            || !in_array($terms[0]['type'] ?? '',TemplateAssets::PARKING_TYPES,true)) {
            return null;
        }
        $percent=AddendumIndexation::selection([], $document)['percent'];
        if ($percent===null) return null;
        $extendsLease=$document['end_date'] > $contract['end_date'];
        $kind=$extendsLease ? self::RENEWAL_KIND : self::KIND;
        $hash=$extendsLease ? self::RENEWAL_SHA256 : self::SHA256;
        $vat=rtrim(rtrim(bcadd((string)($organization['vat'] ?? '0'),'0',4),'0'),'.');
        $vatReference=match ($vat) {
            '5','7'=>'п. 8 ст. 164 НК РФ',
            '22'=>'п. 3 ст. 164 НК РФ',
            default=>null,
        };
        if ($vatReference === null) return null;
        $details=DirectoryDetails::read($db,'parties',(int)$party['id']);
        $partyName=DirectoryRules::partyDocumentName($party,$details);
        $payment=LeasePaymentTerms::facts($db,(int)$contract['id']);
        if (isset($payment['exception']) && ($payment['decision']['decision'] ?? '') !== 'self') return null;
        $type=$details['party_type'] ?? '';
        if ($extendsLease && $type==='') {
            throw new RuntimeException('Укажите тип арендатора в карточке контрагента перед формированием ДС.',422);
        }
        if ($type!=='company') return null;

        $baseDate=$document['base_date'] ?? $contract['document_date'];
        if (!$baseDate || !$document['document_date'] || !$document['effective_date']) {
            throw new RuntimeException('Укажите дату исходного договора, дату ДС и начало новых условий.',422);
        }
        $signer=$details['signer'] ?? '';
        $title=$details['signer_position'] ?? '';
        $basis=$details['signer_basis'] ?? '';
        if ($signer === '' || $title === '' || $basis === '') {
            throw new RuntimeException('Заполните подписанта, должность и основание полномочий в карточке арендатора.',422);
        }

        $rent=WordGenerationData::moneyFields($terms[0]['amount'],$vat,'rent');
        $name=(string)$organization['name'];
        $fullName=preg_replace('/^ИП\s+/u','Индивидуальный предприниматель ',$name);
        $organizationSigner=preg_replace('/^(?:ИП|Индивидуальный предприниматель)\s+/u','',$name);
        $values=[
            'number'=>$document['number'],
            'date_words'=>WordGenerationData::dateWords($document['document_date']),
            'base_number'=>$contract['number'],
            'effective_date_words'=>WordGenerationData::dateWords($document['effective_date']),
            'organization_full_name'=>$fullName,
            'organization_name'=>$name,
            'organization_signer_short'=>self::shortName($organizationSigner),
            'party_full_name'=>$partyName,
            'party_signer_short'=>self::shortName($signer),
            'rent_net'=>explode(',',Documents::amountText($rent['rent_net']))[0],
            'vat_rate'=>$vat,
            'vat_reference'=>$vatReference,
        ]+$rent;
        if ($extendsLease) {
            $renewalStart=(new DateTimeImmutable($contract['end_date']))->modify('+1 day')->format('Y-m-d');
            $authority=in_array(mb_strtolower(trim($basis)),['устав','устава'],true) ? 'Устава' : 'документа «'.$basis.'»';
            $values+=[
                'base_date'=>Documents::dateText($baseDate),
                'renewal_start'=>Documents::dateText(max($renewalStart,$terms[0]['start_date'] ?? $document['start_date'])),
                'renewal_end'=>Documents::dateText($terms[0]['end_date'] ?? $document['end_date']),
                'indexation_percent'=>self::percentLabel($percent),
                'party_signer_caption'=>$title.' '.$signer.', действующий на основании '.$authority,
                'party_signer_position'=>$title,
            ];
        } else {
            $bank=$db->query('SELECT * FROM organization_bank_accounts WHERE organization_id=1 AND is_primary=1 ORDER BY id LIMIT 1')
                ->fetch() ?: [];
            $values+=[
                'base_date_words'=>WordGenerationData::dateWords($baseDate),
                'object_number'=>preg_replace('/^(?:машино-?место\s+)?№?\s*/ui','',$terms[0]['name']),
                'organization_address'=>($organization['postal_address'] ?? '') ?: $organization['address'],
                'organization_ogrnip'=>$organization['ogrnip'] ?? '',
                'organization_inn'=>$organization['inn'],
                'organization_account'=>$bank['account'] ?? '',
                'organization_bank'=>$bank['bank'] ?? '',
                'organization_correspondent'=>$bank['correspondent_account'] ?? '',
                'organization_bik'=>$bank['bik'] ?? '',
                'party_intro'=>$partyName.', именуемое далее по тексту «Арендатор», от имени которого действует '
                    .$title.' '.$signer.' (основание полномочий — '.$basis.')',
                'party_address'=>$party['address'],
            ];
        }
        if (in_array('',array_map(static fn($field): string => trim((string)$field),$values),true)) {
            throw new RuntimeException($extendsLease ? 'Заполните реквизиты арендатора и арендодателя.'
                : 'Заполните реквизиты арендатора, арендодателя и его основной банковский счёт.',422);
        }
        $path=__DIR__.'/templates/'.$kind.'.docx';
        if (!is_file($path) || !hash_equals($hash,hash_file('sha256',$path))) {
            throw new RuntimeException('Исходный шаблон ДС по парковке изменился.',409);
        }
        return [
            'kind'=>$kind,
            'template'=>['id'=>0,'version'=>1,'asset'=>['path'=>$path,'sha256'=>$hash]],
            'values'=>$values,
        ];
    }

    private static function percentLabel(string $percent): string
    {
        if (str_contains($percent,'.')) return str_replace('.',',',$percent);
        $words=(new \NumberFormatter('ru_RU',\NumberFormatter::SPELLOUT))->format((int)$percent);
        return $words===false ? $percent : $percent.' ('.$words.')';
    }

    private static function shortName(string $name): string
    {
        if (!preg_match('/^(\S+)\s+(\S)\S*(?:\s+(\S)\S*)?$/u',trim($name),$parts)) return $name;
        return $parts[1].' '.$parts[2].'.'.(isset($parts[3])?$parts[3].'.':'');
    }
}
