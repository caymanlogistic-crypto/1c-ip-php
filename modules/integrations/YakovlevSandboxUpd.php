<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevSandboxUpd
{
    public const WITHOUT_VAT='СчетФактураБезНДС';
    private const SALE_TYPE = 'StandardODATA.Document_РеализацияТоваровУслуг';

    public static function body(array $sale,array $totals,string $key,?bool $withoutVat=null): array
    {
        $id = OnecMapping::guid($sale['Ref_Key']);
        $date = substr($sale['Date'],0,10).'T00:00:00';
        $number = \Modules\Rental\InvoiceDocument::number($sale['Number']);
        $basis = ['ДокументОснование'=>$id,'ДокументОснование_Type'=>self::SALE_TYPE];
        $result = [
            'Ref_Key'=>$key,'Date'=>$sale['Date'],'ВидСчетаФактуры'=>'НаРеализацию',
            'КодВидаОперации'=>'01','Выставлен'=>true,'ДатаВыставления'=>$date,'КодСпособаВыставления'=>1,
            'СуммаДокумента'=>new OnecNumber($totals['gross']),'СуммаНДСДокумента'=>new OnecNumber($totals['vat']),
            'СтавкаНДС'=>'БезНДС',
            'ДокументыОснования'=>[['LineNumber'=>'1']+$basis],
            'ДокументыОбОтгрузке'=>[['LineNumber'=>'1','НаименованиеДокумента'=>'Акт',
                'НомерДокумента'=>$number,'ДатаДокумента'=>$date,'НомераСтрок'=>'']],
        ] + $basis;
        if ($withoutVat!==null) $result[self::WITHOUT_VAT]=$withoutVat;
        foreach (['Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','ВалютаДокумента_Key'] as $field) {
            $result[$field] = OnecMapping::guid($sale[$field]??null);
        }
        return $result;
    }

    public static function verified(array $run,array $issued): bool
    {
        $sale = $run['records']['sale']??null;
        if (!$sale || ($issued['Организация_Key']??null)!==OnecMapping::ORGANIZATION
            || (isset($run['reference']['rent']) && substr($issued['Date']??'',0,10)!==($sale['date']??null))
            || ($issued['DeletionMark']??false)!==false
            || ($issued['Контрагент_Key']??null)!==($run['records']['party']['id']??null)
            || ($issued['ДоговорКонтрагента_Key']??null)!==($run['contract']['id']??null)
            || ($issued['ВидСчетаФактуры']??null)!=='НаРеализацию'
            || trim($issued['Number']??'')==='' || !is_bool($issued['Posted']??null)
            || bccomp((string)($issued['СуммаДокумента']??'0'),$sale['gross'],2)!==0
            || bccomp((string)($issued['СуммаНДСДокумента']??'0'),$sale['vat'],2)!==0) {
            return false;
        }
        return is_string($sale['id'] ?? null) && self::hasSaleBasis($issued,$sale['id']);
    }

    public static function hasSaleBasis(array $issued,string $saleId): bool
    {
        foreach ([$issued,...($issued['ДокументыОснования']??[])] as $basis) {
            if (($basis['ДокументОснование']??null)===$saleId
                && ($basis['ДокументОснование_Type']??null)===self::SALE_TYPE) return true;
        }
        return false;
    }
}
