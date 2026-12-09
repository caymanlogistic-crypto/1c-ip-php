<?php
declare(strict_types=1);

namespace Modules\Rental;

use DateTimeImmutable;
use PDO;
use RuntimeException;

final class ApartmentWord
{
    public const RENEWAL='apartment-renewal-addendum';
    private const SHA256='404cafed0c125547e3d5f2574f8050e98651b29abaf4aa8ae0863ba09e2bce6f';
    public const FIELDS=[
        'base_date','base_number','date_words','number','organization_account','organization_address','organization_bank',
        'organization_bik','organization_correspondent','organization_full_name','organization_inn','organization_name',
        'organization_ogrnip','organization_signer_short','party_full_name','renewal_end','renewal_start',
    ];

    public static function contractFields(string $vat): array
    {
        $reference=match ($vat) {
            '5','7'=>'п. 8 ст. 164 НК',
            '20','22'=>'п. 3 ст. 164 НК',
            default=>throw new RuntimeException('Уточните применимую ставку НДС для договора апартаментов.',422),
        };
        // This address is part of the approved apartment handover form D02.
        return ['premises_address'=>'г. Москва, ул. Мосфильмовская, д. 74Б','vat_reference'=>$reference];
    }

    public static function renewal(PDO $db,array $document,array $contract,array $terms,array $party,array $org): ?array
    {
        if ($document['kind']!=='renewal' || !$contract['end_date'] || $document['end_date']<=$contract['end_date'] || !$terms) return null;
        if (!ApartmentLease::applies($contract,array_column($terms,'type'))) return null;
        foreach ($terms as $term) {
            if (!empty($term['billing_part']) || $term['start_date']!==$document['start_date']
                || $term['end_date']!==$document['end_date']) return null;
        }
        $details=DirectoryDetails::read($db,'parties',(int)$party['id']);
        $choice=AddendumIndexation::selection([],$document);
        if (($details['party_type'] ?? '')!=='person' || $choice['scope']!=='same' || $choice['percent']!==null
            || AddendumIndexation::rateChange($db,$document,$contract,$terms)!=='same') return null;
        $date=$document['base_date'] ?? $contract['document_date'];
        if (!$date || !$document['document_date']) throw new RuntimeException('Укажите дату договора и дату допсоглашения.',422);
        $bank=$db->query('SELECT * FROM organization_bank_accounts WHERE organization_id=1 AND is_primary=1 ORDER BY id LIMIT 1')->fetch() ?: [];
        $name=$org['name'];
        $start=(new DateTimeImmutable($contract['end_date']))->modify('+1 day')->format('Y-m-d');
        $signer=preg_replace('/^(?:ИП|Индивидуальный предприниматель)\s+/u','',$name);
        $values=[
            'number'=>$document['number'],'base_number'=>$contract['number'],'base_date'=>Documents::dateText($date),
            'date_words'=>WordGenerationData::dateWords($document['document_date']),
            'renewal_start'=>Documents::dateText(max($start,$document['start_date'])),
            'renewal_end'=>Documents::dateText($document['end_date']),
            'party_full_name'=>DirectoryRules::partyDocumentName($party,$details),
            'organization_name'=>$name,'organization_full_name'=>preg_replace('/^ИП\s+/u','Индивидуальный предприниматель ',$name),
            'organization_signer_short'=>$signer,'organization_inn'=>$org['inn'],
            'organization_ogrnip'=>$org['ogrnip'] ?? '',
            'organization_address'=>($org['postal_address'] ?? '') ?: $org['address'],
            'organization_account'=>$bank['account'] ?? '','organization_bank'=>$bank['bank'] ?? '',
            'organization_bik'=>$bank['bik'] ?? '','organization_correspondent'=>$bank['correspondent_account'] ?? '',
        ];
        $path=__DIR__.'/templates/'.self::RENEWAL.'.docx';
        if (!is_file($path) || !hash_equals(self::SHA256,hash_file('sha256',$path))) {
            throw new RuntimeException('Исходник ДС по апартаментам изменился.',409);
        }
        return ['kind'=>self::RENEWAL,'template'=>['id'=>0,'version'=>1,'asset'=>['path'=>$path,'sha256'=>self::SHA256]],'values'=>$values];
    }
}
