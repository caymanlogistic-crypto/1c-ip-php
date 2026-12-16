<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\OnecMapping;
use PDO;
use RuntimeException;

final class VariableExpenseInvoiceLines
{
    private const NOVEMBER_ROUNDING_RULES=[
        1045=>['144',1028,null,'4.00'],
        1046=>['157',1011,null,'4.00'],
        1048=>['154-Ф',1030,'112Н/12','0.00'],
        1049=>['140',1031,'166Н/16','4.00'],
        970436=>['162',1010,'166Н/16','4.00'],
        1033=>['125',1004,'409','0.00'],
        1053=>['158',1004,'409','0.00'],
        1040=>['141',1027,'406','0.00'],
        1032=>['142',1025,'414','0.00'],
    ];
    private const SERVICE_LABELS=[
        'maintenance'=>'Переменная часть арендной платы (содержание помещения)',
        'sewer'=>'Переменная часть арендной платы (водоотведение)',
        'cold_water'=>'Переменная часть арендной платы (холодное водоснабжение)',
        'common_electricity'=>'Переменная часть арендной платы (электроэнергия на общедомовые нужды, расчёт по КПУ)',
        'hot_water'=>'Переменная часть арендной платы (горячее водоснабжение)',
        'waste'=>'Возмещение расходов по приему, транспортированию, обработке, обезвреживанию, утилизации, захоронению ТКО',
        'heating'=>'Переменная часть арендной платы (отопление)',
        'electricity'=>'Переменная часть арендной платы (электроэнергия)',
        'windows'=>'Переменная часть арендной платы (мытьё окон)',
        'security'=>'Переменная часть арендной платы (организация охранных услуг)',
        'territory'=>'Переменная часть арендной платы (содержание придомовой территории)',
        'cable'=>'Переменная часть арендной платы (услуга связи для целей кабельного вещания)',
        'compensation'=>'Возмещение расходов по жилищно-коммунальным и иным услугам',
    ];
    private const PIK_NAMES=[
        'cодержание помещения'=>'maintenance','содержание помещения'=>'maintenance',
        'во на сод. общ. имущ.'=>'sewer','хвс на сод. общ. имущ.'=>'cold_water',
        'ээ_одн расчет по кпу'=>'common_electricity','горячее водоснабжение'=>'hot_water',
        'обращение с твердыми'=>'waste','отопление'=>'heating','электроэнергия ночь'=>'electricity',
        'электроэнергия пик'=>'electricity','электроэнергия полупик'=>'electricity','электроэнергия'=>'electricity','мытье окон'=>'windows',
        'обеспечение безопасности'=>'security','содержание придомовой'=>'territory','услуга связи для целей'=>'cable',
    ];
    private array $parsed=[];

    public function __construct(private PDO $db,private VariableExpenseReceiptPdf $pdfs = new VariableExpenseReceiptPdf()) {}

    /** Old profiles supply nomenclature and descriptions. Their saved prices and quantities are not used. */
    public static function templates(array $billing): array
    {
        $labels=array_flip(self::SERVICE_LABELS);
        $templates=[];
        foreach ($billing['lines'] ?? [] as $entry) {
            $service=$labels[$entry['print_label'] ?? ''] ?? null;
            if ($service===null) continue;
            $templates[$service] ??= array_intersect_key($entry,array_flip(['item','item_name','unit','print_label','sample_line']));
        }
        return $templates;
    }

    public static function roundingLimit(array $contract,array $rooms,?VariableExpenseScope $scope=null): string
    {
        $rule=self::NOVEMBER_ROUNDING_RULES[(int)($contract['id'] ?? 0)] ?? null;
        if ($rule===null || ($scope!==null && ($scope===VariableExpenseScope::Second)!==in_array($rule[0],['125','158','141','142'],true))) {
            return $scope===VariableExpenseScope::Second ? '5.00' : '2.00';
        }
        [$number,$party,$room,$limit]=$rule;
        if ((string)($contract['number'] ?? '')!==$number || (int)($contract['party_id'] ?? 0)!==$party
            || ($room!==null && !isset($rooms[$room]))) {
            throw new RuntimeException('Сверьте договор, контрагента и помещение для расчёта счёта.',409);
        }
        return $limit;
    }

    public static function assessRounding(string $expected,string $total,string $limit): array
    {
        $difference=bcsub($total,$expected,2);
        return ['expected'=>$expected,'difference'=>$difference,'limit'=>$limit,
            'allowed'=>bccomp(ltrim($difference,'-'),$limit,2)<=0];
    }

    public function calculate(array $group,array $shares,array $adjustments,array $billing,array $catalog): array
    {
        $templates=self::templates($billing);
        $lines=[];
        $expected='0.00';
        $limit=self::roundingLimit($group['contract'] ?? [],$group['rooms'],VariableExpenseScope::First);
        foreach (VariableExpenseIssue::roomDays($group,$shares) as $room=>$days) {
            $sources=$group['rooms'][$room]['sources'];
            $positive=$adjustments[$room] ?? [];
            if (isset($templates['compensation'])) {
                $sum=bcadd($shares[$room]['pik']['amount'],$shares[$room]['mosvodokanal']['amount'],2);
                $line=$templates['compensation']+['room'=>$room,'quantity'=>'1.000','tariff'=>$sum];
                $adjustment=bcadd($positive['pik'] ?? '0.00',$positive['mosvodokanal'] ?? '0.00',2);
                if (bccomp($adjustment,'0',2)>0) $line['note']='В том числе положительные корректировки '
                    .str_replace('.',',',$adjustment).' руб.';
                $lines[]=$line;
                $expected=bcadd($expected,OnecMapping::expenseGrossFromNet($sum),2);
                continue;
            }
            $rows=[];
            foreach ($sources as $provider=>$source) {
                if ($source['amount']==='0.00' && ($positive[$provider] ?? '0.00')==='0.00') continue;
                $receipt=$this->receipt($source);
                $receipt=self::withCorrection($receipt,$positive[$provider] ?? '0.00');
                foreach ($receipt as $row) {
                    $key=$row['service'].'|'.$row['rate'];
                    $rows[$key] ??= ['service'=>$row['service'],'rate'=>$row['rate'],'amount'=>'0.00','correction'=>'0.00'];
                    $rows[$key]['amount']=bcadd($rows[$key]['amount'],$row['amount'],2);
                    $rows[$key]['correction']=bcadd($rows[$key]['correction'],$row['correction'],2);
                }
            }
            foreach ($rows as $row) {
                $net=self::money(bcdiv(bcmul($row['amount'],(string)count($days),6),'30',6));
                $target=bcadd($net,$row['correction'],2);
                if ($target==='0.00') continue;
                if (bccomp($row['rate'],'0',2)<=0 || bccomp($target,'0',2)<0) {
                    throw new RuntimeException('Сверьте тариф и начисление услуги в квитанции.',409);
                }
                $expected=bcadd($expected,OnecMapping::expenseGrossFromNet($target),2);
                $volume=bcdiv($target,$row['rate'],8);
                if (bccomp($volume,'0.0005',8)<0) continue;
                $quantity=OnecMapping::expenseQuantity($volume);
                $template=$templates[$row['service']] ?? $catalog[$row['service']] ?? null;
                if (!$template) throw new RuntimeException('Для услуги из квитанции надо сверить наименование в 1С.',409);
                $lines[]=$template+['room'=>$room,'quantity'=>$quantity,'tariff'=>$row['rate']];
            }
        }
        if (!$lines) throw new RuntimeException('Начисления слишком малы для количества с тремя знаками в 1С.',409);
        $total=OnecMapping::expenseInvoiceTotal($lines);
        return ['lines'=>$lines,'total'=>$total,'rounding'=>self::assessRounding($expected,$total,$limit)];
    }

    public function receipt(array $source,bool $partTwo=false): array
    {
        $id=$source['pdf'];
        $key=$id.($partTwo?':part-two':'');
        if (!isset($this->parsed[$key])) {
            $q=$this->db->prepare('SELECT sha256 pdf_sha,private_path pdf_path,byte_size pdf_size FROM external_files WHERE id=?');
            $q->execute([$id]);
            $file=$q->fetch();
            if (!$file || !str_ends_with($source['hash'],':'.$file['pdf_sha'])
                || ($text=$this->pdfs->text($file))===null) {
                throw new RuntimeException('Не удалось прочитать строки квитанции.',409);
            }
            $this->parsed[$key]=self::fromLayout($source['provider'],$text,$source['amount'],$source['adjustment'] ?? '0.00',$partTwo);
        }
        return $this->parsed[$key];
    }

    public static function fromLayout(string $provider,string $text,string $amount,string $adjustment,bool $partTwo=false): array
    {
        $rows=$provider==='pik' ? self::pik($text,$partTwo) : self::water($text);
        $sum='0.00';
        $correction='0.00';
        foreach ($rows as $row) {
            $sum=bcadd($sum,$row['amount'],2);
            $correction=bcadd($correction,$row['correction'],2);
        }
        $difference=bcsub($sum,$amount,2);
        $tolerance=$provider==='pik' ? '0.01' : '0.00';
        if (!$rows || bccomp(ltrim($difference,'-'),$tolerance,2)>0
            || (bccomp($adjustment,'0',2)>0 && bccomp($correction,$adjustment,2)!==0)) {
            throw new RuntimeException('Строки квитанции не сошлись с итогом поставщика.',409);
        }
        return $rows;
    }

    private static function pik(string $text,bool $partTwo): array
    {
        $start=mb_strpos($text,'Виды услуг');
        $end=mb_strpos($text,'Всего к оплате за Услуги');
        if ($start===false || $end===false || $end<=$start) return [];
        $table=mb_substr($text,$start,$end-$start);
        if ($partTwo) $table=self::joinWrappedPikRows($table);
        $service=null;
        $rows=[];
        foreach (explode("\n",$table) as $line) {
            $line=trim($line);
            $lower=mb_strtolower($line);
            foreach (self::PIK_NAMES as $label=>$key) {
                if (str_starts_with($lower,$label) && ($label!=='электроэнергия'
                    || preg_match('/^электроэнергия(?:\h+\d|$)/u',$lower))) {
                    $service=$key;
                    $line=trim(mb_substr($line,mb_strlen($label)));
                    break;
                }
            }
            if (!preg_match('/^(\d+,\d+)\h+\S+\h+(\d+,\d+)\h+(\d+,\d+)(?:\h+([-+]?\d+,\d+)\h+([-+]?\d+,\d+)\h+([-+]?\d+,\d+))?/u',$line,$m)) continue;
            if ($service===null) throw new RuntimeException('В квитанции ПИК появилась услуга, которую нужно сопоставить с 1С.',409);
            $rows[]=['service'=>$service,'quantity'=>str_replace(',','.',$m[1]),'rate'=>str_replace(',','.',$m[2]),
                'amount'=>str_replace(',','.',$m[3]),'correction'=>bcadd(str_replace(',', '.',$m[6] ?? '0'), '0', 2)];
            $service=null;
        }
        return $rows;
    }

    private static function joinWrappedPikRows(string $table): string
    {
        // В этих макетах PDF объём вынесен перед строкой услуги или отделён от единицы измерения.
        return preg_replace([
            '/^\h*(ЭЭ_ОДН расчет по КПУ)\h+(\d+,\d+)\h*\R\h*(?=кВт-ч\h+\d+,\d+\h+\d+,\d+)/imu',
            '/^\h*(Содержание придомовой)\h+(\d+,\d+)\h*\R\h*(?=м2\h+\d+,\d+\h+\d+,\d+)/imu',
            '/^\h*(\d+,\d+)\h*\R\h*([СC]одержание помещения|Мытье окон|Обеспечение безопасности)\h+(?=м2\h+\d+,\d+\h+\d+,\d+)/imu',
        ],['$1 $2 ','$1 $2 ','$2 $1 '],$table) ?? $table;
    }

    private static function water(string $text): array
    {
        preg_match('/^.*начисл\.\h+(расч[её]ты)\h+Всего.*$/mu',$text,$heading,PREG_OFFSET_CAPTURE);
        $right=isset($heading[1]) ? mb_strlen(substr($heading[0][0],0,$heading[1][1]-$heading[0][1]+strlen($heading[1][0]))) : null;
        $rows=[];
        foreach (explode("\n",$text) as $line) {
            if (!preg_match('/^\h*(Водоотведение|Водоснабжение)\h+\([^)]*\)\h+куб\.м\h+(\d+\.\d+)\h+(\d+\.\d+)\h+(\d+\.\d+)\h+(\d+\.\d+)\h+(\d+\.\d+)\h+(\d+\.\d+)/u',$line,$m)) continue;
            [, $name,$quantity,$rate,$net,$common,$vat,$amount]=$m;
            $base=bcadd($net,$common,2);
            if (bcadd($base,$vat,2)!==$amount || self::money(bcmul($base,'0.22',6))!==$vat) {
                throw new RuntimeException('Не сошлись начисления Мосводоканала.',409);
            }
            $correction='0.00';
            preg_match_all('/(?<!\S)[+-−]?\d+\.\d{2}(?!\S)/u',$line,$numbers,PREG_OFFSET_CAPTURE);
            foreach ($numbers[0] as [$value,$offset]) {
                $end=mb_strlen(substr($line,0,$offset+strlen($value)));
                if ($right!==null && $end>=$right-4 && $end<=$right+5) $correction=bcadd(str_replace('−','-',ltrim($value,'+')),'0',2);
            }
            $rows[]=['service'=>$name==='Водоснабжение' ? 'cold_water' : 'sewer','quantity'=>$quantity,
                'rate'=>self::money(bcmul($rate,'1.22',6)),'amount'=>$amount,'correction'=>$correction];
        }
        return $rows;
    }

    private static function withCorrection(array $receipt,string $amount): array
    {
        $positive=array_reduce($receipt,static fn(string $sum,array $row): string=>
            bcadd($sum,max('0.00',$row['correction']),2),'0.00');
        if ($amount!=='0.00' && $positive==='0.00') throw new RuntimeException('Положительная корректировка не совпала со строками квитанции.',409);
        $used=$allocated='0.00';
        foreach ($receipt as &$row) {
            $used=bcadd($used,max('0.00',$row['correction']),2);
            $next=$amount==='0.00' ? '0.00' : self::money(bcdiv(bcmul($amount,$used,6),$positive,8));
            $row['correction']=bcsub($next,$allocated,2);
            $allocated=$next;
        }
        unset($row);
        return $receipt;
    }

    private static function money(string $value): string
    {
        return bcadd($value,'0.005',2);
    }
}
