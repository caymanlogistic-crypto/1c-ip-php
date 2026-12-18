<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\Support;

/** 1C realizations linked to an invoice, with issued sales invoices on their exact basis. */
final class OnecClosingDocuments
{
    private const SALE_TYPE='StandardODATA.Document_РеализацияТоваровУслуг';
    private array $sales=[];
    private array $issued=[];

    public function __construct(private ?array $source,private ?string $invoiceAsOf)
    {
        foreach ($source['sales']??[] as $sale) {
            if (self::posted($sale)) $this->sales[$sale['СчетНаОплатуПокупателю_Key']??''][]=$sale;
        }
        foreach ($source['issued_invoices']??[] as $invoice) {
            if (!self::posted($invoice) || ($invoice['Выставлен']??null)!==true
                || ($invoice['ВидСчетаФактуры']??null)!=='НаРеализацию') continue;
            $refs=[];
            foreach ([$invoice,...($invoice['ДокументыОснования']??[])] as $basis) {
                if (($basis['ДокументОснование_Type']??null)===self::SALE_TYPE && !empty($basis['ДокументОснование'])) {
                    $refs[$basis['ДокументОснование']]=true;
                }
            }
            foreach (array_keys($refs) as $ref) $this->issued[$ref][]=$invoice;
        }
    }

    private static function posted(array $record): bool
    {
        return ($record['Posted']??null)===true && ($record['DeletionMark']??null)===false;
    }

    private static function sameParty(array $a,array $b): bool
    {
        foreach (['Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','ВалютаДокумента_Key'] as $field) {
            if (empty($a[$field]) || ($b[$field]??null)!==$a[$field]) return false;
        }
        return true;
    }

    private static function money(mixed $value): ?string
    {
        $amount=Support::money($value);
        return $amount!==null && bccomp($amount,bcadd($amount,'0',2),8)===0 ? bcadd($amount,'0',2) : null;
    }

    private static function document(array $record): array
    {
        return ['reference'=>$record['Ref_Key'],'number'=>$record['Number'],'date'=>Support::day($record['Date']),
            'amount'=>self::money($record['СуммаДокумента']??null)];
    }

    public function forInvoice(array $invoice): array
    {
        $reference=$invoice['reference'];
        $record=$invoice['record'];
        $sales=$this->sales[$reference]??[];
        $realizations=$invoices=[];
        $salesAmount='0.00';
        $covered=0;
        $consistent=true;
        foreach ($sales as $sale) {
            $realization=self::document($sale);
            $realizations[]=$realization;
            if ($realization['amount']===null || !self::sameParty($record,$sale)) $consistent=false;
            else $salesAmount=bcadd($salesAmount,$realization['amount'],2);
            $matches=$this->issued[$sale['Ref_Key']]??[];
            foreach ($matches as $issued) {
                $detail=self::document($issued)+['vat'=>self::money($issued['СуммаНДСДокумента']??null)];
                $invoices[$detail['reference']]=$detail;
                if (!self::sameParty($sale,$issued) || $detail['amount']===null || $realization['amount']===null
                    || bccomp($detail['amount'],$realization['amount'],2)!==0) $consistent=false;
            }
            if (count($matches)===1) $covered++;
            elseif (count($matches)>1) $consistent=false;
        }
        $complete=$this->source && $this->invoiceAsOf && $this->source['last_date']>=$this->invoiceAsOf
            && $invoice['document_date']>=$this->source['first_date'];
        $status=match (true) {
            !$complete || !$consistent=>'unknown',
            !$sales=>'not_found',
            bccomp($salesAmount,$invoice['amount'],2)!==0=>'unknown',
            !$invoices=>'realization_only',
            $covered===count($sales) && count($invoices)===count($sales)=>'confirmed',
            default=>'unknown',
        };
        return ['status'=>$status,'realizations'=>$realizations,'issued_invoices'=>array_values($invoices)];
    }

    public static function summary(array $rows,bool $complete): array
    {
        $counts=array_fill_keys(['confirmed_count','realization_only_count','not_found_count','unknown_count'],0);
        $sales=$invoices=[];
        foreach ($rows as $row) {
            $closing=$row['closing_documents'];
            $counts[$closing['status'].'_count']++;
            foreach ($closing['realizations'] as $sale) $sales[$sale['reference']]=true;
            foreach ($closing['issued_invoices'] as $issued) $invoices[$issued['reference']]=true;
        }
        $totals=$counts+['realizations_count'=>count($sales),'issued_invoices_count'=>count($invoices)];
        return $complete?$totals:array_fill_keys(array_keys($totals),null);
    }
}
