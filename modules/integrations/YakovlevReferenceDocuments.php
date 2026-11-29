<?php
declare(strict_types=1);

namespace Modules\Integrations;

use Modules\Rental\{Documents,InvoiceDocument};

final class YakovlevReferenceDocuments
{
    public static function upd(array $run): array
    {
        $record = $run['records']['upd'];
        $record['number'] = InvoiceDocument::number($record['number']);
        $render = YakovlevTestUpd::build($record);
        $document = new \DOMDocument();
        if (!$document->loadXML($render['xml'],LIBXML_NONET)) {
            throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_XML');
        }
        $xpath = new \DOMXPath($document);
        $title = $document->documentElement->firstElementChild;
        $title->setAttribute('ПоФактХЖ','Документ об отгрузке товаров (выполнении работ), передаче имущественных прав (документ об оказании услуг)');
        $xpath->query('./Подписант',$title)->item(0)->setAttribute('Должн','Индивидуальный предприниматель');
        $seller = $xpath->query('./СвСчФакт/СвПрод/ИдСв/СвИП',$title)->item(0);
        $seller->setAttribute('ОГРНИП','326990000000010');
        $seller->setAttribute('ДатаОГРНИП','01.01.2026');
        $invoice = $xpath->query('/Файл/Документ/СвСчФакт')->item(0);
        $buyer = $xpath->query('./СвПокуп',$invoice)->item(0);
        $basis = $xpath->query('/Файл/Документ/СвПродПер/СвПер/ОснПер')->item(0);
        $table = $xpath->query('/Файл/Документ/ТаблСчФакт')->item(0);
        $total = $xpath->query('./ВсегоОпл',$table)->item(0);
        $sample = $xpath->query('./СведТов',$table)->item(0);

        $confirmation = $document->createElement('ДокПодтвОтгрНом');
        $confirmation->setAttribute('РеквНаимДок','Универсальный передаточный документ');
        $confirmation->setAttribute('РеквНомерДок',$record['number']);
        $confirmation->setAttribute('РеквДатаДок',$invoice->getAttribute('ДатаДок'));
        $invoice->insertBefore($confirmation,$buyer);
        $basis->parentNode->setAttribute('СодОпер','Товары переданы, работы сданы, услуги оказаны');
        $basis->setAttribute('РеквНаимДок','Договор');
        $basis->setAttribute('РеквНомерДок',$run['reference']['contract_number']);
        $basis->setAttribute('РеквДатаДок',self::date($run['reference']['contract_date']));
        foreach ($run['records']['invoice']['lines'] as $i=>$line) {
            $element = $sample->cloneNode(true);
            foreach ([
                'НомСтр'=>(string)($i+1),'НаимТов'=>$line['description'],'ОКЕИ_Тов'=>$line['unit'],
                'НаимЕдИзм'=>self::unit($line['unit']),'КолТов'=>bcadd($line['quantity'],'0.005',2),
                'ЦенаТов'=>$line['price'],'СтТовБезНДС'=>$line['net'],'НалСт'=>'5%',
                'СтТовУчНал'=>bcadd($line['net'],$line['tax'],2),
            ] as $key=>$value) $element->setAttribute($key,$value);
            $xpath->query('./СумНал/СумНал',$element)->item(0)->textContent = $line['tax'];
            $table->insertBefore($element,$total);
        }
        $table->removeChild($sample);
        $render['xml'] = $document->saveXML();
        return $render;
    }

    /** Offline comparison print based on the confirmed demo invoice, with synthetic payment details. */
    public static function pdf(array $run): string
    {
        $bill = $run['records']['invoice'];
        $escape = Support::e(...);
        $title = 'Счет на оплату № '.InvoiceDocument::number($bill['number']).' от '.self::date($bill['date']);
        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><style>'
            .'@page{margin:15mm 17mm}body{font-family:"DejaVu Sans";font-size:7.7pt;line-height:1.16;color:#111}'
            .'h1{font-size:14pt;border-bottom:1.5px solid #111;padding-bottom:3px;margin:10px 0}'
            .'p{margin:4px 0}table{width:100%;border-collapse:collapse;margin:5px 0}'
            .'tr{page-break-inside:avoid}td,th{border:1px solid #333;padding:2px 3px;vertical-align:top}'
            .'th{text-align:left}.notice{text-align:center;font-size:7pt;margin:0 0 9px}'
            .'.parties{font-size:9pt;margin-bottom:10px}.parties td{border:0;padding:3px 0}.parties td:first-child{width:20%}'
            .'.lines th,.lines td{padding:1.6px 2px;line-height:1.12}.lines th{white-space:nowrap}'
            .'.number{text-align:right;white-space:nowrap}.totals{text-align:right;font-weight:bold}'
            .'.signature{margin-top:10px;border-top:1.5px solid #111;padding-top:5px}'
            .'</style></head><body><p class="notice">Тестовые реквизиты. Счет для проверки печатной формы.<br>Оплата по этому счету не предусмотрена.</p>'
            .'<table><tr><td colspan="2" rowspan="2">Тестовый банк<br><br>Банк получателя</td><td>БИК</td><td>000000000</td></tr>'
            .'<tr><td>Сч. №</td><td>00000000000000000000</td></tr>'
            .'<tr><td>ИНН 990000710203</td><td>КПП</td><td rowspan="2">Сч. №</td><td rowspan="2">00000000000000000000</td></tr>'
            .'<tr><td colspan="2">ИП Тестов Иван Иванович<br><br>Получатель</td></tr></table>'
            .'<h1>'.$escape($title).'</h1>'
            .'<table class="parties"><tr><td>Поставщик:</td><td><strong>ИП Тестов Иван Иванович, ИНН 990000710203</strong><br>'
            .'Учебный адрес поставщика</td></tr><tr><td>Покупатель:</td><td><strong>'.$escape(YakovlevTestRun::PARTY['name']).', ИНН '
            .YakovlevTestRun::PARTY['inn'].', КПП '.YakovlevTestRun::PARTY['kpp'].'</strong><br>Учебный адрес покупателя</td></tr></table>'
            .'<table class="lines"><colgroup><col style="width:5%"><col style="width:11%"><col style="width:43%">'
            .'<col style="width:8%"><col style="width:6%"><col style="width:11%"><col style="width:16%"></colgroup>'
            .'<thead><tr><th>№</th><th>Артикул</th><th>Товары (работы, услуги)</th>'
            .'<th>Кол-во</th><th>Ед.</th><th>Цена</th><th>Сумма</th></tr></thead><tbody>';
        foreach ($bill['lines'] as $i=>$line) {
            $quantity = str_replace('.',',',rtrim(rtrim($line['quantity'],'0'),'.'));
            $html .= '<tr><td>'.($i+1).'</td><td></td><td>'.$escape($line['description'])
                .'</td><td class="number">'.$quantity.'</td><td>'.$escape(self::unit($line['unit']))
                .'</td><td class="number">'.RegistryView::money($line['price'])
                .'</td><td class="number">'.RegistryView::money($line['net']).'</td></tr>';
        }
        $html .= '</tbody></table><p class="totals">Итого: '.RegistryView::money($bill['net'])
            .'<br>Сумма НДС: '.RegistryView::money($bill['vat'])
            .'<br>Всего к оплате: '.RegistryView::money($bill['gross']).'</p>'
            .'<p>Всего наименований '.count($bill['lines']).', на сумму '.RegistryView::money($bill['gross']).' руб.</p>'
            .'<p><strong>'.$escape(InvoiceDocument::words($bill['gross'])).'</strong></p>'
            .'<p class="signature">Руководитель ____________________________</p></body></html>';
        return Documents::renderPdf($html);
    }

    private static function unit(string $code): string
    {
        return ['055'=>'м2','113'=>'м3','245'=>'кВт.ч','0000'=>'Гкал','362'=>'мес','796'=>'шт'][$code];
    }

    private static function date(string $value): string
    {
        return (new \DateTimeImmutable($value))->format('d.m.Y');
    }
}
