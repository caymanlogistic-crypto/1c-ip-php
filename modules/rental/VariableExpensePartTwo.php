<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config,OnecMapping};
use PDO;
use RuntimeException;

final class VariableExpensePartTwo
{
    public const TARIFF_HOLD='Выпуск приостановлен';
    private const MES_SUPPLIER_VAT_FACTOR='1.22';
    // «Коэффициент переменных расходов», строки 67–88. Площадь для сдачи и база
    // нормируются отдельно от кадастровой площади. ЛС ПИК указан без общего префикса.
    private const OFFICES = [
        ['201','5848','67.9','168',null],
        ['204','5833','54','173','330.8'],
        ['206','5834','81.8','172','325.7'],
        ['207','5833','119','173','330.8'],
        ['208','5833','161','173','330.8'],
        ['209','5834','241','172','325.7'],
        ['304','4937','84.7','192','1314.2'],
        ['301-303 и 305-315','4937','1252.8','192','1314.2'],
        ['413','5841','54.8','223','118.9'],
        ['414','5841','62.9','223','118.9'],
        ['409','5845','73.7','219',null],
        ['404','5839','76.3','214',null],
        ['412','5842','76.8','224',null],
        ['407','5847','77.3','220',null],
        ['408','5846','78.8','218',null],
        ['403','5835','81.3','213',null],
        ['411','5843','85.7','222',null],
        ['406','5838','93.3','221',null],
        ['402','5840','94.1','215',null],
        ['410','5844','119.9','217',null],
        ['405','5837','121','216',null],
        ['401','5836','226','225',null],
    ];
    private const WATER = ['32941'=>'НП16Б','32927'=>'НП18','32928'=>'НП19','32929'=>'НП20'];
    public const WATER_SERVICES = ['cold_water','hot_water','sewer'];
    public const PROVIDERS = [
        'pik'=>'ПИК Комфорт','mosvodokanal'=>'Мосводоканал','mosenergo'=>'Мосэнергосбыт','ecotechprom'=>'Экотехпром',
    ];
    private const FLOOR = [
        2=>['water'=>'724.4','electricity'=>'656.6','mosvodokanal'=>['32941'],'mosenergo'=>'77660001012436','pik_water'=>['168']],
        3=>['water'=>'1314.2','electricity'=>'1314.2','mosvodokanal'=>['32927','32928'],'mosenergo'=>'77660001012162','pik_water'=>['192','182'],'corridor'=>'182'],
        4=>['water'=>'1311','electricity'=>'1311','mosvodokanal'=>['32929'],'mosenergo'=>'77660001012119','pik_water'=>['203'],'corridor'=>'203'],
    ];
    private const PERIODS = [
        '201'=>['127'=>[1,18],'159'=>[19,30]],
        '408'=>['128'=>[1,28],'160'=>[29,30]],
        '409'=>['125'=>[1,10],'158'=>[11,30]],
        '413'=>['130'=>[1,30]],
    ];
    // Уточнение бухгалтера для ноября: объём отопления по итогу строки с перерасчётом.
    // Остальные офисы проверены по прежнему порядку.
    private const HEATING_PAYABLE_ACCOUNTS = [
        '406'=>['110505600203','110505600221'],
        '409'=>['110505600203','110505600219'],
        '414'=>['110505600203','110505600223'],
    ];

    public static function offices(?array $rules=null): array
    {
        $positions=[];
        foreach (self::OFFICES as [$name,$cadastre,$area,$main,$base]) {
            $floor=(int)$name[0];
            $positions[$name]=[
                'name'=>$name,'cadastre'=>'77:07:0013001:'.$cadastre,'area'=>$area,
                'rules'=>$rules===null?self::rules($name,$area,$main,$base,$floor):[],
            ];
        }
        if ($rules!==null) {
            foreach ($rules as $id=>$rule) foreach ($rule['offices'] as $name) {
                $area=$rule['areas'][$name] ?? $positions[$name]['area'];
                [$numerator,$denominator]=VariableExpenseRules::shareTerms($rule,$name,$area);
                $allocation=self::rule($rule['provider'],$rule['key'],$rule['kind'],$numerator,$denominator)
                    +['id'=>$id,'mode'=>$rule['mode'],'service'=>$rule['service'],'reference'=>$rule['reference'],
                        'revision'=>$rule['revision'],'area'=>$area,'area_override'=>isset($rule['areas'][$name])];
                if (isset($rule['percentages'][$name])) $allocation['manual_percentage']=$rule['percentages'][$name];
                $positions[$name]['rules'][]=$allocation;
            }
        }
        return $positions;
    }

    private static function rules(string $name,string $area,string $main,?string $base,int $floor): array
    {
        $shared=self::FLOOR[$floor];
        $rules=[self::rule('pik','110505600'.$main,'main',$base===null?'1':$area,$base ?? '1')];
        if (isset($shared['corridor'])) {
            $rules[]=self::rule('pik','110505600'.$shared['corridor'],'corridor',$area,$floor===3?'1314.2':'1311');
        }
        foreach ($shared['pik_water'] as $account) {
            $rules[]=self::rule('pik','110505600'.$account,'water',$area,$shared['water']);
        }
        foreach ($shared['mosvodokanal'] as $document) {
            $rules[]=self::rule('mosvodokanal',(string)$document,'water',$area,$shared['water']);
        }
        $electricity=self::rule('mosenergo',$shared['mosenergo'],'electricity',$area,$shared['electricity']);
        $rules[]=$name==='201' ? $electricity+['mode'=>'excluded','reference'=>'Электричество ПИК по ЛС 110505600168.'] : $electricity;
        $rules[]=self::rule('ecotechprom','ТКО','waste',$area,'3368.5');
        return $rules;
    }

    private static function rule(string $provider,string $key,string $kind,string $numerator,string $denominator): array
    {
        return compact('provider','key','kind','numerator','denominator');
    }

    public static function object(array $position,array $byCadastre): ?array
    {
        $name=$position['name'];
        $matches=array_values(array_filter($byCadastre[$position['cadastre']] ?? [],static function(array $object) use($name): bool {
            $label=preg_replace('/\s*-\s*/u','-',str_replace(['–','—'], '-', $object['name']));
            if (str_contains($name,' и ')) return str_contains($label,'301-303') && str_contains($label,'305-315');
            return preg_match('/(?<!\d)'.preg_quote($name,'/').'(?!\d)/u',$label)===1 && !str_contains($label,'305-315');
        }));
        return count($matches)===1 ? $matches[0] : null;
    }

    public static function periodProblem(string $name,array $allocations): ?string
    {
        $expected=self::PERIODS[$name] ?? null;
        if ($expected===null) return null;
        $actual=[];
        foreach ($allocations as $row) {
            if (!$row['contract'] || !$row['days']) continue;
            $actual[(string)$row['contract']['number']]=$row['days'];
        }
        if (count($actual)!==count($expected)) return 'Проверьте смену договоров и даты аренды за ноябрь.';
        foreach ($expected as $number=>[$first,$last]) {
            if (($actual[$number] ?? [])!==range($first,$last)) return 'Проверьте смену договоров и даты аренды за ноябрь.';
        }
        return null;
    }

    public static function sources(PDO $db,array $positions,array $receipts,VariableExpenseInvoiceLines $parser,VariableExpenseReceiptPdf $pdfs): array
    {
        $confirmed=UpdEvidence::fact($db,VariableExpensePrimary::FACT,VariableExpenses::MONTH);
        $sources=[];
        foreach ($positions as $position) foreach ($position['rules'] as $rule) {
            if (($rule['mode'] ?? '')==='excluded') continue;
            $provider=$rule['provider'];
            $key=$rule['key'];
            $id=self::sourceId($rule);
            if (isset($sources[$id])) continue;
            if ($provider==='pik' || $provider==='mosvodokanal') {
                $rows=$receipts[$provider][$provider==='pik'?$key:'number:'.$key] ?? [];
                $source=VariableExpenses::receipt($provider,$rows,$pdfs);
                if ($source['amount']!==null) {
                    try {
                        $source['rows']=$parser->receipt($source,partTwo:true);
                    } catch (RuntimeException $error) {
                        if ($error instanceof \PDOException) throw $error;
                        $source['note']=$error->getMessage();
                    }
                }
            } else {
                $archived=$id===VariableExpenseWasteDocument::SOURCE ? VariableExpenseWasteDocument::read($db) : null;
                $source=$archived ?? self::reviewedReceipt($db,$rule,$confirmed['documents'][$id] ?? []);
            }
            $account=$provider==='mosvodokanal'?(self::WATER[$key] ?? $key):$key;
            $sources[$id]=$source+['account'=>$account,'source_id'=>$id,'rows'=>null];
        }
        return $sources;
    }

    private static function reviewedReceipt(PDO $db,array $rule,array $proof): array
    {
        $provider=$rule['provider'];
        $kind=$rule['kind'];
        $fallback=['provider'=>$provider,'received'=>false,'pdf'=>null,'amount'=>null,'payable'=>null,'adjustment'=>null,'hash'=>null,
            'note'=>'Нужен подтверждённый первичный документ за ноябрь.'];
        if (($proof['period'] ?? '')!==VariableExpenses::MONTH || empty($proof['pdf']) || empty($proof['rows'])) return $fallback;
        $q=$db->prepare("SELECT f.id,f.sha256,f.private_path,d.provider,d.id document,d.number,d.document_date,x.account_display
            FROM external_files f JOIN external_documents d ON d.id=f.document_id
            LEFT JOIN external_document_details x ON x.document_id=d.id
            WHERE f.id=? AND f.mime='application/pdf' AND f.provenance IN ('native','original')");
        $q->execute([$proof['pdf']]);
        $file=$q->fetch();
        // ТКО может подтверждаться оригиналом из архива Диадока. Привязка этого источника хранится в сверке.
        $expectedProvider=$provider==='ecotechprom'?'diadoc':$provider;
        if (!$file || $file['provider']!==$expectedProvider || $file['sha256']!==($proof['sha256'] ?? null)
            || ($provider==='mosenergo' && $file['account_display']!==$rule['key'])) return $fallback;
        try {
            Config::store()->verifiedPath($file['private_path'],$file['sha256']);
        } catch (RuntimeException) {
            return $fallback;
        }
        $amount='0.00';
        $adjustment='0.00';
        $rows=[];
        foreach ($proof['rows'] as $row) {
            foreach (['amount','rate','quantity','correction'] as $field) {
                if (!is_string($row[$field] ?? null) || !preg_match('/^-?[0-9]{1,14}(?:\.[0-9]{1,6})?$/D',$row[$field])) return $fallback;
            }
            if (bccomp($row['amount'],'0',2)<0 || bccomp($row['rate'],'0',6)<=0 || bccomp($row['quantity'],'0',6)<=0) return $fallback;
            if ($provider==='mosenergo') {
                $row['amount_without_supplier_vat']=$row['amount'];
                $row['amount']=self::mesWithSupplierVat($row['amount']);
                $row['correction']=self::mesWithSupplierVat($row['correction']);
            }
            $amount=bcadd($amount,$row['amount'],2);
            $adjustment=bcadd($adjustment,$row['correction'],2);
            $rows[]=['service'=>$kind]+$row;
        }
        return array_replace($fallback,['received'=>true,'pdf'=>$file['id'],'hash'=>$file['sha256'],
            'amount'=>$amount,'adjustment'=>$adjustment,'payable'=>UpdEvidence::money($proof['payable'] ?? null),
            'rows'=>$rows,'document'=>$file['document'],'number'=>$file['number'],'date'=>$file['document_date'],
            'note'=>'Первичный документ сверён.']);
    }

    private static function mesWithSupplierVat(string $net): string
    {
        $gross=bcmul($net,self::MES_SUPPLIER_VAT_FACTOR,4);
        return bcadd($gross,bccomp($gross,'0',4)<0?'-0.005':'0.005',2);
    }

    public static function sourceId(array $rule): string
    {
        return $rule['provider'].':'.$rule['key'];
    }

    /** Each invoice input line retains its receipt, rate and unnormalised allocation. */
    public static function allocate(array $rules,array $sources,int $before,int $days,int $monthDays,?string $office=null): array
    {
        $lines=$needs=$water=$explanation=[];
        foreach ($rules as $rule) {
            $ruleId=$rule['id'] ?? self::sourceId($rule).':'.$rule['kind'];
            $explanation[$ruleId]=['rule'=>$rule,'source'=>null,'lines'=>[]];
            if (($rule['mode'] ?? '')==='excluded') continue;
            $sourceId=self::sourceId($rule);
            $receipt=$sources[$sourceId];
            $explanation[$ruleId]['source']=array_diff_key($receipt,['rows'=>true]);
            if ($receipt['rows']===null) {
                $needs[$sourceId]=self::PROVIDERS[$rule['provider']].' · '.$receipt['account'].'. '.$receipt['note'];
                continue;
            }
            foreach ($receipt['rows'] as $index=>$row) {
                $service=$row['service'];
                $isWater=in_array($service,self::WATER_SERVICES,true);
                if (($rule['kind']==='water')!==$isWater) continue;
                if (($rule['service'] ?? '')!=='' && $rule['service']!==$service) continue;
                if ($rule['kind']==='electricity' && $service!=='electricity') continue;
                if ($rule['kind']==='waste' && $service!=='waste') continue;
                $key=$sourceId.':'.$index;
                if (isset($lines[$key])) throw new \LogicException('Наложение правил распределения строки '.$key);
                $positive=bccomp($row['correction'],'0',2)>0?$row['correction']:'0.00';
                $correction=self::share($positive,$rule,$before,$days,$monthDays);
                $allocatedQuantity=null;
                $heatingVolume=null;
                if ($rule['provider']==='mosenergo' && isset($row['amount_without_supplier_vat'])) {
                    $price=self::mesInvoiceRate($row['amount'],$row['quantity']);
                    $allocatedQuantity=self::share($row['quantity'],$rule,$before,$days,$monthDays,scale:3);
                    $monthQuantity=self::share($row['quantity'],$rule,0,$monthDays,$monthDays,scale:3);
                    $net=bcadd(bcmul($allocatedQuantity,$price,5),'0.005',2);
                    $monthNet=bcadd(bcmul($monthQuantity,$price,5),'0.005',2);
                } else {
                    $net=self::share($row['amount'],$rule,$before,$days,$monthDays);
                    $monthNet=self::share($row['amount'],$rule,0,$monthDays,$monthDays);
                }
                if ($rule['provider']==='pik' && $service==='heating'
                    && in_array($rule['key'],self::HEATING_PAYABLE_ACCOUNTS[$office] ?? [],true)) {
                    $payable=bcadd($row['amount'],$row['correction'],2);
                    if (bccomp($payable,'0',2)<0 || bccomp($row['rate'],'0',6)<=0) {
                        $needs[$sourceId]='Сверьте сумму отопления с перерасчётом по ЛС '.$receipt['account'].'.';
                        continue;
                    }
                    $correction=bcsub(self::share($payable,$rule,$before,$days,$monthDays),$net,2);
                    $monthNet=self::share($payable,$rule,0,$monthDays,$monthDays);
                    // Сначала полный объём с перерасчётом, затем доля площади и дни.
                    // Округление выполняется после сложения ЛС с одним тарифом.
                    $denominator=bcmul(bcmul($row['rate'],$rule['denominator'],12),(string)$monthDays,12);
                    $numerator=bcmul($payable,$rule['numerator'],12);
                    $through=static fn(int $d): string=>bcdiv(bcmul($numerator,(string)$d,12),$denominator,12);
                    $heatingVolume=['before'=>$through($before),'through'=>$through($before+$days)];
                }
                if ($isWater && bccomp($net,'0',2)>0 && $service!=='hot_water') {
                    // Одноимённые строки с тем же объёмом из разных источников требуют сверки
                    // основания. Разные физические объёмы и разные виды воды сохраняются.
                    $volume=bcadd($row['quantity'],'0',6);
                    $duplicate=$water[$service][$volume] ?? null;
                    if ($duplicate!==null && $duplicate!==$rule['provider']) {
                        $needs['water:'.$service]='Сверьте одинаковый объём воды или водоотведения в ПИК и Мосводоканале.';
                    }
                    $water[$service][$volume]=$rule['provider'];
                }
                $gross=$service==='waste'
                    ? self::share(bcmul(bcadd($row['amount'],$positive,4),'1.05',8),$rule,$before,$days,$monthDays)
                    : OnecMapping::expenseGrossFromNet(bcadd($net,$correction,2));
                $line=array_replace($rule,['service'=>$service,'rate'=>$row['rate'],'quantity'=>$row['quantity'],
                    'amount'=>$net,'correction'=>$correction,'pdf'=>$receipt['pdf'],'account'=>$receipt['account'],'source_line'=>$key,
                    'source_amount'=>$row['amount'],'source_correction'=>$row['correction'],
                    'allocated_month'=>$monthNet,'vat'=>bcsub($gross,bcadd($net,$correction,2),2),'gross'=>$gross]);
                if ($allocatedQuantity!==null) {
                    $line['allocated_quantity']=$allocatedQuantity;
                    $line['source_amount_without_supplier_vat']=$row['amount_without_supplier_vat'];
                }
                if ($heatingVolume!==null) $line['heating_cumulative_quantity']=$heatingVolume;
                $lines[$key]=$line;
                $explanation[$ruleId]['lines'][]=$line;
            }
        }
        return ['lines'=>$lines,'needs'=>array_values($needs),'explanation'=>$explanation];
    }

    private static function share(string $source,array $rule,int $before,int $days,int $monthDays,int $scale=2): string
    {
        $numerator=bcmul($source,$rule['numerator'],12);
        $denominator=bcmul($rule['denominator'],(string)$monthDays,6);
        $halfUnit=$scale===3?'0.0005':'0.005';
        // Round the cumulative allocation to keep both sides of a lease change equal to the full month.
        $cumulative=static fn(int $d): string => bcadd(bcdiv(bcmul($numerator,(string)$d,12),$denominator,12),$halfUnit,$scale);
        return bcsub($cumulative($before+$days),$cumulative($before),$scale);
    }

    public static function sum(array $lines,bool $withCorrection=false): string
    {
        $total='0.00';
        foreach ($lines as $line) {
            $total=bcadd($total,$line['amount'],2);
            if ($withCorrection) $total=bcadd($total,$line['correction'],2);
        }
        return $total;
    }

    public static function invoiceTariffProblem(array $rowsByRoom,string $month): ?string
    {
        foreach ($rowsByRoom as $rows) foreach ($rows as $row) {
            if (bccomp(bcadd($row['amount'],$row['correction'],2),'0',2)<=0) continue;
            $problem=self::mesTariffProblem($row,self::invoiceRate($row,$month));
            if ($problem!==null) return $problem;
        }
        return null;
    }

    private static function invoiceRate(array $row,string $month): string
    {
        if ($month===VariableExpenses::MONTH && $row['provider']==='mosenergo' && isset($row['source_amount_without_supplier_vat'])) {
            return self::mesInvoiceRate($row['source_amount'],$row['quantity']);
        }
        return $row['rate'];
    }

    private static function mesInvoiceRate(string $amount,string $quantity): string
    {
        return bcadd(bcdiv($amount,$quantity,8),'0.005',2);
    }

    private static function mesTariffProblem(array $row,string $rate): ?string
    {
        if ($row['provider']!=='mosenergo' || bccomp($rate,bcadd($rate,'0',2),6)===0) return null;
        $display=str_replace('.',',',rtrim($rate,'0'));
        $account=isset($row['account'])?' · ЛС '.$row['account']:'';
        return 'Мосэнергосбыт'.$account.' · тариф '.$display.' ₽/кВт·ч. '
            .'Текущий формат выпуска передаёт цену с двумя знаками после запятой. Исправляем передачу тарифа в 1С.';
    }

    public static function pricing(array $rowsByRoom,array $templates,array $catalog,string $limit,string $month): array
    {
        $expected='0.00';
        $services=$providers=[];
        foreach ($rowsByRoom as $room=>$rows) foreach ($rows as $row) {
            $net=bcadd($row['amount'],$row['correction'],2);
            if (bccomp($net,'0',2)<=0) continue;
            $rate=self::invoiceRate($row,$month);
            if (bccomp($rate,'0',6)<=0) throw new RuntimeException('Сверьте тариф в первичном документе.',409);
            $problem=self::mesTariffProblem($row,$rate);
            if ($problem!==null) throw new RuntimeException($problem,409);
            $expected=bcadd($expected,$row['gross'],2);
            $heatingVolume=$row['heating_cumulative_quantity'] ?? null;
            if ($heatingVolume===null) {
                $quantity=$row['allocated_quantity'] ?? OnecMapping::expenseQuantity(bcdiv($net,$rate,8));
                if (isset($row['allocated_quantity']) && bccomp($row['correction'],'0',2)>0) {
                    $quantity=bcadd($quantity,OnecMapping::expenseQuantity(bcdiv($row['correction'],$rate,8)),3);
                }
                if (bccomp($quantity,'0',3)<=0) continue;
            }
            $template=$templates[$row['service']] ?? $catalog[$row['service']] ?? null;
            if (!$template) throw new RuntimeException('Для услуги из квитанции надо сверить наименование в 1С.',409);
            $key=$row['provider'].':'.$row['service'];
            $providers[$row['service']][$row['provider']]=true;
            $services[$key] ??= ['template'=>$template,'provider'=>$row['provider'],'service'=>$row['service']];
            $services[$key]['rooms'][(string)$room]=true;
            if ($heatingVolume!==null) {
                $volume=&$services[$key]['heating'][$room][$rate];
                $volume ??= ['before'=>'0.00','through'=>'0.00'];
                $volume['before']=bcadd($volume['before'],$heatingVolume['before'],12);
                $volume['through']=bcadd($volume['through'],$heatingVolume['through'],12);
                unset($volume);
            } else {
                $services[$key]['parts'][]=['quantity'=>$quantity,'tariff'=>$rate];
            }
        }
        $lines=[];
        foreach ($services as $service) {
            $template=$service['template'];
            if (count($providers[$service['service']])>1) {
                $template['print_label']=($template['print_label'] ?? $template['item_name']).' · '.self::PROVIDERS[$service['provider']];
            }
            $rooms=array_map('strval',array_keys($service['rooms']));
            $parts=$service['parts'] ?? [];
            foreach ($service['heating'] ?? [] as $byRate) foreach ($byRate as $rate=>$volume) {
                // Накопительное округление сохраняет объём месяца при смене договора.
                $quantity=bcsub(bcadd($volume['through'],'0.0005',3),bcadd($volume['before'],'0.0005',3),3);
                if (bccomp($quantity,'0',3)>0) $parts[]=['quantity'=>$quantity,'tariff'=>(string)$rate];
            }
            if (!$parts) continue;
            if (count($parts)===1) {
                $lines[]=$template+['room'=>$rooms[0]]+$parts[0];
                continue;
            }
            $combined=OnecMapping::consolidatedExpenseLine($parts);
            $lines[]=$template+['rooms'=>$rooms,'quantity'=>$combined['quantity'],
                'tariff'=>$combined['tariff'],'expense_parts'=>$parts];
        }
        if (!$lines) throw new RuntimeException('Начисления слишком малы для количества с тремя знаками в 1С.',409);
        $total=OnecMapping::expenseInvoiceTotal($lines);
        return ['lines'=>$lines,'total'=>$total,'rounding'=>VariableExpenseInvoiceLines::assessRounding($expected,$total,$limit)];
    }
}
