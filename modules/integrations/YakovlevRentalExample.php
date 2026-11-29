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
            || (new \DateTimeImmutable($data['contract_date']))->format('Y-m-d')!==$data['contract_date']
            || !is_array($data['lines']??null) || !array_is_list($data['lines'])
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
                $found = $client->lookup('item',"Code eq '$code' and DeletionMark eq false and IsFolder eq false",['Ref_Key','DataVersion','Услуга']);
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