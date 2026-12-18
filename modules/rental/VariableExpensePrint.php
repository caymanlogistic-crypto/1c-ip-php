<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\View;
use DateTimeImmutable;
use IntlDateFormatter;
use PDO;
use RuntimeException;

final class VariableExpensePrint
{
    public static function html(PDO $db,array $invoice,?array $rounding=null,?string $rentDescription=null): string
    {
        $data=InvoiceDocument::data($db,$invoice);
        if ($data['missing']) {
            throw new RuntimeException('Для печати счёта проверьте: '.implode(', ',$data['missing']).'.',409);
        }
        if ($rentDescription!==null) {
            if (count($data['lines'])!==1) throw new RuntimeException('Состав счета аренды изменился.',409);
            $data['lines'][0]['description']=$rentDescription;
            $data['lines'][0]['quantity']='1';
            $data['lines'][0]['unit']='усл.';
            $data['lines'][0]['price']=$data['lines'][0]['net'];
        }
        $paymentTerms=$data['paymentTerms'];
        if ($paymentTerms==='' && !empty($invoice['due'])) $paymentTerms='Оплатить до '.Documents::dateText($invoice['due']).'.';
        $escape=View::e(...);
        $bank=$data['bank'];
        $seller=$data['payee'];
        $date=(new IntlDateFormatter('ru_RU',IntlDateFormatter::NONE,IntlDateFormatter::NONE,
            'Europe/Moscow',null,"dd MMMM yyyy 'г.'"))->format(new DateTimeImmutable($invoice['issued']));
        $number=$invoice['number'];
        $title='Счет на оплату № '.($number==='' ? '___' : InvoiceDocument::number($number)).' от '.$date;
        $body=<<<HTML
        <table class="bank"><colgroup><col><col><col><col></colgroup>
            <tr><td class="receiver" colspan="2" rowspan="2">{$escape($bank['bank'])}<br><small>Банк получателя</small></td>
                <td>БИК</td><td>{$escape($bank['bik'])}</td></tr>
            <tr><td>Сч. №</td><td>{$escape($bank['correspondent_account'])}</td></tr>
            <tr><td>ИНН&nbsp; {$escape($seller['inn'] ?? '')}</td><td>КПП&nbsp; {$escape($seller['kpp'] ?? '')}</td>
                <td rowspan="2">Сч. №</td><td rowspan="2">{$escape($bank['account'])}</td></tr>
            <tr><td class="receiver" colspan="2">{$escape($seller['name'])}<br><small>Получатель</small></td></tr>
        </table>
        <h1>{$escape($title)}</h1>
        HTML;
        if ($number==='') {
            $body.='<p class="preview"><strong>Предварительная сумма.</strong> Счёт ещё не создан в 1С.</p>';
            if (($rounding['allowed'] ?? true)===false) {
                $body.='<p class="preview">Сумма требует сверки. По квитанциям с НДС '
                    .self::number($rounding['expected'],2).' руб. Разница '
                    .self::number(ltrim($rounding['difference'],'-'),2).' руб.</p>';
            }
        }
        $body.='<table class="parties"><tr><td>Поставщик<br>(Исполнитель):</td><td>'.InvoiceDocument::details($seller)
            .'</td></tr><tr><td>Покупатель<br>(Заказчик):</td><td>'.InvoiceDocument::details($data['payer'])
            .'</td></tr><tr><td>Основание:</td><td>'.$escape($data['basis']).'</td></tr></table>'
            .'<table class="lines"><colgroup><col><col><col><col><col><col></colgroup>'
            .'<thead><tr><th>№</th><th>Товары (работы, услуги)</th>'
            .'<th>Кол-во</th><th>Ед.</th><th>Цена</th><th>Сумма</th></tr></thead><tbody>';
        foreach ($data['lines'] as $index=>$line) {
            $body.='<tr><td>'.($index+1).'</td><td>'.$escape($line['description'])
                .'</td><td class="amount">'.self::number($line['quantity']).'</td><td>'.$escape($line['unit'])
                .'</td><td class="amount">'.self::number($line['price'],2)
                .'</td><td class="amount">'.self::number($line['net'],2).'</td></tr>';
        }
        $body.='</tbody></table><div class="summary"><table class="totals">'
            .'<tr><th>Итого:</th><td>'.self::number($data['net'],2).'</td></tr>';
        foreach ($data['taxes'] as $rate=>$tax) {
            $body.='<tr><th>Сумма НДС '.self::number($rate).'%:</th><td>'.self::number($tax,2).'</td></tr>';
        }
        $gross=$data['gross'];
        $body.='<tr><th>'.($number==='' ? 'Предварительно к оплате' : 'Всего к оплате').':</th><td>'
            .self::number($gross,2).'</td></tr></table>'
            .'<p>Всего наименований '.count($data['lines']).', на сумму '.self::number($gross,2).' руб.</p>'
            .'<p><strong>'.$escape(InvoiceDocument::words($gross)).'</strong></p>'
            .'<p class="terms">'.$escape($paymentTerms).'</p>'
            .'<div class="signature"><strong>Предприниматель</strong><span>________________</span></div></div>';
        return '<!doctype html><html lang="ru"><head><meta charset="UTF-8"><title>'.$escape($title).'</title>'
            .'<style>'.self::CSS.'</style></head><body>'.$body.'</body></html>';
    }

    private static function number(string $value,int $minDecimals=0): string
    {
        [$whole,$fraction]=array_pad(explode('.',$value,2),2,'');
        $whole=preg_replace('/\B(?=(\d{3})+(?!\d))/u',' ',$whole);
        $fraction=str_pad(rtrim($fraction,'0'),$minDecimals,'0');
        return $whole.($fraction==='' ? '' : ','.$fraction);
    }

    private const CSS=<<<'CSS'
        @page { margin: 17mm 27mm 17mm 12mm; }
        body { font: 9pt "DejaVu Sans", sans-serif; line-height: 1.24; color: #000; }
        h1 { font-size: 13.5pt; border-bottom: 1.5pt solid; margin: 13px 0 8px; padding-bottom: 5px; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; }
        tr { page-break-inside: avoid; }
        .bank td, .lines th, .lines td { border: 0.6pt solid; padding: 2px 3px; vertical-align: top; }
        .bank td { font-size: 8.5pt; }
        .bank col:nth-child(1) { width: 30%; }
        .bank col:nth-child(2) { width: 25%; }
        .bank col:nth-child(3) { width: 8%; }
        .bank col:nth-child(4) { width: 37%; }
        .bank td.receiver small { display: block; margin-top: 8px; }
        .parties { margin: 5px 0; }
        .parties td { vertical-align: top; padding: 4px 0; }
        .parties td:first-child { width: 16%; }
        .parties td + td { font-weight: bold; }
        .preview { margin: 5px 0; font-size: 8pt; }
        .lines th { white-space: nowrap; }
        .lines td { font-size: 8pt; }
        .lines col:nth-child(1) { width: 5%; }
        .lines col:nth-child(2) { width: 51%; }
        .lines col:nth-child(3) { width: 8%; }
        .lines col:nth-child(4) { width: 7%; }
        .lines col:nth-child(5) { width: 13%; }
        .lines col:nth-child(6) { width: 16%; }
        .amount, .totals { text-align: right; white-space: nowrap; }
        .summary { page-break-inside: avoid; }
        .totals { margin: 4px 0 1px; }
        .totals th { width: 84%; text-align: right; padding-right: 1em; }
        .totals td { font-weight: bold; }
        .terms { margin-top: 9px; }
        .signature { border-top: 1.5pt solid; margin-top: 24px; padding-top: 7px; }
        .signature span { margin-left: 32%; }
        CSS;
}
