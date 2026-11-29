<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevRentalExample
{
    public static function load(string $path): array
    {
        if (!is_file($path) || is_link($path) || filesize($path)>32768) {
            throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_FILE');
        }
        $data = json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
        if (!is_array($data) || !preg_match('/\A[А-ЯA-Z0-9-]{3,24}\z/uD',$data['contract_number']??'')
            || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$data['contract_date']??'')
            || (new \DateTimeImmutable($data['contract_date']))->format('Y-m-d')!==$data['contract_date']) {
            throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_DATA');
        }
        if (isset($data['rent'])) $data['lines'] = self::fixedRent($data);
        if (!is_array($data['lines']??null) || !array_is_list($data['lines'])
            || !$data['lines'] || count($data['lines'])>20) {
            throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_DATA');
        }
        foreach ($data['lines'] as $line) {
            if (!is_array($line) || !preg_match('/\A[А-ЯA-Z0-9-]{1,18}\z/uD',$line['code']??'')
                || !isset($line['description']) || !is_string($line['description'])
                || !str_contains($line['description'],'{договор}')
                || !in_array($line['unit']??null,['055','113','245','0000','362','796'],true)
                || !preg_match('/\A\d{1,8}(?:\.\d{1,3})?\z/D',$line['quantity']??'')
                || !preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/D',$line['price']??'')) {
                throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_LINE');
            }
        }
        return $data;
    }

    private static function fixedRent(array $data): array
    {
        $rent = $data['rent'];
        $seller = $rent['seller']??[];
        $buyer = $rent['buyer']??[];
        $bank = $seller['bank']??[];
        if (!preg_match('/\A[А-Яа-яA-Za-z0-9\x{2116} .\/-]{1,48}\z/uD',$rent['office']??'')
            || !preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])-01\z/D',$rent['period']??'')
            || $data['contract_date']>$rent['period']
            || !preg_match('/\A[1-9]\d{0,7}\.\d{2}\z/D',$rent['gross']??'')
            || ($seller['inn']??null)!=='390613939405'
            || ($buyer['inn']??null)!==YakovlevTestRun::PARTY['inn']
            || ($buyer['kpp']??null)!==YakovlevTestRun::PARTY['kpp']
            || !preg_match('/\A\d{15}\z/D',$seller['ogrnip']??'')
            || !preg_match('/\A\d{2}\.\d{2}\.\d{4}\z/D',$seller['registration']??'')
            || !preg_match('/\A(?!0{9})\d{9}\z/D',$bank['bik']??'')
            || !preg_match('/\A(?!0{20})\d{20}\z/D',$bank['account']??'')
            || !preg_match('/\A(?!0{20})\d{20}\z/D',$bank['correspondent']??'')
            || !str_starts_with($seller['edo']??'','2BM-'.$seller['inn'].'-')
            || !str_starts_with($buyer['edo']??'','2BM-'.$buyer['inn'].'-'.$buyer['kpp'].'-')) {
            throw new \RuntimeException('ONEC_SANDBOX_RENT_DATA');
        }
        foreach ([$seller['name']??null,$seller['surname']??null,$seller['given']??null,$seller['patronymic']??null,
            $seller['address']??null,$buyer['name']??null,$buyer['address']??null,$bank['name']??null] as $text) {
            if (!is_string($text) || trim($text)==='' || mb_strlen($text)>255) {
                throw new \RuntimeException('ONEC_SANDBOX_RENT_DATA');
            }
        }
        if ((isset($seller['okpo']) || isset($buyer['bank'])) && !self::hasUpdDetails($rent)) {
            throw new \RuntimeException('ONEC_SANDBOX_RENT_UPD_DETAILS');
        }
        foreach ([$seller['edo'],$buyer['edo']] as $participant) {
            if (!preg_match('/\A2BM-[0-9-]{15,60}\z/D',$participant)) throw new \RuntimeException('ONEC_SANDBOX_RENT_DATA');
        }
        OnecMapping::guid($rent['invoice_header']??null);
        $net = bcadd(bcdiv($rent['gross'],'1.05',5),'0.005',2);
        if (bcadd($net,bcadd(bcmul($net,'0.05',4),'0.005',2),2)!==$rent['gross']) {
            throw new \RuntimeException('ONEC_SANDBOX_RENT_TOTAL');
        }
        return [['code'=>$rent['item_code']??null,'quantity'=>'1','price'=>$net,'unit'=>'362',
            'description'=>'Аренда офиса №'.$rent['office'].' по Договору аренды нежилых помещений {договор} за '
                .self::month($rent['period']).'.']];
    }

    public static function hasUpdDetails(array $rent): bool
    {
        $seller = $rent['seller']??[];
        $buyerBank = $rent['buyer']['bank']??[];
        return is_string($seller['okpo']??null) && preg_match('/\A\d{10}\z/D',$seller['okpo'])===1
            && is_string($seller['phone']??null) && trim($seller['phone'])!==''
            && mb_strlen($seller['phone'])<=255
            && is_string($buyerBank['name']??null) && trim($buyerBank['name'])!==''
            && mb_strlen($buyerBank['name'])<=255
            && preg_match('/\A(?!0{9})\d{9}\z/D',$buyerBank['bik']??'')===1
            && preg_match('/\A(?!0{20})\d{20}\z/D',$buyerBank['account']??'')===1
            && preg_match('/\A(?!0{20})\d{20}\z/D',$buyerBank['correspondent']??'')===1;
    }

    public static function month(string $period): string
    {
        return (new \IntlDateFormatter('ru_RU',\IntlDateFormatter::NONE,\IntlDateFormatter::NONE,
            'Europe/Moscow',pattern:"LLLL yyyy 'г'"))->format(new \DateTimeImmutable($period));
    }

    public static function rentTerms(array $rent): string
    {
        return 'Офис №'.$rent['office'].', аренда за '.self::month($rent['period']).'. '
            .RegistryView::money($rent['gross']).' ₽ в месяц, включая НДС 5%.';
    }

    public static function contractName(array $data): string
    {
        return 'Договор аренды нежилых помещений '.self::contractCaption($data);
    }

    public static function contractCaption(array $data): string
    {
        return '№'.$data['contract_number'].' от '.(new \DateTimeImmutable($data['contract_date']))->format('d.m.Y');
    }

    public static function invoiceRows(YakovlevSandbox $client,array $data): array
    {
        $items = [];
        $rows = [];
        foreach ($data['lines'] as $line) {
            $code = $line['code'];
            if (!isset($items[$code])) {
                if ($client->production) {
                    $item = $client->get('item',$client->item);
                    $found = $item && ($item['Code']??null)===$code && ($item['DeletionMark']??null)===false
                        && ($item['IsFolder']??null)===false ? [$item] : [];
                } else {
                    $found = $client->lookup('item',"Code eq '$code' and DeletionMark eq false and IsFolder eq false",
                        ['Ref_Key','DataVersion','Услуга']);
                }
                if (count($found)!==1 || ($found[0]['Услуга']??null)!==true) {
                    throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_ITEM');
                }
                $items[$code] = ['type'=>OnecMapping::REFS['item'],'key'=>OnecMapping::guid($found[0]['Ref_Key']),
                    'version'=>$found[0]['DataVersion']];
            }
            $rows[] = [
                'item'=>$items[$code], 'quantity'=>$line['quantity'], 'price'=>$line['price'],
                'description'=>str_replace('{договор}',self::contractCaption($data),$line['description']),
                'vat_code'=>'НДС5',
            ];
        }
        return $rows;
    }

    /** Values for printing and readback. OData rows stay at the original quantity precision. */
    public static function lines(array $rows,?array $units=null): array
    {
        if ($units!==null && count($rows)!==count($units)) return [];
        $out = [];
        foreach ($rows as $i=>$row) {
            $out[] = [
                'item'=>$row['Номенклатура_Key']??$row['Номенклатура']??'',
                'description'=>$row['Содержание']??'',
                'quantity'=>bcadd((string)($row['Количество']??'0'),'0',3),
                'price'=>bcadd((string)($row['Цена']??'0'),'0',2),
                'net'=>bcadd((string)($row['Сумма']??'0'),'0',2),
                'tax'=>bcadd((string)($row['СуммаНДС']??'0'),'0',2),
                'vat_code'=>$row['СтавкаНДС']??'',
            ] + ($units===null?[]:['unit'=>$units[$i]]);
        }
        return $out;
    }

    public static function totals(array $lines): array
    {
        $net = '0.00';
        $vat = '0.00';
        foreach ($lines as $line) {
            $net = bcadd($net,$line['net'],2);
            $vat = bcadd($vat,$line['tax'],2);
        }
        return ['net'=>$net,'vat'=>$vat,'gross'=>bcadd($net,$vat,2)];
    }
}
