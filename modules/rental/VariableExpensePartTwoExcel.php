<?php
declare(strict_types=1);

namespace Modules\Rental;

use DateTimeImmutable;
use RuntimeException;
use ZipArchive;

/** Snapshot of the registered allocation, including its original charge lines. */
final class VariableExpensePartTwoExcel
{
    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const NAMES = ['Распределение', 'Строки расчёта'];
    private const ZERO = '0.00';

    private const TITLE = 1;
    private const NOTE = 2;
    private const HEADER = 3;
    private const TEXT = 4;
    private const STRIPE = 5;
    private const MONEY = 6;
    private const STRIPE_MONEY = 7;
    private const TOTAL = 8;
    private const TOTAL_MONEY = 9;
    private const LINK = 10;
    private const STRIPE_LINK = 11;
    private const KEY_MONEY = 12;
    private const STRIPE_KEY_MONEY = 13;
    private const REVIEW = 14;
    private const TOTAL_LINK = 15;

    public static function build(array $registry, string $month, array $batch, array $ready): string
    {
        $label = MonthlyRentReconciliationPage::monthLabel($month);
        $monthDays = (int)(new DateTimeImmutable($month.'-01'))->format('t');
        foreach ($batch['jobs'] ?? [] as $id=>$job) {
            $group = $registry['groups'][$id] ?? null;
            if ($group===null || !isset($job['calculation']['rooms'])
                || (int)($job['calculation']['contract']['id'] ?? 0)!==(int)$id) continue;
            [$amount,,$state] = self::invoice($group,$job,self::rollback($batch,$id));
            if ($state==='posted' && $amount===($job['calculation']['amount'] ?? null)) {
                $registry['groups'][$id]['rooms'] = $job['calculation']['rooms'];
                $registry['groups'][$id]['needs'] = [];
                $registry['groups'][$id]['conflicts'] = [];
            }
        }
        [$detailRows, $contractDetails, $ownerDetails, $ownerRows] = self::details($registry, $monthDays);
        $overview = self::overview($registry, $label, $monthDays, $contractDetails, $ownerDetails, $ownerRows, $batch, $ready);
        return self::archive([$overview,self::detailSheet($label,$detailRows)]);
    }

    private static function overview(array $registry, string $label, int $monthDays, array $contractDetails,
        array $ownerDetails, array $ownerRows, array $batch, array $ready): string
    {
        $firstData = 7;
        $row = $firstData;
        $records = $links = [];
        $readyTotal = $postedTotal = self::ZERO;
        $readyCount = $postedCount = 0;
        foreach ($registry['groups'] as $id=>$group) {
            $contract = $group['contract'];
            $job = $batch['jobs'][$id] ?? [];
            [$invoice,$status,$state] = self::invoice($group,$job,self::rollback($batch,$id),isset($ready[$id]));
            [$charges,$known] = self::charges($group['rooms']);
            if ($state==='ready') {
                $readyCount++;
                $readyTotal = bcadd($readyTotal,$invoice,2);
            } elseif ($state==='posted') {
                $postedCount++;
                $postedTotal = bcadd($postedTotal,$invoice,2);
            }
            if ($charges!=='' && $state===null && $invoice===null) {
                $prefix = empty($group['ready']) ? 'Пока учтено ' : 'Учтено ';
                $charges = $prefix.self::money($known)." ₽\n".$charges;
            }
            if ($state==='ready' && $known!==$invoice) {
                $difference = bcsub($invoice,$known,2);
                $status .= "\nОкругление ".(bccomp($difference,self::ZERO,2)>0?'+':'').self::money($difference).' ₽';
            }
            $office = self::offices($group['rooms'],$monthDays);
            $tenant = ($contract['tenant'] ?? '')."\nДоговор № ".$contract['number'];
            $stripe = ($row-$firstData) % 2;
            $link = isset($contractDetails[$id]);
            if ($link) $links['B'.$row] = "'".self::NAMES[1]."'!A".$contractDetails[$id];
            $records[] = self::row($row++, [
                [$office,self::TEXT+$stripe],[$tenant,($link?self::LINK:self::TEXT)+$stripe],
                $invoice!==null?[$invoice,self::KEY_MONEY+$stripe,true]:['',self::KEY_MONEY+$stripe],
                [$charges,self::TEXT+$stripe],
                [$status,$state!==null?self::TEXT+$stripe:self::REVIEW],
            ], self::height([[$office,14],[$tenant,28],[$charges,35],[$status,25]],32));
        }

        $tenantLast = $row-1;
        $ownerTotal = $registry['summary']['noncompensated_total'] ?? null;
        $ownerPartial = in_array(true,array_column($ownerRows,'partial'),true)
            || in_array('check',array_column($registry['rooms'],'occupancy'),true);
        $ownerLabel = 'За счёт собственника, без НДС'.($ownerPartial?' · частично':'');
        $ownerHeader = $row+(!$records?1:0)+1;
        if ($ownerRows) $links['D3'] = "'".self::NAMES[0]."'!A".$ownerHeader;
        $merges = ['A1:E1','A2:E2','A3:B3','A4:B4','D4:E4','A5:E5'];
        $xmlRows = [
            self::row(1,[['Переменные расходы · часть 2',self::TITLE]],30),
            self::row(2,[[$label.'   ·   Квитанции '.$registry['summary']['received'].' из '.$registry['summary']['expected'],self::NOTE]],18),
            self::row(3,[
                [$readyCount?'К выставлению · '.self::invoiceCount($readyCount):'Пока нет счетов к выставлению',self::TOTAL],null,
                $readyCount?[$readyTotal,self::TOTAL_MONEY,true]:['',self::TOTAL_MONEY],
                [$ownerLabel,$ownerRows?self::TOTAL_LINK:self::TOTAL],
                $ownerRows?[$ownerTotal,self::TOTAL_MONEY,true]:['',self::TOTAL_MONEY],
            ],30),
            self::row(4,[
                [$postedCount?'Проведено в 1С · '.self::invoiceCount($postedCount):'Суммы счетов и услуг указаны с НДС',self::NOTE],
                null,$postedCount?[$postedTotal,self::KEY_MONEY,true]:['',self::KEY_MONEY],
                ['Выберите арендатора, чтобы открыть строки расчёта.',self::NOTE],
            ],19),
            self::row(5,[['В сумме счёта учтено округление 1С. Состав услуг показан до округления.',self::NOTE]],17),
            self::row(6,array_map(static fn(string $text): array=>[$text,self::HEADER],[
                "Офис и дни\nаренды",'Арендатор и договор',"Сумма счёта,\n₽",'За что, ₽','Состояние',
            ]),32),
            ...$records,
        ];
        if (!$records) {
            $xmlRows[] = self::row($row,[['Нет расчётов по договорам за выбранный период.',self::NOTE]],22);
            $merges[] = 'A'.$row.':E'.$row;
            $row++;
        }
        if ($ownerRows) {
            $row++;
            $xmlRows[] = self::row($row,[[$ownerLabel,self::TOTAL],null,null,null,[$ownerTotal,self::TOTAL_MONEY,true]],24);
            $merges[] = 'A'.$row.':D'.$row;
            $row++;
            $xmlRows[] = self::row($row++,array_map(static fn(string $text): array=>[$text,self::HEADER],[
                'Офис','Дни без аренды','Расходы, ₽','За что, ₽','Документы',
            ]),28);
            foreach ($ownerRows as $office=>$item) {
                $link = isset($ownerDetails[$office]);
                if ($link) $links['A'.$row] = "'".self::NAMES[1]."'!A".$ownerDetails[$office];
                $state = $item['partial']?'Не все документы подтверждены':'Подтверждены';
                $xmlRows[] = self::row($row++, [
                    [(string)$office,$link?self::LINK:self::TEXT],[self::days($item['days'],$monthDays),self::TEXT],
                    [$item['amount'],self::MONEY,true],[$item['charges'],self::TEXT],[$state,self::NOTE],
                ],self::height([[$item['charges'],35],[$state,25]],25));
            }
        }
        return self::worksheet($xmlRows,[15,30,15,37,27],$row-1,6,$records?'A6:E'.$tenantLast:null,$merges,$links);
    }

    private static function offices(array $rooms,int $monthDays): string
    {
        $periods = [];
        foreach ($rooms as $office=>$room) $periods[$office] = self::days($room['days'] ?? [],$monthDays);
        if (count(array_unique($periods))<=1) return implode(', ',array_keys($periods))."\n".(reset($periods) ?: '—');
        $lines = [];
        foreach ($periods as $office=>$days) $lines[] = $office.' · '.$days;
        return implode("\n",$lines);
    }

    /** Group only the displayed distribution. Underlying service lines remain on the second sheet. */
    private static function charges(array $rooms,bool $owner=false): array
    {
        $totals = array_fill_keys(['Содержание','Отопление','Вода','Электричество','ТКО','Прочее'],self::ZERO);
        foreach ($rooms as $room) foreach ($room['line_allocations'] ?? [] as $line) {
            $label = match ($line['service']) {
                'maintenance' => 'Содержание',
                'heating' => 'Отопление',
                'sewer','cold_water','hot_water' => 'Вода',
                'electricity','common_electricity' => 'Электричество',
                'waste' => 'ТКО',
                default => 'Прочее',
            };
            $amount = $owner ? bcadd($line['amount'],$line['correction'],2) : $line['gross'];
            $totals[$label] = bcadd($totals[$label],$amount,2);
        }
        $items = [];
        $sum = self::ZERO;
        foreach ($totals as $label=>$amount) {
            if ($amount===self::ZERO) continue;
            $items[] = $label.' '.self::money($amount);
            $sum = bcadd($sum,$amount,2);
        }
        return [implode("\n",array_map(static fn(array $pair): string=>implode(' · ',$pair),array_chunk($items,2))),$sum];
    }

    private static function invoice(array $group,array $job,bool $rollback,bool $ready=false): array
    {
        $saved = $group['saved'] ?? [];
        $jobState = $job['state'] ?? '';
        if ($jobState!=='' && $jobState!=='rolled_back') {
            $number = $job['invoice']['number'] ?? null;
            $amount = UpdEvidence::money($job['amount'] ?? null);
            if ($number!==null && $amount!==null && !$rollback
                && (!isset($saved['invoice_number']) || ($saved['invoice_number']===$number
                    && ($saved['invoice_date'] ?? null)===($job['invoice']['date'] ?? null)))) {
                return [$amount,'Проведён в 1С'."\n№ ".$number,'posted'];
            }
            $state = $rollback?'Проверить откат':($jobState==='failed' || $number!==null?'Проверить выпуск':'В процессе выпуска');
            return [null,$state,null];
        }
        if (!empty($saved['invoice_number'])) {
            return [VariableExpenses::currentConfirmation($group)?UpdEvidence::money($saved['amount'] ?? null):null,
                'Записан в ERP'."\n№ ".$saved['invoice_number'],null];
        }
        if (($saved['amount'] ?? null)===self::ZERO) return [null,'Счёт не требуется','excluded'];
        if (!empty($group['rule_review'])) return [null,'Подтвердить расчёт',null];
        if (empty($group['ready'])) return [null,self::reviewReason($group),null];
        $rounding = VariableExpenses::rounding($group);
        if (($rounding['allowed'] ?? true)===false) {
            return [null,'Сверить итог · разница '.self::money($rounding['difference']).' ₽',null];
        }
        if (!empty($group['invoice_format_problem'])) return [null,'Проверить тариф для 1С',null];
        if (VariableExpenses::pricingUnavailable($group)) return [null,'Проверить строки для 1С',null];
        if (!isset($group['invoice_total'],$group['invoice_lines']) || !empty($group['invoice_profile_stale'])) {
            return [null,'Сумма счёта не готова',null];
        }
        $amount = VariableExpenses::confirmedAmount($group);
        if ($amount===null) return [null,'Сумма счёта не готова',null];
        if (bccomp($amount,self::ZERO,2)<=0) return [null,'Счёт не требуется','excluded'];
        if (!$ready) return [null,'Выпуск пока недоступен',null];
        return [$amount,'К выставлению','ready'];
    }

    private static function rollback(array $batch,int $id): bool
    {
        return !empty($batch['rollback']) && in_array($id,$batch['targets'] ?? [],true);
    }

    private static function reviewReason(array $group): string
    {
        if (!empty($group['conflicts'])) return 'Уточнить дни аренды';
        $sources = [];
        foreach ($group['rooms'] as $room) {
            foreach ($room['explanation'] ?? [] as $item) {
                if ($item['lines'] || ($item['rule']['mode'] ?? '')==='excluded') continue;
                $source = $item['source'];
                $note = $source['note'] ?? '';
                if ($note==='' && !empty($source['received'])) continue;
                $provider = VariableExpensePartTwo::PROVIDERS[$item['rule']['provider']];
                $account = $source['account'] ?? $item['rule']['key'];
                $action = !empty($source['received'])?'Квитанция на сверке':'Нужна квитанция';
                $sources[$provider.' · '.$account] = $action."\n".$provider."\nЛС ".$account;
            }
        }
        if (count($sources)>1) return 'Проверить документы · '.count($sources).' ЛС'."\nСм. строки расчёта";
        if ($sources) return reset($sources);
        foreach ($group['rooms'] as $room) {
            if (!empty($room['area_review'])) return 'Уточнить данные по офису'."\nСм. строки расчёта";
        }
        return 'Проверить документы и расчёт';
    }

    private static function money(string $value): string
    {
        [$whole,$cents] = explode('.',bcadd($value,'0',2));
        return preg_replace('/\B(?=(\d{3})+(?!\d))/',' ',$whole).','.$cents;
    }

    private static function invoiceCount(int $count): string
    {
        $word = match (true) {
            $count%100>=11 && $count%100<=14 => 'счетов',
            $count%10===1 => 'счёт',
            $count%10>=2 && $count%10<=4 => 'счёта',
            default => 'счетов',
        };
        return $count.' '.$word;
    }

    private static function details(array $registry, int $monthDays): array
    {
        $rows = $contractLinks = $ownerLinks = $ownerRows = [];
        foreach ($registry['groups'] as $id=>$group) {
            $first = count($rows);
            foreach ($group['rooms'] as $office=>$room) {
                self::addCharges($rows,(string)$office,(string)$group['contract']['number'],
                    $room['explanation'] ?? [],$registry['supplierSources'],$room['days'] ?? [],$monthDays);
            }
            foreach (array_unique([...($group['needs'] ?? []), ...($group['conflicts'] ?? [])]) as $issue) {
                $rows[] = [implode(', ',array_keys($group['rooms'])),(string)$group['contract']['number'],
                    'Требуется сверка',$issue,'',null,null,null];
            }
            if (count($rows)>$first) $contractLinks[$id] = $first+5;
        }
        foreach ($registry['rooms'] as $office=>$room) {
            if ($room['occupancy']==='check') {
                $rows[] = [(string)$office,'—','Требуется сверка',$room['reason'],'',null,null,null];
                continue;
            }
            $idle = array_values(array_diff(range(1,$monthDays),$room['days']));
            if (!$idle) continue;
            $rules = array_column($room['explanation'] ?? [],'rule');
            $vacancy = VariableExpensePartTwo::allocate($rules,$registry['supplierSources'],count($room['days']),count($idle),$monthDays,(string)$office);
            $ownerRows[$office] = ['days'=>$idle,
                'amount'=>$rules && ($vacancy['lines'] || !$vacancy['needs'])
                    ? VariableExpensePartTwo::sum($vacancy['lines'],true) : null,
                'partial'=>!$rules || (bool)$vacancy['needs'],
                'charges'=>self::charges([['line_allocations'=>$vacancy['lines']]],true)[0]];
            $first = count($rows);
            self::addCharges($rows,(string)$office,'Собственник',$vacancy['explanation'],$registry['supplierSources'],$idle,$monthDays,true);
            if (count($rows)>$first) $ownerLinks[$office] = $first+5;
        }
        return [$rows,$contractLinks,$ownerLinks,$ownerRows];
    }

    private static function addCharges(array &$rows, string $office, string $contract, array $explanation,
        array $sources, array $days, int $monthDays, bool $owner=false): void
    {
        foreach ($explanation as $item) {
            $rule = $item['rule'];
            $source = $item['source'];
            $provider = VariableExpensePartTwo::PROVIDERS[$rule['provider']];
            $account = $source['account'] ?? $rule['key'];
            $dayText = self::days($days,$monthDays).' · '.count($days).'/'.$monthDays.' дн.';
            $share = self::share($rule)."\n".$dayText;
            if (!$item['lines']) {
                $excluded = ($rule['mode'] ?? '')==='excluded';
                $structured = $sources[VariableExpensePartTwo::sourceId($rule)]['rows'] ?? null;
                $service = VariableExpenseRules::KINDS[$rule['kind']];
                $reason = $excluded ? ($rule['provider']==='mosenergo' && $office==='201'
                    ? 'Электроэнергия по отдельному ЛС ПИК' : (($rule['reference'] ?? '') ?: 'Услуга к офису не применяется'))
                    : (is_array($structured) ? 'Начисления по услуге нет' : (($source['note'] ?? '') ?: 'Не подтверждён документ'));
                $confirmedZero = $excluded || is_array($structured);
                $rows[] = [$office,$contract,$provider."\n".$service,'ЛС '.$account."\n".$reason,$share,
                    $confirmedZero ? self::ZERO : null,null,$confirmedZero&&!$owner ? self::ZERO : null];
                continue;
            }
            foreach ($item['lines'] as $line) {
                $service = VariableExpenseRules::SERVICES[$line['service']] ?? $line['service'];
                $number = trim((string)($source['number'] ?? ''));
                $date = trim((string)($source['date'] ?? ''));
                $document = implode(' · ',array_filter([
                    $number!=='' && $number!==$account ? ((!empty($source['original'])?'УПД № ':'№ ').$number) : '',
                    preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date) ? implode('.',array_reverse(explode('-',$date))) : $date,
                ]));
                $withSupplierVat = isset($line['source_amount_without_supplier_vat']);
                $origin = self::decimal($line['source_amount'],true).($withSupplierVat?' ₽ с НДС поставщика 22%':' ₽ исходно');
                if (bccomp($line['source_correction'],self::ZERO,2)!==0) {
                    $correction = $line['source_correction'];
                    $origin .= ' · корр. '.(bccomp($correction,self::ZERO,2)>0?'+':'').self::decimal($correction,true).' ₽';
                }
                $foundation = 'ЛС '.$account.($document!==''?"\n".$document:'')."\n".$origin;
                if ($rule['provider']==='mosenergo') {
                    $foundation .= "\n".self::decimal($line['quantity']).' кВт·ч × '.self::decimal($line['rate'])
                        .($withSupplierVat?' ₽ без НДС поставщика':' ₽');
                }
                $rows[] = [$office,$contract,$provider."\n".$service,$foundation,$share,
                    bcadd($line['amount'],$line['correction'],2),$owner?null:$line['vat'],$owner?null:$line['gross']];
            }
        }
    }

    private static function share(array $rule): string
    {
        return match($rule['mode'] ?? 'area') {
            'direct' => '100% · весь расход',
            'excluded' => '0% · исключено',
            default => isset($rule['manual_percentage'])
                ? self::decimal($rule['manual_percentage']).'% · задано вручную'
                : self::decimal($rule['numerator']).' / '.self::decimal($rule['denominator']).' м² · '
                    .self::decimal(bcadd(bcmul(bcdiv($rule['numerator'],$rule['denominator'],10),'100',8),'0.005',2)).'%',
        };
    }

    private static function detailSheet(string $label, array $records): string
    {
        $rows = [
            self::row(1,[['Строки расчёта',self::TITLE]],30),
            self::row(2,[[$label.' · Начисление строки квитанции указано для справки. Распределённые суммы — в трёх правых колонках.',self::NOTE]],18),
            self::row(3,[['← К распределению',self::LINK]],19),
            self::row(4,array_map(static fn(string $text): array=>[$text,self::HEADER],[
                'Офис','Договор / собственник','Поставщик и услуга','Первичный документ','Доля офиса и дни',
                'Без НДС, ₽','НДС 5%, ₽','С НДС, ₽',
            ]),32),
        ];
        foreach ($records as $index=>$record) {
            $stripe = $index%2;
            $cells = [];
            foreach ($record as $column=>$value) {
                $style = $column===7 ? self::KEY_MONEY+$stripe : ($column>=5 ? self::MONEY+$stripe : self::TEXT+$stripe);
                $cells[] = [$value,$style,$column>=5];
            }
            $rows[] = self::row($index+5,$cells,self::height([
                [$record[0],13],[$record[1],15],[$record[2],32],[$record[3],47],[$record[4],27],
            ],36));
        }
        return self::worksheet($rows,[15,16,34,48,29,14,13,14],max(4,count($records)+4),4,
            $records?'A4:H'.(count($records)+4):null,['A1:H1','A2:H2','A3:H3'],['A3'=>"'".self::NAMES[0]."'!A1"], 2);
    }

    private static function days(array $days, int $monthDays): string
    {
        if (!$days) return '—';
        if (count($days)===$monthDays) return 'Весь месяц';
        $parts = [];
        $start = $last = array_shift($days);
        foreach ($days as $day) {
            if ($day!==$last+1) {
                $parts[] = $start===$last ? (string)$start : $start.'–'.$last;
                $start = $day;
            }
            $last = $day;
        }
        $parts[] = $start===$last ? (string)$start : $start.'–'.$last;
        return implode(', ',$parts);
    }

    private static function decimal(string $value, bool $money=false): string
    {
        if (!$money && str_contains($value,'.')) $value = rtrim(rtrim($value,'0'),'.');
        return str_replace('.',',',$value);
    }

    private static function height(array $texts, int $minimum): int
    {
        $lines = 1;
        foreach ($texts as [$text,$width]) {
            $count = 0;
            foreach (explode("\n",$text) as $line) $count += max(1,(int)ceil(mb_strlen($line)/$width));
            $lines = max($lines,$count);
        }
        return max($minimum,min(409,$lines*14+6));
    }

    private static function row(int $number, array $cells, int $height): string
    {
        $xml = '<row r="'.$number.'" ht="'.$height.'" customHeight="1">';
        foreach ($cells as $column=>$cell) {
            if ($cell===null) continue;
            [$value,$style] = $cell;
            $prefix = '<c r="'.chr(65+$column).$number.'" s="'.$style.'"';
            if ($value!==null && !empty($cell[2])) {
                if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',(string)$value)) {
                    throw new RuntimeException('Обнаружена некорректная сумма в расчёте Excel.');
                }
                $xml .= $prefix.'><v>'.$value.'</v></c>';
            } else {
                $xml .= $prefix.' t="inlineStr"><is><t xml:space="preserve">'.self::escape($value ?? '—').'</t></is></c>';
            }
        }
        return $xml.'</row>';
    }

    private static function escape(string $value): string
    {
        $safe = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',$value) ?? '';
        return htmlspecialchars($safe,ENT_XML1|ENT_QUOTES,'UTF-8');
    }

    private static function worksheet(array $rows, array $widths, int $lastRow, int $freeze, ?string $filter,
        array $merges, array $links, int $freezeColumns=0): string
    {
        $lastColumn = chr(64+count($widths));
        $corner = chr(65+$freezeColumns).($freeze+1);
        $pane = $freezeColumns ? 'bottomRight' : 'bottomLeft';
        $xSplit = $freezeColumns ? ' xSplit="'.$freezeColumns.'"' : '';
        $xml = self::XML.'<worksheet xmlns="'.self::MAIN.'"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<dimension ref="A1:'.$lastColumn.$lastRow.'"/><sheetViews><sheetView workbookViewId="0" showGridLines="0">'
            .'<pane ySplit="'.$freeze.'"'.$xSplit.' topLeftCell="'.$corner.'" activePane="'.$pane.'" state="frozen"/>'
            .'<selection pane="'.$pane.'" activeCell="'.$corner.'" sqref="'.$corner.'"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="19"/><cols>';
        foreach ($widths as $i=>$width) {
            $column = $i+1;
            $xml .= '<col min="'.$column.'" max="'.$column.'" width="'.$width.'" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>'.implode('',$rows).'</sheetData>';
        if ($filter!==null) $xml .= '<autoFilter ref="'.$filter.'"/>';
        $xml .= '<mergeCells count="'.count($merges).'">';
        foreach ($merges as $ref) $xml .= '<mergeCell ref="'.$ref.'"/>';
        $xml .= '</mergeCells>';
        if ($links) {
            $xml .= '<hyperlinks>';
            foreach ($links as $ref=>$target) $xml .= '<hyperlink ref="'.$ref.'" location="'.self::escape($target).'"/>';
            $xml .= '</hyperlinks>';
        }
        return $xml.'<pageMargins left="0.35" right="0.35" top="0.4" bottom="0.4" header="0.2" footer="0.2"/>'
            .'<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
    }

    private static function archive(array $sheets): string
    {
        $types = self::XML.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $book = self::XML.'<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::REL.'">'
            .'<bookViews><workbookView showSheetTabs="1" firstSheet="0" activeTab="0"/></bookViews><sheets>';
        $relationships = self::XML.'<Relationships xmlns="'.self::PACKAGE.'">';
        $parts = ['_rels/.rels'=>self::XML.'<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="rId1" Type="'
            .self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>'];
        foreach ($sheets as $index=>$sheet) {
            $id = $index+1;
            $name = 'worksheets/sheet'.$id.'.xml';
            $types .= '<Override PartName="/xl/'.$name.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $book .= '<sheet name="'.self::NAMES[$index].'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
            $relationships .= '<Relationship Id="rId'.$id.'" Type="'.self::REL.'/worksheet" Target="'.$name.'"/>';
            $parts['xl/'.$name] = $sheet;
        }
        $parts['[Content_Types].xml'] = $types.'</Types>';
        $parts['xl/workbook.xml'] = $book.'</sheets><definedNames>'
            .'<definedName name="_xlnm.Print_Titles" localSheetId="0">\'Распределение\'!$6:$6</definedName>'
            .'<definedName name="_xlnm.Print_Titles" localSheetId="1">\'Строки расчёта\'!$4:$4</definedName>'
            .'</definedNames></workbook>';
        $parts['xl/_rels/workbook.xml.rels'] = $relationships
            .'<Relationship Id="rId3" Type="'.self::REL.'/styles" Target="styles.xml"/></Relationships>';
        $parts['xl/styles.xml'] = self::styles();
        $path = tempnam(sys_get_temp_dir(),'variable-part-two-');
        if ($path===false) throw new RuntimeException('Не удалось подготовить файл Excel.');
        try {
            $zip = new ZipArchive();
            if ($zip->open($path,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Не удалось подготовить файл Excel.');
            foreach ($parts as $name=>$content) {
                if (!$zip->addFromString($name,$content)) {
                    $zip->close();
                    throw new RuntimeException('Не удалось записать файл Excel.');
                }
            }
            if (!$zip->close()) throw new RuntimeException('Не удалось сохранить файл Excel.');
            return file_get_contents($path) ?: throw new RuntimeException('Не удалось прочитать файл Excel.');
        } finally {
            unlink($path);
        }
    }

    private static function styles(): string
    {
        $fonts = [
            [11,'172D26',false,false],[17,'1A4536',true,false],[10,'495C55',false,false],
            [11,'FFFFFF',true,false],[11,'15392C',true,false],[11,'175F88',false,true],[10,'784419',false,false],
        ];
        $fills = [null,null,'214B3D','F2F6F4','E1EDE5','EAF3EC','F3F8F3'];
        $formats = [
            [0,0,false,'left'],[1,0,false,'left'],[2,0,false,'left'],[3,2,false,'center'],
            [0,0,false,'left'],[0,3,false,'left'],[0,0,true,'right'],[0,3,true,'right'],
            [4,4,false,'left'],[4,4,true,'right'],[5,0,false,'left'],[5,3,false,'left'],
            [4,5,true,'right'],[4,6,true,'right'],[6,0,false,'left'],[5,4,false,'left'],
        ];
        $xml = self::XML.'<styleSheet xmlns="'.self::MAIN.'">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00_);[Red]-#,##0.00_);0.00_)"/></numFmts>'
            .'<fonts count="'.count($fonts).'">';
        foreach ($fonts as [$size,$color,$bold,$underlined]) {
            $xml .= '<font>'.($bold?'<b/>':'').($underlined?'<u/>':'').'<sz val="'.$size.'"/>'
                .'<color rgb="FF'.$color.'"/><name val="Calibri"/></font>';
        }
        $xml .= '</fonts><fills count="'.count($fills).'"><fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>';
        foreach (array_slice($fills,2) as $color) {
            $xml .= '<fill><patternFill patternType="solid"><fgColor rgb="FF'.$color.'"/><bgColor indexed="64"/></patternFill></fill>';
        }
        $xml .= '</fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($formats).'">';
        foreach ($formats as [$font,$fill,$numeric,$align]) {
            $xml .= '<xf numFmtId="'.($numeric?164:0).'" fontId="'.$font.'" fillId="'.$fill.'" borderId="0" xfId="0"'
                .' applyFont="1" applyFill="1" applyNumberFormat="'.($numeric?'1':'0').'" applyAlignment="1">'
                .'<alignment horizontal="'.$align.'" vertical="center" wrapText="1" indent="1"/></xf>';
        }
        return $xml.'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}
