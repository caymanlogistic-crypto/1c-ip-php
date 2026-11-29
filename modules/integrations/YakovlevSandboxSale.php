<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevSandboxSale
{
    public const MATCH = [
        'Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key',
        'СчетНаОплатуПокупателю_Key','Комментарий',
    ];

    public static function build(array $invoice,array $sample,string $item,string $id,string $today,bool $rental=false): array
    {
        $lines = $invoice['Товары']??[];
        $samples = $rental ? ($sample['Услуги']??[]) : array_values(array_filter($sample['Услуги']??[],
            static fn(array $row): bool=>($row['Номенклатура_Key']??null)===$item));
        if (!$lines || (!$rental && (count($lines)!==1 || ($lines[0]['Номенклатура']??null)!==$item))
            || ($invoice['Организация_Key']??null)!==OnecMapping::ORGANIZATION
            || ($invoice['СуммаВключаетНДС']??null)=== $rental
            || !is_bool($invoice['СуммаВключаетНДС']??null)
            || ($sample['Организация_Key']??null)!==$invoice['Организация_Key']
            || ($sample['ВалютаДокумента_Key']??null)!==($invoice['ВалютаДокумента_Key']??null)
            || ($sample['ВидОперации']??null)!=='Услуги' || ($sample['Posted']??null)!==true
            || ($sample['DeletionMark']??null)!==false || count($samples)!==1
            || ($samples[0]['Субконто_Type']??null)!=='StandardODATA.Catalog_НоменклатурныеГруппы') {
            throw new \RuntimeException('ONEC_SANDBOX_SALE_ACCOUNTING_TEMPLATE');
        }
        $body = [
            'Ref_Key'=>OnecMapping::guid($id),
            'Date'=>$today.'T00:00:00',
            'ВидОперации'=>'Услуги',
            'СчетНаОплатуПокупателю_Key'=>OnecMapping::guid($invoice['Ref_Key']),
            'Комментарий'=>$invoice['Комментарий'],
            'СуммаВключаетНДС'=>!$rental,
            'СуммаДокумента'=>new OnecNumber((string)$invoice['СуммаДокумента']),
            'КурсВзаиморасчетов'=>new OnecNumber('1'),
            'КратностьВзаиморасчетов'=>new OnecNumber('1'),
            'СпособЗачетаАвансов'=>'Автоматически',
        ];
        foreach (['Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','ВалютаДокумента_Key'] as $field) {
            $body[$field] = OnecMapping::guid($invoice[$field]??null);
        }
        foreach (['СчетУчетаРасчетовСКонтрагентом_Key','СчетУчетаРасчетовПоАвансам_Key'] as $field) {
            $body[$field] = OnecMapping::guid($sample[$field]??null);
        }
        $body['Услуги'] = [];
        foreach ($lines as $index=>$line) {
            if (($line['СтавкаНДС']??null)!==($rental?'НДС5':'НДС22')) {
                throw new \RuntimeException('ONEC_SANDBOX_SALE_ACCOUNTING_TEMPLATE');
            }
            $service = [
                'LineNumber'=>(string)($index+1),'Номенклатура_Key'=>OnecMapping::guid($line['Номенклатура']),
                'Содержание'=>$line['Содержание'],'СтавкаНДС'=>$line['СтавкаНДС'],
                'СчетНаОплатуПокупателю_Key'=>$invoice['Ref_Key'],'Субконто_Type'=>$samples[0]['Субконто_Type'],
            ];
            foreach (['СчетДоходов_Key','СчетРасходов_Key','Субконто','СчетУчетаНДСПоРеализации_Key'] as $field) {
                $service[$field] = OnecMapping::guid($samples[0][$field]??null);
            }
            foreach (['Количество','Цена','Сумма','СуммаНДС'] as $field) {
                $service[$field] = new OnecNumber((string)$line[$field]);
            }
            $body['Услуги'][] = $service;
        }
        return $body;
    }

    public static function verified(array $run,array $row,string $item): bool
    {
        $line = $row['Услуги'][0]??[];
        $invoice = $run['records']['invoice']??[];
        $matchesLines = isset($run['reference'])
            ? ($row['СуммаВключаетНДС']??null)===false && YakovlevRentalExample::lines($row['Услуги']??[])
                ===array_map(static fn(array $line): array=>array_diff_key($line,['unit'=>true]),$invoice['lines']??[])
            : count($row['Услуги']??[])===1 && ($line['Номенклатура_Key']??null)===$item
                && ($line['СтавкаНДС']??null)==='НДС22'
                && bccomp((string)($line['Сумма']??'0'),$invoice['gross']??'0',2)===0
                && bccomp((string)($line['СуммаНДС']??'0'),$invoice['vat']??'0',2)===0;
        return trim($row['Number']??'')!=='' && is_bool($row['Posted']??null)
            && (!isset($run['reference']['rent']) || substr($row['Date']??'',0,10)===(new \DateTimeImmutable($run['reference']['rent']['period']))->format('Y-m-t'))
            && ($row['DeletionMark']??null)===false && ($row['ВидОперации']??null)==='Услуги'
            && ($row['Организация_Key']??null)===OnecMapping::ORGANIZATION
            && ($row['СчетНаОплатуПокупателю_Key']??null)===($invoice['id']??null)
            && ($row['Контрагент_Key']??null)===($run['records']['party']['id']??null)
            && ($row['ДоговорКонтрагента_Key']??null)===($run['contract']['id']??null)
            && ($row['Комментарий']??null)==='Тест ERP '.$run['id']
            && $matchesLines
            && bccomp((string)($row['СуммаДокумента']??'0'),$invoice['gross']??'0',2)===0;
    }
}
