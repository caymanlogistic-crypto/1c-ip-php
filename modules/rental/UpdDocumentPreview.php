<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\View;
use Modules\Integrations\Config;
use PDO;
use RuntimeException;

/** A local review of document lines. No release, numbering or submission. */
final class UpdDocumentPreview
{
    public const VIEW='document-preview';

    public static function targets(): array
    {
        if (getenv('APP_STAND') || Config::liveAllowed() || !UpdAmountDecision::canDecide()) return [];
        $path=APP_ROOT.'/.local/upd-document-previews.json';
        if (!is_file($path) || is_link($path) || filesize($path)>4096) return [];
        $targets=json_decode(file_get_contents($path),true);
        return is_array($targets) ? $targets : [];
    }

    public static function url(string $month,array $invoice,string $filter): string
    {
        return UpdCard::route($month,(int)$invoice['id'],$filter).'&view='.self::VIEW;
    }

    public static function page(PDO $db,string $month,int $id,string $filter): string
    {
        $targets=self::targets()[$month] ?? [];
        $invoice=$targets ? (UpdRegister::invoices($db,$month,$id)[0] ?? null) : null;
        $amount=$invoice ? UpdEvidence::money($targets[$invoice['number']] ?? null) : null;
        if ($amount===null) throw new RuntimeException('Предпросмотр для этого счёта недоступен.',404);
        header('Cache-Control: no-store');

        $check=UpdOnecCheck::load($db,$month)[$id] ?? [];
        $contract=Access::contract((int)$invoice['contract_id']);
        $reduction=RentReturnAdjustment::forMonth($db,$contract,$month);
        if ($reduction) {
            $basis=self::adjusted($db,$invoice,$month,$check,$reduction);
        } else {
            $basis=UpdClosing::eligible($db,$invoice,$check,$month);
            if (isset($basis['reason'])) throw new RuntimeException($basis['reason'],409);
        }
        if ($basis['amount']!==$amount) throw new RuntimeException('Сумма изменилась. Сверьте основание предпросмотра.',409);

        $seller=$db->query('SELECT name,inn,address FROM organization WHERE id=1')->fetch();
        $q=$db->prepare('SELECT name,inn,kpp,legal_address,address FROM parties WHERE id=?');
        $q->execute([$invoice['party_id']]);
        $buyer=$q->fetch();
        if (!$seller || !$buyer) throw new RuntimeException('Реквизиты сторон недоступны.',409);
        $planned=UpdClosing::availability($month)['planned'];
        $date=$planned===null ? 'Уточняется' : Documents::dateText($planned).' (по графику)';
        $details='<div class="registry-ui-modal-grid registry-ui-modal-grid--reading">'.RentalUI::pairs([
            ['Номер УПД','Присваивается при выпуске'],
            ['Дата УПД',$date],
            ['Продавец',$seller['name']],
            ['ИНН продавца',$seller['inn']],
            ['Адрес продавца',$seller['address']]
        ]).RentalUI::pairs([
            ['Покупатель',$buyer['name']],
            ['ИНН / КПП покупателя',$buyer['inn'].' / '.$buyer['kpp']],
            ['Адрес покупателя',$buyer['legal_address'] ?: $buyer['address']],
            ['Основание','Договор № '.$invoice['contract_number'].' от '.Documents::dateText($contract['document_date'])],
            ['Счёт № '.$invoice['number'],Documents::dateText($invoice['issued'])],
            ['Период услуг',MonthlyRentReconciliationPage::monthLabel($month)],
            ['Валюта','Российский рубль, 643'],
        ]).'</div>';
        $notice='';
        if ($reduction) {
            $change=UpdInvoiceDifference::amendment($db,(int)$contract['id'],$month,$basis['amount']);
            $pending=!empty($change['pending']);
            $notice=RentalUI::alert('Расчёт по ДС № '.$reduction['number'],
                'Уменьшение по месту '.$reduction['space'].' составляет '.Controller::money($reduction['credit']).'.'
                    .($pending ? ' Фактическая дата возврата ещё требует подтверждения по акту.' : ''),
                tone:$pending ? 'warning' : 'info');
        }
        $body=RentalUI::reviewSection('Универсальный передаточный документ',$details,'Предпросмотр')
            .$notice.RentalUI::reviewSection('Аренда',self::table($basis));
        return RentalUI::reviewModal('Предпросмотр УПД · '.$invoice['party_name'],$body,'',DocumentSchedulePage::MENU_KEY,
            returnUrl:UpdCard::route($month,filter:$filter),fullWidth:true);
    }

    private static function adjusted(PDO $db,array $invoice,string $month,array $check,array $reduction): array
    {
        $bill=$check['bills'][0] ?? [];
        $amount=bcsub($reduction['original'],$reduction['credit'],2);
        if ($reduction['invoice_id']!==(int)$invoice['id'] || $reduction['invoice_number']!==$invoice['number']
            || count($check['bills'] ?? [])!==1 || ($check['calculated'] ?? null)!==$amount
            || ($bill['amount'] ?? null)!==$reduction['original']) {
            throw new RuntimeException('Сверьте расчёт по ДС с исходным счётом.',409);
        }
        $basis=UpdReleaseBasis::archive($db,$invoice,$bill,$month);
        return self::reduceLine($basis,$reduction);
    }

    public static function reduceLine(array $basis,array $reduction): array
    {
        $place=preg_quote($reduction['space'],'/');
        $matching=array_filter($basis['lines'],static fn(array $line): bool=>
            preg_match('/машино[- ]?место\s*'.$place.'(?!\d)(?![.,]\d)|парковочное место\s*'.$place.'(?!\d)(?![.,]\d)/iu',$line['description'])===1);
        $key=array_key_first($matching);
        $line=$matching[$key] ?? null;
        if (count($matching)!==1 || $line['gross']!==$reduction['monthly'] || bccomp($line['quantity'],'1',8)!==0
            || bccomp($line['net'],$reduction['net'],2)<=0 || bccomp($line['tax'],$reduction['vat'],2)<0) {
            throw new RuntimeException('Строка возвращаемого места расходится с подписанным ДС.',409);
        }
        [$period]=RentReturnAdjustment::periods($reduction);
        $line['net']=bcsub($line['net'],$reduction['net'],2);
        $line['tax']=bcsub($line['tax'],$reduction['vat'],2);
        $line['gross']=bcadd($line['net'],$line['tax'],2);
        $line['price']=$basis['includesTax'] ? $line['gross'] : $line['net'];
        $line['description']='Аренда машино-места '.$reduction['space'].' с '.Documents::dateText($period[0])
            .' по '.Documents::dateText($period[1]).' по ДС № '.$reduction['number'];
        $basis['lines'][$key]=$line;
        $basis['tax']=bcsub($basis['tax'],$reduction['vat'],2);
        $basis['amount']=bcsub($basis['amount'],$reduction['credit'],2);
        return $basis;
    }

    private static function table(array $basis): string
    {
        $rows=[];
        $net='0.00';
        foreach ($basis['lines'] as $index=>$line) {
            $net=bcadd($net,$line['net'],2);
            $price=bcdiv($line['net'],$line['quantity'],8);
            $rows[]=[(string)($index+1),View::e($line['description']),View::e(rtrim(rtrim($line['quantity'],'0'),'.')),
                Controller::money($price),Controller::money($line['net']),'5 %',Controller::money($line['tax']),
                Controller::money($line['gross'])];
        }
        $rows[]=['','<strong>Всего по УПД</strong>','','','<strong>'.Controller::money($net).'</strong>','',
            '<strong>'.Controller::money($basis['tax']).'</strong>','<strong>'.Controller::money($basis['amount']).'</strong>'];
        return Controller::table(
            ['№','Наименование услуги','Кол-во','Цена без НДС','Без НДС','Ставка НДС','Сумма НДС','С НДС'],
            $rows,['id','text','short','money','money','short','money','money'],
            columnWidths:[1=>'flex'],profile:'rental-upd-document-preview',horizontalScroll:true);
    }
}
