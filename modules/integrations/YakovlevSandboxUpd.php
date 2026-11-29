<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevSandboxUpd
{
    private const SALE_TYPE = 'StandardODATA.Document_РеализацияТоваровУслуг';

    public static function verified(array $run,array $issued): bool
    {
        $sale = $run['records']['sale']??null;
        if (!$sale || ($issued['Организация_Key']??null)!==OnecMapping::ORGANIZATION
            || ($issued['Контрагент_Key']??null)!==($run['records']['party']['id']??null)
            || ($issued['ДоговорКонтрагента_Key']??null)!==($run['contract']['id']??null)
            || ($issued['ВидСчетаФактуры']??null)!=='НаРеализацию'
            || trim($issued['Number']??'')==='' || !is_bool($issued['Posted']??null)
            || bccomp((string)($issued['СуммаДокумента']??'0'),$sale['gross'],2)!==0
            || bccomp((string)($issued['СуммаНДСДокумента']??'0'),$sale['vat'],2)!==0) {
            return false;
        }
        foreach ([$issued,...($issued['ДокументыОснования']??[])] as $basis) {
            if (($basis['ДокументОснование']??null)===$sale['id']
                && ($basis['ДокументОснование_Type']??null)===self::SALE_TYPE) return true;
        }
        return false;
    }
}
