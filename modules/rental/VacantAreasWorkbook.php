<?php
declare(strict_types=1);
namespace Modules\Rental;

use DateTimeImmutable;
use RuntimeException;
use ZipArchive;

/** Print-ready snapshot of the filtered "Свободные площади" registry. */
final class VacantAreasWorkbook
{
    private const SHEET = 'Свободные площади';
    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    public static function build(array $items, string $today): string
    {
        // Older training cards use this explicit prefix and can still be active in the registry.
        $items = array_values(array_filter($items, static fn(array $item): bool =>
            !str_starts_with(mb_strtoupper(ltrim($item['object']['name'])), 'УЧЕБНЫЙ ')));
        $lastRow = max(6, 5 + count($items));
        $parts = [
            '[Content_Types].xml' => self::XML
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                .'</Types>',
            '_rels/.rels' => self::XML.'<Relationships xmlns="'.self::PACKAGE.'">'
                .'<Relationship Id="rId1" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => self::XML.'<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::REL.'">'
                .'<sheets><sheet name="'.self::SHEET.'" sheetId="1" r:id="rId1"/></sheets><definedNames>'
                .'<definedName name="_xlnm.Print_Area" localSheetId="0">\''.self::SHEET.'\'!$A$1:$E$'.$lastRow.'</definedName>'
                .'<definedName name="_xlnm.Print_Titles" localSheetId="0">\''.self::SHEET.'\'!$1:$5</definedName>'
                .'</definedNames></workbook>',
            'xl/_rels/workbook.xml.rels' => self::XML.'<Relationships xmlns="'.self::PACKAGE.'">'
                .'<Relationship Id="rId1" Type="'.self::REL.'/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="'.self::REL.'/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => self::styles(),
            'xl/worksheets/sheet1.xml' => self::worksheet($items, $today, $lastRow),
        ];

        $tempPath = tempnam(sys_get_temp_dir(), 'vacant-areas-');
        if ($tempPath === false) {
            throw new RuntimeException('Не удалось подготовить файл Excel.');
        }
        try {
            $archive = new ZipArchive();
            if ($archive->open($tempPath, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Не удалось подготовить файл Excel.');
            }
            foreach ($parts as $name => $xml) {
                if (!$archive->addFromString($name, $xml)) {
                    $archive->close();
                    throw new RuntimeException('Не удалось записать файл Excel.');
                }
            }
            if (!$archive->close()) {
                throw new RuntimeException('Не удалось записать файл Excel.');
            }
            return file_get_contents($tempPath) ?: throw new RuntimeException('Не удалось прочитать файл Excel.');
        } finally {
            unlink($tempPath);
        }
    }

    private static function worksheet(array $items, string $today, int $lastRow): string
    {
        $counts = array_count_values(array_column(array_column($items, 'object'), 'type'));
        $summary = 'Офисы — '.($counts['Офис'] ?? 0).'    ·    Машино-места — '.($counts['Машиноместо'] ?? 0)
            .'    ·    Всего — '.count($items);
        $xml = self::XML.'<worksheet xmlns="'.self::MAIN.'">'
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension ref="A1:E'.$lastRow.'"/>'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
            .'<pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="19"/><cols>';
        foreach ([19, 20, 9, 15, 16] as $index => $width) {
            $column = $index + 1;
            $xml .= '<col min="'.$column.'" max="'.$column.'" width="'.$width.'" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>'
            .'<row r="1" ht="30" customHeight="1">'.self::textCell('A1', self::SHEET, 1).'</row>'
            .'<row r="2" ht="19" customHeight="1">'.self::textCell('A2', 'ИП Яковлев А. А.  ·  На '.(new DateTimeImmutable($today))->format('d.m.Y'), 2).'</row>'
            .'<row r="3" ht="24" customHeight="1">'.self::textCell('A3', $summary, 3).'</row>'
            .'<row r="4" ht="8" customHeight="1"/>'
            .'<row r="5" ht="24" customHeight="1">';
        foreach (array_combine(range('A', 'E'), ['Объект', 'Тип объекта', 'Этаж', 'Площадь, м²', 'Простой, дней']) as $column => $value) {
            $xml .= self::textCell($column.'5', $value, 4);
        }
        $xml .= '</row>';

        if ($items === []) {
            $xml .= '<row r="6">'.self::textCell('A6', 'Свободных объектов по выбранным фильтрам нет.', 2).'</row>';
        }
        foreach ($items as $index => $item) {
            $row = $index + 6;
            $object = $item['object'];
            $style = $index % 2 === 0 ? 5 : 6;
            $numericStyle = $style + 2;
            $name = (string) $object['name'];
            $type = $object['type'] === 'Машиноместо' ? 'Машино-место' : $object['type'];
            $height = max(19, (int) ceil(mb_strlen($name) / 17) * 15 + 4);
            $xml .= '<row r="'.$row.'" ht="'.$height.'" customHeight="1">'
                .self::textCell('A'.$row, $name, $style)
                .self::textCell('B'.$row, $type, $style)
                .self::textCell('C'.$row, (string) ($object['floor'] ?? '—'), $style)
                .self::numberCell('D'.$row, $object['area'], $numericStyle)
                .self::numberCell('E'.$row, $item['facts']['days'], $style).'</row>';
        }

        $xml .= '</sheetData>';
        if ($items !== []) {
            $xml .= '<autoFilter ref="A5:E'.$lastRow.'"/>';
        }
        $xml .= '<mergeCells count="'.($items === [] ? 4 : 3).'">'
            .'<mergeCell ref="A1:E1"/><mergeCell ref="A2:E2"/><mergeCell ref="A3:E3"/>';
        if ($items === []) {
            $xml .= '<mergeCell ref="A6:E6"/>';
        }
        return $xml.'</mergeCells><printOptions horizontalCentered="1"/>'
            .'<pageMargins left="0.35" right="0.35" top="0.45" bottom="0.48" header="0.2" footer="0.22"/>'
            .'<pageSetup paperSize="9" orientation="portrait" fitToWidth="1" fitToHeight="0"/>'
            .'<headerFooter><oddFooter>&amp;RСтраница &amp;P из &amp;N</oddFooter></headerFooter></worksheet>';
    }

    private static function textCell(string $ref, string $text, int $style): string
    {
        $safe = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
        return '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'
            .htmlspecialchars($safe, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
    }

    private static function numberCell(string $ref, int|string|null $value, int $style): string
    {
        if ($value === null) {
            return self::textCell($ref, '—', $style);
        }
        if (!preg_match('/^\d+(?:\.\d+)?$/D', (string) $value)) {
            throw new RuntimeException('Число в отчёте о свободных площадях имеет неверный формат.');
        }
        return '<c r="'.$ref.'" s="'.$style.'"><v>'.$value.'</v></c>';
    }

    private static function styles(): string
    {
        return self::XML.<<<'XML'
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00##"/></numFmts>
  <fonts count="5">
    <font><sz val="11"/><color rgb="FF24211D"/><name val="Calibri"/></font>
    <font><b/><sz val="19"/><color rgb="FF7C4718"/><name val="Calibri"/></font>
    <font><sz val="10"/><color rgb="FF534A3E"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FF7C4718"/><name val="Calibri"/></font>
    <font><b/><sz val="10"/><color rgb="FF24211D"/><name val="Calibri"/></font>
  </fonts>
  <fills count="5">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF0EBE1"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFE3DED4"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF7F5EF"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border><left/><right/><top/><bottom style="hair"><color rgb="FFD7D0C3"/></bottom><diagonal/></border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="9">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>
    <xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1" indent="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1" indent="1"/></xf>
    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" indent="1"/></xf>
    <xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" indent="1"/></xf>
  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;
    }
}
