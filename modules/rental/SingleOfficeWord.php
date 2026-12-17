<?php
declare(strict_types=1);

namespace Modules\Rental;

/** Wording from the retained office original for a lease of one room. */
final class SingleOfficeWord
{
    public const LAYOUT_VERSION=5;
    private const SUBJECT='{{office_subject_name}} по приведённому ниже перечню в Здании, расположенном по адресу: 119192, г. Москва, ул. Мосфильмовская, дом № 74 Б. Расположение объектов аренды в Здании указано на поэтажном плане (Приложение №1). Объекты аренды принадлежат Арендодателю на праве собственности. Сведения о записях Единого государственного реестра недвижимости приведены в перечне.';

    public static function applies(?string $digest,int $rooms): bool
    {
        return $rooms===1 && $digest===OriginalDocuments::catalog()['office']['sha256'];
    }

    public static function phrases(array $values,string $partyType,?array $security): array
    {
        $floor=$values['floor'];
        $location=preg_match('/^-?[0-9]+$/D',$floor)===1 ? 'на '.$floor.'-м этаже' : 'на этаже '.$floor;
        $byPlan=($values['office_number_by_plan'] ?? '')==='1';
        $identifier=$byPlan
            ? 'входящее в состав нежилого помещения с кадастровым номером '.$values['cadastre_numbers'].'. '
            : 'номер помещения по документам здания '.$values['building_room_numbers'].', кадастровый номер '.$values['cadastre_numbers'].'. ';
        $ownership=$byPlan?'Нежилое помещение с указанным кадастровым номером':'Помещение';
        $phrases=[
            self::SUBJECT=>'Помещение — нежилое помещение в Здании, расположенном по адресу: 119192, г. Москва, ул. Мосфильмовская, дом № 74 Б, пом. '
                .$values['room_numbers'].' (внутренний номер помещения, присвоенный Арендодателем), общей площадью '
                .str_replace('.',',',$values['area']).' квадратных метров, расположенное '.$location.', '
                .$identifier
                .'Расположение Помещения в Здании указано на поэтажном плане (Приложение №1). '.$ownership.' принадлежит Арендодателю на праве собственности, '
                .'о чем в Едином государственном реестре недвижимости сделана запись № '.$values['ownership_record'].' от '.$values['ownership_date_words'].'.',
            'Перечень объектов аренды'=>null,
            '{{office_subjects}}'=>null,
            '4.2. Общая постоянная арендная плата по настоящему Договору составляет'=>'4.2. Постоянная арендная плата за Помещение составляет',
            ' Всего в месяц с НДС — {{total}}'=>'',
            'Месячная арендная плата по объектам'=>null,
            '{{rent_object_rates}}'=>null,
        ];
        if ($partyType==='company' && ($intro=self::companyIntro($values))!==null) {
            $phrases['{{party_intro}}']=$intro;
        }
        if (($security['multiple']??null)===1) {
            $clause=WordSecurityTerms::legacyClause('office');
            $phrases[$clause]=str_replace('{{vat}}',$values['vat'],$clause);
        }
        return $phrases;
    }

    private static function companyIntro(array $values): ?string
    {
        $title=$values['party_signer_title_genitive']??WordGenerationData::directorTitleGenitive($values['party_signer_title']??'');
        $name=trim($values['party_signer_name']??'');
        $authority=trim($values['party_authority']??'');
        if (!$title || ($name==='' && empty($values['party_signer_genitive']))
            || !in_array(mb_strtolower($authority),['устав','устава'],true)) return null;
        $signer=$values['party_signer_genitive']??'('.$name.')';
        $capacity=preg_match('/(?:овна|евна|ична)$/ui',$name)===1?'действующей':'действующего';
        return $values['party_full_name'].', именуемое далее по тексту «Арендатор», в лице '.$title.' '.$signer.', '.$capacity.' на основании Устава';
    }
}
