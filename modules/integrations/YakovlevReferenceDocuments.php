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
        $monthly = !empty($run['monthly']);
        if ($monthly) $document->documentElement->setAttribute('ВерсПрог','ERP');
        $title = $document->documentElement->firstElementChild;
        $title->setAttribute('ПоФактХЖ','Документ об отгрузке товаров (выполнении работ), передаче имущественных прав (документ об оказании услуг)');
        $xpath->query('./Подписант',$title)->item(0)->setAttribute('Должн','Индивидуальный предприниматель');
        $seller = $xpath->query('./СвСчФакт/СвПрод/ИдСв/СвИП',$title)->item(0);
        $seller->setAttribute('ОГРНИП','326990000000010');
        $seller->setAttribute('ДатаОГРНИП','01.01.2026');
        $formedAt = !empty($record['xml_details']) ? new \DateTimeImmutable($record['xml_formed_at']) : null;
        if (isset($run['reference']['rent'])) {
            $rent = $run['reference']['rent'];
            $render['name'] = self::rentParties($document,$xpath,$rent,$record,$formedAt);
        }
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
        $totalQuantity = '0.000';
        foreach ($run['records']['invoice']['lines'] as $i=>$line) {
            $element = $sample->cloneNode(true);
            $quantity = $formedAt ? $line['quantity'] : bcadd($line['quantity'],'0.005',2);
            $price = $line['price'];
            if ($monthly) {
                $quantity = self::decimal($quantity);
                $price = self::decimal($price,2);
            }
            foreach ([
                'НомСтр'=>(string)($i+1),'НаимТов'=>$line['description'],'ОКЕИ_Тов'=>$line['unit'],
                'НаимЕдИзм'=>self::unit($line['unit']),'КолТов'=>$quantity,
                'ЦенаТов'=>$price,'СтТовБезНДС'=>$line['net'],'НалСт'=>'5%',
                'СтТовУчНал'=>bcadd($line['net'],$line['tax'],2),
            ] as $key=>$value) $element->setAttribute($key,$value);
            $xpath->query('./СумНал/СумНал',$element)->item(0)->textContent = $line['tax'];
            if ($formedAt) {
                $xpath->query('./ДопСведТов',$element)->item(0)->setAttribute('КодТов',$run['reference']['lines'][$i]['code']);
                $totalQuantity = bcadd($totalQuantity,$line['quantity'],3);
            }
            $table->insertBefore($element,$total);
        }
        $table->removeChild($sample);
        if ($formedAt) $total->setAttribute('КолНеттоВс',rtrim(rtrim($totalQuantity,'0'),'.'));
        $render['xml'] = $document->saveXML();
        return $render;
    }

    /** Offline comparison print based on the confirmed demo invoice, with synthetic payment details. */
    public static function pdf(array $run): string
    {
        $bill = $run['records']['invoice'];
        $escape = Support::e(...);
        $title = 'Счет на оплату № '.InvoiceDocument::number($bill['number']).' от '.self::date($bill['date']);
        $rent = $run['reference']['rent']??null;
        $seller = $rent['seller']??['name'=>'ИП Тестов Иван Иванович','inn'=>'990000710203','address'=>'Учебный адрес поставщика',
            'bank'=>['name'=>'Тестовый банк','bik'=>'000000000','account'=>'00000000000000000000','correspondent'=>'00000000000000000000']];
        $buyer = $rent['buyer']??(YakovlevTestRun::PARTY+['address'=>'Учебный адрес покупателя']);
        $bank = $seller['bank'];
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
            .'</style></head><body><p class="notice">Сформировано в демобазе 1С. Для проверки.</p>'
            .'<table><tr><td colspan="2" rowspan="2">'.$escape($bank['name']).'<br><br>Банк получателя</td>'
            .'<td>БИК</td><td>'.$escape($bank['bik']).'</td></tr>'
            .'<tr><td>Сч. №</td><td>'.$escape($bank['correspondent']).'</td></tr>'
            .'<tr><td>ИНН '.$escape($seller['inn']).'</td><td>КПП</td><td rowspan="2">Сч. №</td>'
            .'<td rowspan="2">'.$escape($bank['account']).'</td></tr>'
            .'<tr><td colspan="2">'.$escape($seller['name']).'<br><br>Получатель</td></tr></table>'
            .'<h1>'.$escape($title).'</h1>'
            .'<table class="parties"><tr><td>Поставщик:</td><td>'.InvoiceDocument::details($seller,true)
            .'</td></tr><tr><td>Покупатель:</td><td>'.InvoiceDocument::details($buyer).'</td></tr></table>'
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

    private static function rentParties(
        \DOMDocument $document,\DOMXPath $xpath,array $rent,array $record,?\DateTimeImmutable $formedAt
    ): string
    {
        $seller = $rent['seller'];
        $buyer = $rent['buyer'];
        $name = 'ON_NSCHFDOPPR_'.$buyer['edo'].'_'.$seller['edo'].'_'
            .($formedAt??new \DateTimeImmutable($record['date']))->format('Ymd').'_'.$record['id'].'_0_0_0_0_0_00';
        $document->documentElement->setAttribute('ИдФайл',$name);
        $title = $xpath->query('/Файл/Документ')->item(0);
        $title->setAttribute('НаимЭконСубСост',$seller['name']);
        if ($formedAt) {
            $title->setAttribute('ДатаИнфПр',$formedAt->format('d.m.Y'));
            $title->setAttribute('ВремИнфПр',$formedAt->format('H.i.s'));
        }
        $prefix = '/Файл/Документ/СвСчФакт/';
        $ip = $xpath->query($prefix.'СвПрод/ИдСв/СвИП')->item(0);
        foreach (['ИННФЛ'=>'inn','ОГРНИП'=>'ogrnip','ДатаОГРНИП'=>'registration'] as $attribute=>$key) {
            $ip->setAttribute($attribute,$seller[$key]);
        }
        foreach ([$ip->firstElementChild,$xpath->query('/Файл/Документ/Подписант/ФИО')->item(0)] as $person) {
            foreach (['Фамилия'=>'surname','Имя'=>'given','Отчество'=>'patronymic'] as $attribute=>$key) {
                $person->setAttribute($attribute,$seller[$key]);
            }
        }
        $organization = $xpath->query($prefix.'СвПокуп/ИдСв/СвЮЛУч')->item(0);
        foreach (['НаимОрг'=>'name','ИННЮЛ'=>'inn','КПП'=>'kpp'] as $attribute=>$key) {
            $organization->setAttribute($attribute,$buyer[$key]);
        }
        foreach (['СвПрод'=>$seller,'СвПокуп'=>$buyer] as $element=>$party) {
            $xpath->query($prefix.$element.'/Адрес/АдрИнф')->item(0)->setAttribute('АдрТекст',$party['address']);
        }
        if ($formedAt) {
            foreach (['СвПрод'=>$seller['bank'],'СвПокуп'=>$buyer['bank'] ?? null] as $element=>$bank) {
                if ($bank===null) continue;
                $party = $xpath->query($prefix.$element)->item(0);
                $details = $party->appendChild($document->createElement('БанкРекв'));
                $details->setAttribute('НомерСчета',$bank['account']);
                $bankNode = $details->appendChild($document->createElement('СвБанк'));
                foreach (['НаимБанк'=>'name','БИК'=>'bik','КорСчет'=>'correspondent'] as $attribute=>$key) {
                    $bankNode->setAttribute($attribute,$bank[$key]);
                }
            }
            $sellerNode = $xpath->query($prefix.'СвПрод')->item(0);
            $sellerNode->setAttribute('ОКПО',$seller['okpo']);
            $contact = $sellerNode->appendChild($document->createElement('Контакт'));
            $contact->appendChild($document->createElement('Тлф'))->textContent = $seller['phone'];
        }
        return $name.'.xml';
    }

    private static function unit(string $code): string
    {
        return ['055'=>'м2','113'=>'м3','233'=>'Гкал','245'=>'кВт.ч','0000'=>'Гкал','362'=>'мес','796'=>'шт'][$code];
    }

    private static function decimal(string $value,int $minDecimals=0): string
    {
        [$whole,$fraction] = array_pad(explode('.',$value,2),2,'');
        $fraction = str_pad(rtrim($fraction,'0'),$minDecimals,'0');
        return $whole.($fraction==='' ? '' : '.'.$fraction);
    }

    public static function closingUpd(array $intent,array $doc,array $sale,array $details): string
    {
        $number=InvoiceDocument::number($doc['Number']);
        $basisNumber=InvoiceDocument::number($sale['Number']);
        if (!preg_match('/\A[0-9А-ЯA-Z-]{1,24}\z/uiD',$number) || !preg_match('/\A[0-9А-ЯA-Z-]{1,24}\z/uiD',$basisNumber)) {
            throw new \RuntimeException('1С не подтвердила номер УПД или реализации.',409);
        }
        $lines=$details['lines'];
        $metadata=$details['reference'];
        $totals=['net'=>bcsub($intent['basis']['amount'],$intent['basis']['tax'],2),
            'gross'=>$intent['basis']['amount'],'vat'=>$intent['basis']['tax']];
        $record=['id'=>$intent['upd'],'xml_details'=>true,'xml_formed_at'=>$intent['formed'],'date'=>$intent['date'],
            'number'=>$number,'basis_number'=>$basisNumber]+$totals;
        return self::upd(['monthly'=>true,'records'=>['upd'=>$record,'invoice'=>['lines'=>$lines]],'reference'=>$metadata])['xml'];
    }

    private static function date(string $value): string
    {
        return (new \DateTimeImmutable($value))->format('d.m.Y');
    }
}
