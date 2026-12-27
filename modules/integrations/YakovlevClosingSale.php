<?php
declare(strict_types=1);

namespace Modules\Integrations;

use Modules\Rental\{InvoicePeriods, YakovlevInvoiceCoverage};
use RuntimeException;

final class YakovlevClosingSale
{
    public const WITHOUT_VAT='ДокументБезНДС';
    public const ADVANCE_METHOD='СпособЗачетаАвансов';
    public const DO_NOT_OFFSET_ADVANCES='НеЗачитывать';
    private const EMPTY_GUID='00000000-0000-0000-0000-000000000000';
    private const HEADER=['СчетУчетаРасчетовСКонтрагентом_Key','СчетУчетаРасчетовПоАвансам_Key'];
    private const ACCOUNTS=['СчетДоходов_Key','СчетРасходов_Key','Субконто','СчетУчетаНДСПоРеализации_Key'];

    public static function body(array $intent,array $basis,array $source,array $samples): array
    {
        $currency=OnecMapping::guid($source['ВалютаДокумента_Key'] ?? null);
        $body=['Ref_Key'=>$intent['sale'],'Date'=>$intent['date'].'T00:00:00','ВидОперации'=>'Услуги',
            'Организация_Key'=>OnecMapping::ORGANIZATION,'Контрагент_Key'=>$basis['party'],'ДоговорКонтрагента_Key'=>$basis['contract'],
            'ВалютаДокумента_Key'=>$currency,'СчетНаОплатуПокупателю_Key'=>$basis['ref'],
            self::WITHOUT_VAT=>false,'СуммаВключаетНДС'=>$basis['includesTax'],'СуммаДокумента'=>new OnecNumber($basis['amount']),
            'КурсВзаиморасчетов'=>new OnecNumber('1'),'КратностьВзаиморасчетов'=>new OnecNumber('1'),
            self::ADVANCE_METHOD=>!empty($intent['expense_contract']) ? self::DO_NOT_OFFSET_ADVANCES : 'Автоматически',
            'Услуги'=>[]];
        foreach ($basis['lines'] as $index=>$line) {
            $sample=$samples[$line['item']] ?? [];
            $templates=self::accountingTemplates($sample,$line['item'],$currency);
            if (count($templates)!==1) {
                throw new RuntimeException('Не подтверждены счета учёта услуги по проведённой реализации 1С. '.$line['description'],409);
            }
            $template=reset($templates);
            foreach (self::HEADER as $field) {
                $expected=$template[$field];
                if (($body[$field] ?? $expected)!==$expected) throw new RuntimeException('Строки аренды используют разные счета расчётов 1С.',409);
                $body[$field]=$expected;
            }
            $service=['LineNumber'=>(string)($index+1),'Номенклатура_Key'=>$line['item'],'Содержание'=>$line['description'],
                'СтавкаНДС'=>'НДС5','СчетНаОплатуПокупателю_Key'=>$line['invoice_ref'] ?? $basis['ref'],'Субконто_Type'=>$template['Субконто_Type'],
                'Количество'=>new OnecNumber($line['quantity']),'Цена'=>new OnecNumber($line['price']),
                'Сумма'=>new OnecNumber($basis['includesTax'] ? $line['gross'] : $line['net']),'СуммаНДС'=>new OnecNumber($line['tax'])];
            foreach (self::ACCOUNTS as $field) $service[$field]=$template[$field];
            $body['Услуги'][]=$service;
        }
        return $body;
    }

    public static function accountingTemplates(array $sale,string $item,string $currency): array
    {
        if (($sale['Posted'] ?? null)!==true || ($sale['DeletionMark'] ?? null)!==false
            || ($sale['Организация_Key'] ?? null)!==OnecMapping::ORGANIZATION || ($sale['ВалютаДокумента_Key'] ?? null)!==$currency
            || ($sale['ВидОперации'] ?? null)!=='Услуги') return [];
        $templates=[];
        foreach ($sale['Услуги'] ?? [] as $line) {
            if (($line['Номенклатура_Key'] ?? null)!==$item || ($line['СтавкаНДС'] ?? null)!=='НДС5'
                || ($line['Субконто_Type'] ?? null)!=='StandardODATA.Catalog_НоменклатурныеГруппы') continue;
            $template=['Субконто_Type'=>$line['Субконто_Type']];
            try {
                foreach (self::HEADER as $field) $template[$field]=OnecMapping::guid($sale[$field] ?? null);
                foreach (self::ACCOUNTS as $field) $template[$field]=OnecMapping::guid($line[$field] ?? null);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $templates[json_encode($template,JSON_THROW_ON_ERROR)]=$template;
        }
        return $templates;
    }

    public static function verify(array $row,array $expected,bool $variableExpense=false): bool
    {
        if (($row['DeletionMark'] ?? null)!==false || !is_bool($row['Posted'] ?? null) || empty($row['Number'])
            || !is_array($row['Услуги'] ?? null) || count($row['Услуги'])!==count($expected['Услуги'])) return false;
        foreach (['Ref_Key','Организация_Key','СчетНаОплатуПокупателю_Key','Контрагент_Key','ДоговорКонтрагента_Key',
            'ВалютаДокумента_Key','ВидОперации','СуммаВключаетНДС',self::ADVANCE_METHOD,...self::HEADER] as $field) {
            if (($row[$field] ?? null)!==$expected[$field]) return false;
        }
        if (substr($row['Date'] ?? '',0,10)!==substr($expected['Date'],0,10)
            || !self::sameNumber($row['СуммаДокумента'] ?? null,$expected['СуммаДокумента'])) return false;
        // With advance offset disabled, 1C may retain the invoice link only in the document header.
        $headerOnly=$variableExpense && $expected[self::ADVANCE_METHOD]===self::DO_NOT_OFFSET_ADVANCES
            && $expected['СчетНаОплатуПокупателю_Key']!==self::EMPTY_GUID
            && count(array_keys(array_column($row['Услуги'],'СчетНаОплатуПокупателю_Key'),self::EMPTY_GUID,true))===count($row['Услуги']);
        foreach ($expected['Услуги'] as $index=>$line) {
            $received=$row['Услуги'][$index];
            if (($received['СчетНаОплатуПокупателю_Key'] ?? null)!==$line['СчетНаОплатуПокупателю_Key']
                && (!$headerOnly || $line['СчетНаОплатуПокупателю_Key']!==$expected['СчетНаОплатуПокупателю_Key'])) return false;
            foreach (['Содержание','Номенклатура_Key','СтавкаНДС','Субконто_Type',...self::ACCOUNTS] as $field) {
                if (($received[$field] ?? null)!==$line[$field]) return false;
            }
            foreach (['Количество','Цена','Сумма','СуммаНДС'] as $field) {
                if (!self::sameNumber($received[$field] ?? null,$line[$field])) return false;
            }
        }
        return true;
    }

    public static function duplicate(array $sale,array $basis,bool $exactInvoice=false): bool
    {
        $sources=[$basis['ref']];
        if (isset($basis['rent_supplement'])) $sources[]=$basis['rent_supplement']['reference'];
        $headerLinked=in_array($sale['СчетНаОплатуПокупателю_Key'] ?? null,$sources,true);
        if ($headerLinked && ($exactInvoice || empty($sale['Услуги']))) return true;
        $items=array_column($basis['lines'],'item');
        foreach ($sale['Услуги'] ?? [] as $line) {
            $link=$line['СчетНаОплатуПокупателю_Key'] ?? $sale['СчетНаОплатуПокупателю_Key'] ?? '';
            $linked=in_array($link,$sources,true) || $headerLinked;
            if ($exactInvoice && $linked) return true;
            if (!$linked && (!in_array($line['Номенклатура_Key'] ?? null,$items,true)
                || (is_string($link) && $link!=='' && $link!==self::EMPTY_GUID))) continue;
            try {
                [$period]=YakovlevInvoiceCoverage::period(trim($line['Содержание'] ?? ''),substr($sale['Date'],0,10));
            } catch (\DomainException) {
                if ($linked) return true;
                $period=InvoicePeriods::month(substr($sale['Date'] ?? '',0,7));
            }
            if ($period===$basis['month']) return true;
        }
        return false;
    }

    private static function sameNumber(mixed $actual,OnecNumber $expected): bool
    {
        $actual=Support::money($actual);
        return $actual!==null && bccomp($actual,$expected->decimal,8)===0;
    }
}
