<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevTestUpd
{
    public static function build(array $record): array
    {
        $day = new \DateTimeImmutable($record['date']);
        $name = 'ON_NSCHFDOPPR_2BM-9900007196-990001001-202611240000000000001'
            .'_2BM-990000710203-202611240000000000002_'.$day->format('Ymd')
            .'_'.$record['id'].'_0_0_0_0_0_00';
        $template = file_get_contents(__DIR__.'/fixtures/yakovlev-test-upd.xml.template');
        if ($template === false) throw new \RuntimeException('Учебный шаблон УПД недоступен.');
        $bytes = mb_convert_encoding(strtr($template,[
            '{{filename}}'=>$name, '{{date}}'=>$day->format('d.m.Y'),
            '{{number}}'=>$record['number'], '{{basis}}'=>$record['basis_number'],
            '{{buyer}}'=>htmlspecialchars(YakovlevTestRun::PARTY['name'],ENT_XML1,'UTF-8'),
            '{{inn}}'=>YakovlevTestRun::PARTY['inn'], '{{kpp}}'=>YakovlevTestRun::PARTY['kpp'],
            '{{net}}'=>$record['net'], '{{vat}}'=>$record['vat'], '{{gross}}'=>$record['gross'],
        ]),'Windows-1251','UTF-8');
        $xml = simplexml_load_string($bytes,\SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $document = $xml->Документ ?? null;
        $invoice = $document->СвСчФакт ?? null;
        $buyer = $invoice->СвПокуп->ИдСв->СвЮЛУч ?? null;
        $totals = $document->ТаблСчФакт->ВсегоОпл ?? null;
        $basis = $document->СвПродПер->СвПер->ОснПер ?? null;
        if (!$xml || (string)$xml['ИдФайл'] !== $name || (string)$document['Функция'] !== 'СЧФДОП'
            || (string)$invoice['НомерДок'] !== $record['number'] || (string)$invoice['ДатаДок'] !== $day->format('d.m.Y')
            || (string)$buyer['ИННЮЛ'] !== YakovlevTestRun::PARTY['inn']
            || (string)$buyer['КПП'] !== YakovlevTestRun::PARTY['kpp']
            || (string)$basis['РеквНомерДок'] !== $record['basis_number']
            || (string)$totals['СтТовБезНДСВсего'] !== $record['net']
            || (string)$totals['СтТовУчНалВсего'] !== $record['gross']
            || (string)$totals->СумНалВсего->СумНал !== $record['vat']) {
            throw new \RuntimeException('Учебный XML не соответствует реквизитам УПД.');
        }
        return ['name'=>$name.'.xml','xml'=>$bytes];
    }
}
