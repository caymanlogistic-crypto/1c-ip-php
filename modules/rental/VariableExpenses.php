<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\ContractOccupancy;
use DateTimeImmutable;
use Modules\Integrations\{Config,OnecMapping,YakovlevSandbox};
use PDO;
use RuntimeException;

final class VariableExpenses
{
    public const MONTH = '2026-11';
    public const EXCLUDE = 'invoice.variable-expenses-exclude';
    public const REVIEW = 'invoice.variable-expenses-review';
    public const WITHDRAW = 'invoice.variable-expenses-withdraw';
    public const RECORD = 'invoice.variable-expenses-record';
    public const ACTIONS = [self::REVIEW,self::WITHDRAW,self::RECORD,self::EXCLUDE];
    private const NS = 'rental_variable_expenses_part_one';
    private const TTK_OFFICE = '77:07:0013001:4808';
    // СогласованиеFINAL.xlsx, «Коэффициент переменных расходов», строки 89–111.
    // Последний столбец связывает ноябрь с квитанцией, в PDF которой проверен расчётный период.
    private const OFFICES = [
        ['3Н/5', '77:07:0013001:4645', '100505600033', '90271853', '320abec3-0c04-489a-b780-8162e4cba93a'],
        ['15Н/5', '77:07:0013001:4657', '100505600155', '90271866', 'de8bb5b1-010b-4ee2-bdaf-ddd840a0382b'],
        ['06Н/6', '77:07:0013001:4619', '100505600164', '90271990', '128f0a9b-ccde-4cab-a7b8-d33e4dfcea0f'],
        ['42Н/7', '77:07:0013001:4684', '140505600423', '90271892', '6f509a90-54b2-4fd0-a289-813d74d11331'],
        ['43Н/7', '77:07:0013001:4685', '140505600434', '90271893', 'ba2b7a38-80cd-4e2d-89ea-a50bd5597acf'],
        ['112Н/12', '77:07:0013001:4754', '140505601125', '90272004', 'e4ace0a3-2164-4390-9f44-db03f5b3d705'],
        ['115Н/12', '77:07:0013001:4757', '100505601153', '90272007', '1273b96f-43c7-40f3-af84-7b964ff34429'],
        ['122Н/13', '77:07:0013001:4764', '140505601225', '90272014', '60a95cb4-59f2-4c95-a9df-9b135894ebdf'],
        ['136Н/14', '77:07:0013001:4778', '140505601363', '90272027', '2f7bbfd0-0d68-46fc-9345-ad5901771db3'],
        ['137Н/14', '77:07:0013001:4779', '140505601373', '90272028', 'db85f8ea-a567-4f88-afdd-971ac2fbd431'],
        ['166Н/16', '77:07:0013001:4808', '140505601665', '90272057', 'd64fce07-3e7d-4c56-9aff-63f7c58208d6'],
        ['180Н/16', '77:07:0013001:4822', '1405056018056', '90272071', '821b7d96-9700-4cd6-b837-7dfd90f0d0c7'],
        ['182Н/17', '77:07:0013001:4824', '140505601825', '90272073', '5e9f6df7-e449-44d9-b39f-3fef7c159588'],
        ['194Н/17', '77:07:0013001:4836', '100505601943', '90272085', 'c22b25a1-b24c-4c14-a62b-f25540ac80da'],
        ['245Н/21', '77:07:0013001:4965', '140505602455', '90272119', '4037d505-979e-41fa-be79-d46e0b9ca034'],
        ['257Н/22', '77:07:0013001:4977', '100505602573', '90272131', '83cc6547-2409-43d5-840b-5b16ce2e33c8'],
        ['264Н/22', '77:07:0013001:4984', '140505602643', '90272138', '573a6e54-bea9-4a70-afd0-ff3864f75426'],
        ['24Н/24', '77:07:0013001:4637', '140505601245', '90271984', 'f1dd6420-7b58-48d2-afa0-4faaafa56545'],
        ['290Н/24', '77:07:0013001:5010', '100505602903', '90272163', '5975514d-7e34-44f1-a8eb-e4847abd8939'],
        ['300Н/24', '77:07:0013001:5020', '140505603004', '90272171', 'b374552a-70fc-4115-99cc-41b73c155cd0'],
        ['26Н/26', '77:07:0013001:4639', '140505601265', '90271985', '1049e0de-2e93-40a9-81fc-26cd0eda64b7'],
        ['331Н/27', '77:07:0013001:4888', '100505603314', '90272201', '79f1c785-5ab2-4e82-b3b9-e866781f4285'],
        ['344Н/27', '77:07:0013001:4901', '140505603445', '90272214', 'f2b7a780-f1d3-452d-89eb-ed6fdee70700'],
    ];

    public static function billingFact(PDO $db,int $id,VariableExpenseScope $scope): array
    {
        return UpdEvidence::fact($db,$scope->namespace(self::NS),self::MONTH.':'.$id);
    }

    public static function registry(PDO $db,string $month,VariableExpenseScope $scope=VariableExpenseScope::First,?array $ruleState=null): array
    {
        $summary = ['received'=>0,'expected'=>0,'rented'=>0,'vacant'=>0,'check'=>0,'approved'=>0,'needs_sources'=>0,'needs_pricing'=>0,'not_billed'=>0,
            'approved_total'=>'0.00','noncompensated_total'=>'0.00','onec'=>0,'sent'=>0,'drafts'=>0,'without_edo'=>0];
        $rooms = $groups = $compensations = $accountShares = $adjustments = [];
        if ($month !== self::MONTH) return compact('summary','rooms','groups','accountShares');
        if ($scope===VariableExpenseScope::Second) return self::secondRegistry($db,$month,$summary,$ruleState ?? VariableExpenseRules::read($db,$month));
        $billing = YakovlevSandbox::expenseSettings()['billing'] ?? [];
        $previewBilling = YakovlevSandbox::expensePreviewSettings()['billing'] ?? [];
        $pdfs=new VariableExpenseReceiptPdf();
        $calculator=new VariableExpenseInvoiceLines($db,$pdfs);
        $catalog=[];
        foreach ($previewBilling as $entry) $catalog+=VariableExpenseInvoiceLines::templates($entry);

        $objects = $db->query("SELECT o.id,o.area,c.number FROM rental_objects o JOIN cadastre c ON c.id=o.cadastre_id
            WHERE c.number IN (".implode(',',array_map($db->quote(...),array_column(self::OFFICES,1))).') ORDER BY o.id')->fetchAll();
        $objectsByCadastre = [];
        foreach ($objects as $object) $objectsByCadastre[$object['number']][] = $object;
        $first = $month.'-01';
        $last = (new DateTimeImmutable($first))->format('Y-m-t');
        $monthDays = (int)substr($last,-2);
        $leases = self::leases($db,array_column($objects,'id'),$first,$last);
        $receipts = self::receipts($db);
        foreach (self::OFFICES as [$name,$cadastre,$pik,$water,$waterDocument]) {
            $matches = $objectsByCadastre[$cadastre] ?? [];
            $object = count($matches)===1 ? $matches[0] : null;
            $sources = [
                'pik'=>self::receipt('pik',$receipts['pik'][$pik] ?? [],$pdfs),
                'mosvodokanal'=>self::receipt('mosvodokanal',$receipts['mosvodokanal'][$water] ?? [],$pdfs,$waterDocument),
            ];
            $periods = $object ? ($leases[$object['id']] ?? []) : [];
            if ($cadastre===self::TTK_OFFICE && $object) {
                $periods = self::ttkNovemberPeriods($db,(int)$object['id'],$periods);
            }
            $room = self::room($name,$object,$sources,$periods,$first,$last);
            $allocations = self::splitRoom($room,$object,$periods,$first,$last);
            if ($allocations) {
                $room['occupancy'] = 'rented';
                $room['reason'] = '';
                $room['days'] = array_merge(...array_column($allocations,'days'));
                sort($room['days']);
                $room['allocations'] = $allocations;
            }
            $rooms[$name] = $room;
            $summary['expected'] += count($sources);
            $summary['received'] += count(array_filter($sources,static fn(array $source): bool => $source['received']));
            $summary[$room['occupancy']]++;
            $compensated = '0.00';
            $waterCompensated = '0.00';
            $positive = array_map(static function (array $source): string {
                $amount = $source['adjustment'] ?? '0.00';
                return bccomp($amount,'0',2)>0 ? $amount : '0.00';
            },$sources);
            $adjustmentsCompensated = array_fill_keys(array_keys($sources),'0.00');
            $rentedDays = 0;
            foreach ($allocations ?: [$room] as $allocation) {
                if (!$allocation['contract']) continue;
                $id = (int)$allocation['contract']['id'];
                $rentedDays += count($allocation['days']);
                $compensation = null;
                if ($allocation['total']!==null) {
                    // Round the cumulative amount so adjacent contracts do not add or lose a kopeck.
                    $rounded = self::prorated($allocation['total'],$rentedDays,$monthDays);
                    $compensation = bcsub($rounded,$compensated,2);
                    $waterShare = self::waterShare($sources,$compensation,$compensated,$waterCompensated,$rentedDays,$monthDays);
                    $waterCompensated = bcadd($waterCompensated,$waterShare,2);
                    $accountShares[$id][$name] = [
                        'pik'=>['account'=>$pik,'amount'=>bcsub($compensation,$waterShare,2)],
                        'mosvodokanal'=>['account'=>$water,'amount'=>$waterShare],
                    ];
                    $compensated = $rounded;
                    foreach ($positive as $provider=>$amount) {
                        $roundedAdjustment = self::prorated($amount,$rentedDays,$monthDays);
                        $share = bcsub($roundedAdjustment,$adjustmentsCompensated[$provider],2);
                        $adjustmentsCompensated[$provider] = $roundedAdjustment;
                        if ($share==='0.00') continue;
                        $adjustments[$id][$name][$provider] = $share;
                        $accountShares[$id][$name][$provider]['amount'] = bcadd($accountShares[$id][$name][$provider]['amount'],$share,2);
                        $compensation = bcadd($compensation,$share,2);
                    }
                }
                if ($allocations) $allocation['allocated_total'] = $compensation;
                $groups[$id]['contract'] = $allocation['contract'];
                $groups[$id]['rooms'][$name] = $allocation;
                $compensations[$id][] = $compensation;
            }
            if ($room['occupancy']!=='check' && $room['total']!==null) {
                $summary['noncompensated_total'] = bcadd(
                    $summary['noncompensated_total'],bcsub($room['total'],$compensated,2),2
                );
                foreach ($positive as $provider=>$amount) {
                    $summary['noncompensated_total'] = bcadd($summary['noncompensated_total'],
                        bcsub($amount,$adjustmentsCompensated[$provider],2),2);
                }
            }
        }

        // If a room has several possible contracts, it also blocks the associated invoice groups.
        foreach ($rooms as $room) {
            if ($room['occupancy']!=='check') continue;
            foreach ($room['contract_ids'] as $id) {
                if (isset($groups[$id])) $groups[$id]['conflicts'][] = $room['name'];
            }
        }

        $saved = $db->prepare('SELECT source_key,fact_json FROM rental_facts WHERE namespace=? AND operative=1 AND source_key LIKE ?');
        $saved->execute([self::NS,$month.':%']);
        $facts = $saved->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($groups as $id=>&$group) {
            $group += ['conflicts'=>[]];
            $totals = array_column($group['rooms'],'total');
            $group['ready'] = !$group['conflicts'] && !in_array(null,$totals,true);
            $group['supplier_total'] = $group['ready'] ? array_reduce($totals,static fn(string $sum,string $amount): string =>
                bcadd($sum,$amount,2),'0.00') : null;
            $group['compensation_total'] = $group['ready'] ? array_reduce($compensations[$id],
                static fn(string $sum,string $amount): string => bcadd($sum,$amount,2),'0.00') : null;
            $basisRooms = $group['rooms'];
            foreach ($basisRooms as &$basisRoom) {
                // Include water corrections in the basis through the amount allocated to this contract.
                $basisRoom['sources']['mosvodokanal']['adjustment'] = null;
                unset($basisRoom['sources']['pik']['payable'],$basisRoom['sources']['mosvodokanal']['payable']);
            }
            unset($basisRoom);
            $basis = [$month,$basisRooms,$group['conflicts']];
            foreach ($group['rooms'] as $room) {
                if (count($room['days'])===$monthDays) continue;
                $basis[] = 'calendar-day-proration';
                break;
            }
            $group['saved'] = Importer::decodeExact($facts[$month.':'.$id] ?? '{}');
            if (isset($adjustments[$id])) {
                $basis['positive_adjustments'] = $adjustments[$id];
                $group['amount_with_adjustments'] = $group['compensation_total'];
            }
            $group['basis'] = hash('sha256',Importer::canonicalJson($basis));
            if ($group['ready']) {
                if (isset($previewBilling[$id])) self::invoiceProfile($group,$previewBilling[$id],$catalog,$calculator,
                    $accountShares[$id] ?? [],$adjustments[$id] ?? [],'preview');
                if (isset($billing[$id])) self::invoiceProfile($group,$billing[$id],$catalog,$calculator,
                    $accountShares[$id] ?? [],$adjustments[$id] ?? [],'invoice');
            }
            unset($facts[$month.':'.$id]);
            self::countGroup($summary,$group);
        }
        unset($group);
        // Keep external results visible even if a subsequent refresh changes the occupancy.
        foreach ($facts as $key=>$json) {
            $fact = Importer::decodeExact($json);
            if (!isset($fact['invoice_number'],$fact['contract'],$fact['rooms'])) continue;
            $id = (int)substr($key,strlen($month)+1);
            $groups[$id] = ['contract'=>$fact['contract'],'rooms'=>$fact['rooms'],'conflicts'=>[],
                'ready'=>false,'supplier_total'=>null,'basis'=>'','saved'=>$fact];
            self::countGroup($summary,$groups[$id]);
        }
        foreach (VariableExpenseIssue::current($db)['jobs'] ?? [] as $job) {
            if ($job['state']==='rolled_back' || !isset($job['invoice'])) continue;
            $summary['onec']++;
            if (($job['edo'] ?? '')==='draft') $summary['drafts']++;
            if (($job['edo'] ?? '')==='no_exchange') $summary['without_edo']++;
        }
        return compact('summary','rooms','groups','accountShares');
    }

    private static function secondRegistry(PDO $db,string $month,array $summary,array $ruleState): array
    {
        $scope=VariableExpenseScope::Second;
        $positions=VariableExpensePartTwo::offices($ruleState['rules']);
        $affectedRevisions=VariableExpenseRules::affectedRevisions($db,$month,$ruleState,$positions);
        $objects=$db->query("SELECT o.id,o.name,o.area,c.number FROM rental_objects o JOIN cadastre c ON c.id=o.cadastre_id
            WHERE c.number IN (".implode(',',array_map($db->quote(...),array_unique(array_column($positions,'cadastre')))).') ORDER BY o.id')->fetchAll();
        $byCadastre=[];
        foreach ($objects as $object) $byCadastre[$object['number']][]=$object;
        $first=$month.'-01';
        $last=$month.'-30';
        $leases=self::leases($db,array_column($objects,'id'),$first,$last,confirmedTermination:true);
        $pdfs=new VariableExpenseReceiptPdf();
        $parser=new VariableExpenseInvoiceLines($db,$pdfs);
        $supplierSources=VariableExpensePartTwo::sources($db,$positions,self::receipts($db,true),$parser,$pdfs);
        $summary['expected']=count($supplierSources);
        $summary['received']=count(array_filter($supplierSources,static fn(array $source): bool => $source['received']));
        $confirmed=UpdEvidence::fact($db,VariableExpensePrimary::FACT,$month);
        $rooms=$groups=$accountShares=[];
        foreach ($positions as $position) {
            $name=$position['name'];
            $object=VariableExpensePartTwo::object($position,$byCadastre);
            $periods=$object ? ($leases[$object['id']] ?? []) : [];
            $rules=$position['rules'];
            $sources=[];
            foreach ($rules as $rule) {
                if ($rule['mode']==='excluded') continue;
                $id=VariableExpensePartTwo::sourceId($rule);
                $sources[$id]=$supplierSources[$id];
                unset($sources[$id]['rows']);
            }
            $room=self::room($name,$object,$sources,$periods,$first,$last);
            $full=VariableExpensePartTwo::allocate($rules,$supplierSources,0,30,30,$name);
            $room['explanation']=$full['explanation'];
            $room['total']=$full['needs'] ? null : VariableExpensePartTwo::sum($full['lines']);
            $allocations=self::splitRoom($room,$object,$periods,$first,$last);
            if ($allocations) {
                $room['occupancy']='rented';
                $room['reason']='';
                $room['days']=array_merge(...array_column($allocations,'days'));
                sort($room['days']);
            }
            $problem=$object ? VariableExpensePartTwo::periodProblem($name,$allocations ?: [$room]) : null;
            if ($name==='404' && $object && bccomp((string)$object['area'],$position['area'],2)!==0) {
                $area=$confirmed['areas']['404'] ?? [];
                $unconfirmed=array_filter($rules,static fn(array $rule): bool=> $rule['mode']==='area'
                    && !($rule['area_override'] && $rule['revision']>0 && $rule['reference']!==''));
                if ($unconfirmed && ((int)($area['object'] ?? 0)!==(int)$object['id'] || ($area['basis_area'] ?? '')!==$position['area']
                    || ($area['period'] ?? '')!==$month || empty($area['reference']))) {
                    $sources=array_map(static fn(array $rule): string=>VariableExpenseRules::sourceLabel($rule).' ('
                        .VariableExpenseRules::KINDS[$rule['kind']].')',$unconfirmed);
                    $room['area_review']='Уточните площадь офиса 404 за ноябрь: 76,3 м² в формуле и '
                        .str_replace('.',',',(string)$object['area']).' м² в ERP. Проверьте правила: '.implode('; ',$sources).'.';
                }
            }
            if ($problem!==null) $room['area_review']=$problem;
            $daysUsed=0;
            $resolved=[];
            foreach ($allocations ?: [$room] as $allocation) {
                if (!$allocation['contract']) continue;
                $id=(int)$allocation['contract']['id'];
                $days=count($allocation['days']);
                $calculation=VariableExpensePartTwo::allocate($rules,$supplierSources,$daysUsed,$days,30,$name);
                $daysUsed+=$days;
                $allocation['total']=$room['total'];
                $allocation['needs']=$calculation['needs'];
                if (isset($room['area_review'])) $allocation['needs'][]=$room['area_review'];
                $allocation['line_allocations']=$calculation['lines'];
                $allocation['explanation']=$calculation['explanation'];
                $allocation['allocated_total']=$allocation['needs'] ? null : VariableExpensePartTwo::sum($calculation['lines'],true);
                foreach ($calculation['lines'] as $entry) {
                    $key=$entry['provider'].':'.$entry['key'];
                    $accountShares[$id][$name][$key] ??= ['provider'=>$entry['provider'],'account'=>$entry['account'],'amount'=>'0.00'];
                    $accountShares[$id][$name][$key]['amount']=bcadd($accountShares[$id][$name][$key]['amount'],
                        bcadd($entry['amount'],$entry['correction'],2),2);
                }
                $groups[$id]['contract']=$allocation['contract'];
                $groups[$id]['rooms'][$name]=$allocation;
                $resolved[]=$allocation;
            }
            if ($resolved) $room['allocations']=$resolved;
            elseif (isset($room['area_review'])) $room['reason']=$room['area_review'];
            $room['needs']=$full['needs'];
            $rooms[$name]=$room;
            $summary[$room['occupancy']]++;
            if ($room['occupancy']!=='check') {
                $vacancy=VariableExpensePartTwo::allocate($rules,$supplierSources,$daysUsed,30-$daysUsed,30,$name);
                $summary['noncompensated_total']=bcadd($summary['noncompensated_total'],
                    VariableExpensePartTwo::sum($vacancy['lines'],true),2);
            }
        }
        foreach ($rooms as $room) {
            if ($room['occupancy']!=='check') continue;
            foreach ($room['contract_ids'] as $id) {
                if (isset($groups[$id])) $groups[$id]['conflicts'][]=$room['name'];
            }
        }
        $billing=YakovlevSandbox::expenseSettings($scope)['billing'] ?? [];
        $preview=YakovlevSandbox::expensePreviewSettings($scope)['billing'] ?? [];
        $catalog=[];
        foreach ([...array_values($billing),...array_values($preview)] as $profile) {
            $catalog+=VariableExpenseInvoiceLines::templates($profile);
        }
        $saved=$db->prepare('SELECT source_key,fact_json FROM rental_facts WHERE namespace=? AND operative=1 AND source_key LIKE ?');
        $saved->execute([$scope->namespace(self::NS),$month.':%']);
        $facts=$saved->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($groups as $id=>&$group) {
            $group+=['conflicts'=>[],'type'=>$scope->value];
            $group['needs']=array_values(array_unique(array_merge(...array_column($group['rooms'],'needs'))));
            $group['ready']=!$group['conflicts'] && !$group['needs'];
            $group['supplier_total']=$group['compensation_total']=null;
            $basis=$group['rooms'];
            $byRoom=[];
            foreach ($basis as $name=>&$snapshot) {
                foreach ($snapshot['explanation'] as &$item) unset($item['source']['payable']);
                unset($item);
                foreach ($snapshot['sources'] as &$source) unset($source['payable']);
                unset($source);
                $byRoom[$name]=$snapshot['line_allocations'];
            }
            unset($snapshot);
            $group['invoice_format_problem']=VariableExpensePartTwo::invoiceTariffProblem($byRoom,$month);
            $group['basis']=hash('sha256',Importer::canonicalJson([$scope->value,$month,$basis,$group['conflicts']]));
            $key=$month.':'.$id;
            $group['saved']=Importer::decodeExact($facts[$key] ?? '{}');
            if (array_intersect_key($affectedRevisions,$group['rooms'])) {
                $group['effective_review_basis']=self::effectiveReviewBasis($scope,$month,$basis,$group['conflicts']);
                $group['rule_review']=($group['saved']['review_basis'] ?? '')!==$group['basis']
                    && ($group['saved']['effective_review_basis'] ?? '')!==$group['effective_review_basis'];
            }
            unset($facts[$key]);
            if ($group['ready']) {
                $sum=static fn(array $rows,string $field): string => array_reduce($rows,
                    static fn(string $total,array $row): string => bcadd($total,$row[$field],2),'0.00');
                $group['supplier_total']=$sum($group['rooms'],'total');
                $group['compensation_total']=$sum($group['rooms'],'allocated_total');
                $group['calculated_gross']='0.00';
                foreach ($byRoom as $lines) foreach ($lines as $line) {
                    $group['calculated_gross']=bcadd($group['calculated_gross'],$line['gross'],2);
                }
                $group['manual_pdf']=($billing[$id]['manual_pdf'] ?? false)===true;
                $profiles=['preview'=>$preview[$id] ?? [],'invoice'=>$billing[$id] ?? []];
                $group['invoice_profile_missing']=!$profiles['invoice'];
                if (!$profiles['preview'] && !$profiles['invoice'] && $catalog && $group['invoice_format_problem']===null) {
                    $profiles['estimate']=['lines'=>array_values($catalog)];
                }
                foreach ($profiles as $kind=>$profile) {
                    if (!$profile) continue;
                    try {
                        $limit=VariableExpenseInvoiceLines::roundingLimit($group['contract'],$group['rooms'],$scope);
                        $quote=VariableExpensePartTwo::pricing($byRoom,VariableExpenseInvoiceLines::templates($profile),$catalog,$limit,$month);
                        if ($kind==='estimate') {
                            $group['estimate_rounding']=$quote['rounding'];
                            continue;
                        }
                        foreach ($quote as $field=>$value) $group[$kind.'_'.$field]=$value;
                        if (!$quote['rounding']['allowed']) $group[$kind.'_calculation_failed']=true;
                    } catch (RuntimeException $error) {
                        if ($kind==='estimate') continue;
                        $group[$kind.'_calculation_failed']=true;
                        $group[$kind.'_problem']=$error->getMessage();
                    }
                }
            }
            self::countGroup($summary,$group);
        }
        unset($group);
        foreach ($facts as $key=>$json) {
            $fact=Importer::decodeExact($json);
            if (!isset($fact['invoice_number'],$fact['contract'],$fact['rooms'])) continue;
            $groups[(int)substr($key,strlen($month)+1)]=['contract'=>$fact['contract'],'rooms'=>$fact['rooms'],'conflicts'=>[],
                'type'=>$scope->value,'needs'=>[],'ready'=>false,'supplier_total'=>null,'basis'=>'','saved'=>$fact];
            self::countGroup($summary,end($groups));
        }
        foreach (VariableExpenseIssue::current($db,$scope)['jobs'] ?? [] as $id=>$job) {
            if ($job['state']==='rolled_back' || !isset($job['invoice'])) continue;
            if (!isset($groups[$id]) && isset($job['calculation']['contract'],$job['calculation']['rooms'])) {
                $groups[$id]=['contract'=>$job['calculation']['contract'],'rooms'=>$job['calculation']['rooms'],
                    'conflicts'=>[],'type'=>$scope->value,'needs'=>[],'ready'=>false,'supplier_total'=>null,
                    'basis'=>'','saved'=>[]];
            }
            $summary['onec']++;
            if (($job['edo'] ?? '')==='draft') $summary['drafts']++;
            if (($job['edo'] ?? '')==='no_exchange') $summary['without_edo']++;
        }
        return compact('summary','rooms','groups','accountShares','supplierSources','ruleState');
    }

    private static function invoiceProfile(array &$group,array $billing,array $catalog,VariableExpenseInvoiceLines $calculator,
        array $shares,array $adjustments,string $kind): void
    {
        if ($kind==='invoice' && ($billing['manual_pdf'] ?? false)===true) $group['manual_pdf']=true;
        $calculate=(bool)VariableExpenseInvoiceLines::templates($billing);
        if (!$calculate && ($billing['basis'] ?? null)!==$group['basis']) {
            if ($kind==='invoice') $group['invoice_profile_stale']=true;
            return;
        }
        try {
            if ($calculate && !VariableExpenseIssue::roomDays($group,$shares)) {
                $group[$kind.'_total']='0.00';
                return;
            }
            if (!$calculate) {
                $group[$kind.'_total']=OnecMapping::expenseInvoiceTotal($billing['lines'] ?? []);
                return;
            }
            $quote=$calculator->calculate($group,$shares,$adjustments,$billing,$catalog);
            $group[$kind.'_total']=$quote['total'];
            $group[$kind.'_lines']=$quote['lines'];
            $group[$kind.'_rounding']=$quote['rounding'];
            if (!$quote['rounding']['allowed']) $group[$kind.'_calculation_failed']=true;
        } catch (\InvalidArgumentException|RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            $group[$kind.'_calculation_failed']=true;
        }
    }

    private static function effectiveReviewBasis(VariableExpenseScope $scope,string $month,array $rooms,array $conflicts): string
    {
        foreach ($rooms as &$room) {
            $room['line_allocations']=array_map(self::effectiveRuleTerms(...),$room['line_allocations']);
            foreach ($room['explanation'] as &$item) {
                $item['rule']=self::effectiveRuleTerms($item['rule']);
                $item['lines']=array_map(self::effectiveRuleTerms(...),$item['lines']);
            }
            unset($item);
        }
        unset($room);
        return hash('sha256',Importer::canonicalJson([$scope->value,$month,$rooms,$conflicts]));
    }

    private static function effectiveRuleTerms(array $row): array
    {
        unset($row['revision'],$row['reference'],$row['area'],$row['area_override'],$row['manual_percentage']);
        if (($row['mode'] ?? null)==='area') {
            $row['share']=bcdiv($row['numerator'],$row['denominator'],30);
            unset($row['numerator'],$row['denominator']);
        }
        return $row;
    }

    public static function rounding(array $group): ?array
    {
        return $group['invoice_rounding'] ?? $group['preview_rounding'] ?? $group['estimate_rounding'] ?? null;
    }

    private static function expectedAmount(array $group): ?string
    {
        return $group['invoice_total'] ?? $group['preview_total'] ?? $group['amount_with_adjustments'] ?? $group['calculated_gross'] ?? null;
    }

    public static function pricingUnavailable(array $group): bool
    {
        return !empty($group['invoice_calculation_failed'])
            || (!isset($group['invoice_total']) && !empty($group['preview_calculation_failed']));
    }

    private static function prorated(string $amount,int $days,int $monthDays): string
    {
        return bcadd(bcdiv(bcmul($amount,(string)$days,2),(string)$monthDays,3),'0.005',2);
    }

    private static function waterShare(
        array $sources,string $compensation,string $compensated,string $waterCompensated,int $days,int $monthDays
    ): string {
        // Keep the existing contract total and preserve each account's unallocated balance for the next contract.
        $waterAmount = $sources['mosvodokanal']['amount'];
        $waterShare = bcsub(self::prorated($waterAmount,$days,$monthDays),$waterCompensated,2);
        $waterRemaining = bcsub($waterAmount,$waterCompensated,2);
        $pikRemaining = bcsub($sources['pik']['amount'],bcsub($compensated,$waterCompensated,2),2);
        $minimum = bcsub($compensation,$pikRemaining,2);
        if (bccomp($minimum,'0',2)<0) $minimum = '0.00';
        $maximum = bccomp($compensation,$waterRemaining,2)<0 ? $compensation : $waterRemaining;
        if (bccomp($waterShare,$minimum,2)<0) return $minimum;
        return bccomp($waterShare,$maximum,2)>0 ? $maximum : $waterShare;
    }

    private static function countGroup(array &$summary,array $group): void
    {
        $saved = $group['saved'];
        if (!empty($saved['invoice_number'])) {
            $summary['onec']++;
            if (($saved['edo'] ?? '')==='sent') $summary['sent']++;
            if (($saved['edo'] ?? '')==='no_exchange') $summary['without_edo']++;
        }
        $amount = self::confirmedAmount($group);
        if ($amount===null) {
            if (empty($saved['invoice_number'])) {
                $counter=$group['ready'] ? 'needs_pricing' : 'needs_sources';
                $summary[$counter]++;
            }
        } elseif (bccomp($amount,'0',2)>0) {
            $summary['approved']++;
            $summary['approved_total'] = bcadd($summary['approved_total'],$amount,2);
        } else {
            $summary['not_billed']++;
        }
    }

    public static function currentConfirmation(array $group): bool
    {
        $saved = $group['saved'];
        if (!isset($saved['amount']) || ($saved['basis'] ?? null)!==$group['basis']) return false;
        if (isset($saved['invoice_number']) || $saved['amount']==='0.00') return true;
        $expected = self::expectedAmount($group);
        return !self::pricingUnavailable($group)
            && ($expected===null || $saved['amount']===$expected);
    }

    public static function confirmedAmount(array $group): ?string
    {
        $saved = $group['saved'];
        if (isset($saved['invoice_number'])) return self::currentConfirmation($group) ? $saved['amount'] : null;
        if (($group['type'] ?? null)===VariableExpenseScope::Second->value && ($saved['amount'] ?? null)==='0.00') return '0.00';
        if (!$group['ready']) return null;
        if (($saved['amount'] ?? null)==='0.00') return '0.00';
        if (!empty($group['rule_review'])) return null;
        if (self::pricingUnavailable($group)) return null;
        return self::expectedAmount($group) ?? $group['compensation_total'];
    }

    public static function canWithdraw(array $group,array $job): bool
    {
        return ($group['saved']['amount'] ?? null)==='0.00'
            && !isset($group['saved']['invoice_number']) && (!$job || $job['state']==='rolled_back');
    }

    private static function receipts(PDO $db,bool $byNumber=false): array
    {
        $read = $db->query("SELECT d.id,d.provider,d.number,d.document_date,d.amount,d.raw_path,d.raw_sha256,x.account_display,f.id pdf_id,
                f.sha256 pdf_sha,f.private_path pdf_path,f.byte_size pdf_size
            FROM external_documents d JOIN external_document_details x ON x.document_id=d.id
            LEFT JOIN external_files f ON f.id=(SELECT MIN(file.id) FROM external_files file
                WHERE file.document_id=d.id AND file.mime='application/pdf' AND file.provenance IN ('native','original'))
            WHERE (d.provider='pik' AND d.document_date='2026-11-01')
                OR (d.provider='mosvodokanal' AND d.document_date='2026-12-03')");
        $receipts = [];
        foreach ($read->fetchAll() as $row) {
            $receipts[$row['provider']][$row['account_display']][] = $row;
            if ($byNumber && $row['provider']==='mosvodokanal') $receipts['mosvodokanal']['number:'.$row['number']][] = $row;
        }
        return $receipts;
    }

    public static function receipt(string $provider,array $rows,VariableExpenseReceiptPdf $pdfs,?string $verifiedDocument = null): array
    {
        $source = ['provider'=>$provider,'received'=>false,'pdf'=>null,'amount'=>null,'adjustment'=>null,'payable'=>null,'hash'=>null,
            'note'=>'Квитанции за ноябрь пока нет.'];
        if ($verifiedDocument!==null) $rows = array_values(array_filter($rows,static fn(array $row): bool => $row['id']===$verifiedDocument));
        if (!$rows) return $source;
        if (count($rows)!==1) return array_replace($source,['note'=>'Найдено несколько квитанций. Уточните, какая действует.']);
        $row = $rows[0];
        if (!$row['pdf_id']) return array_replace($source,['note'=>'Есть запись о начислениях, нужен PDF квитанции.']);
        $source = array_replace($source,['received'=>true,'pdf'=>$row['pdf_id'],'hash'=>$row['raw_sha256'].':'.$row['pdf_sha'],'document'=>$row['id'],'number'=>$row['number'] ?? null,'date'=>$row['document_date'] ?? null]);
        try {
            if ($provider==='pik') {
                $raw = Importer::decodeExact(Config::store()->read($row['raw_path'],$row['raw_sha256']));
                $record = $raw['fields']['record'] ?? $raw;
                $record = $record['value'] ?? $record;
                // The current charge and correction are separate from the amount payable by the owner.
                $november = ($record['period'] ?? null)===self::MONTH.'-01';
                $amount = $november ? UpdEvidence::money((string)($record['charge'] ?? '')) : null;
                $source['payable'] = $november ? UpdEvidence::money((string)($record['total'] ?? '')) : null;
                $adjustment = (string)($record['charge_correct'] ?? '');
                $magnitude = UpdEvidence::money(ltrim($adjustment,'-'));
                $source['adjustment'] = $magnitude===null || bccomp($magnitude,'0',2)===0 ? null
                    : (str_starts_with($adjustment,'-') ? '-' : '').$magnitude;
            } else {
                // In the archived Mosvodokanal record, amount is the current period charge, including supplier VAT.
                $amount = UpdEvidence::money($row['amount']);
                if ($amount!==null) {
                    try {
                          $verified = MosvodokanalReceiptAmounts::archived($row,$amount,$pdfs);
                    } catch (RuntimeException) {
                        $verified = null;
                    }
                    if ($verified!==null) {
                        $amount = $verified['amount'] ?? $amount;
                        $source['adjustment'] = $verified['adjustment'] ?? null;
                        $source['payable'] = $verified['payable'];
                    }
                }
            }
        } catch (RuntimeException|\JsonException) {
            $amount = null;
        }
        return array_replace($source,['amount'=>$amount,'note'=>$amount===null ? 'Проверьте начисление в квитанции.' : 'Квитанция получена.']);
    }

    private static function leases(PDO $db,array $objectIds,string $first,string $last,bool $confirmedTermination=false): array
    {
        if (!$objectIds) return [];
        $slots = implode(',',array_fill(0,count($objectIds),'?'));
        $physical = ContractOccupancy::contractPredicate('co');
        $query = $db->prepare("SELECT co.object_id,c.id,c.number,c.party_id,c.status,c.signed,c.version,c.finish_date,p.name tenant,
                GREATEST(COALESCE(t.start_date,c.start_date),COALESCE(t.effective_date,'1000-01-01')) starts,
                LEAST(COALESCE(t.end_date,c.end_date,'9999-12-31'),COALESCE(t.superseded_on,'9999-12-31'),
                    COALESCE(c.return_confirmed,'9999-12-31'),
                    COALESCE(DATE_SUB(JSON_UNQUOTE(JSON_EXTRACT(c.source_json,CONCAT('$.ownerConfirmedPhysicalRelease.\"',co.object_id,'\".effective_on'))),INTERVAL 1 DAY),
                        '9999-12-31')) ends
            FROM contract_objects co JOIN contracts c ON c.id=co.contract_id JOIN parties p ON p.id=c.party_id
            LEFT JOIN contract_terms t ON t.contract_id=c.id AND t.object_id=co.object_id
            WHERE co.object_id IN ($slots) AND $physical AND c.status IN ('active','reconciling','closed','ended')
            HAVING (starts IS NULL OR starts<=?) AND ends>=? AND (starts IS NULL OR starts<=ends)
            ORDER BY co.object_id,starts,c.id,t.id");
        $query->execute([...$objectIds,$last,$first]);
        $leases = [];
        $limits=[];
        foreach ($query->fetchAll() as $row) {
            if ($confirmedTermination && $row['finish_date']!==null && in_array($row['status'],['reconciling','closed','ended'],true)) {
                $id=(int)$row['id'];
                if (!array_key_exists($id,$limits)) {
                    $limits[$id]=null;
                    $basis=FinalSettlement::read($db,$id);
                    $approvals=FinalReview::approvals($db,$id);
                    if (FinalReview::current($db,$row,'legal',$approvals['legal'] ?? null)) {
                        $limits[$id]=min($row['finish_date'],$basis['timeline']['last_payable_day'] ?? $row['finish_date']);
                    }
                }
                if ($limits[$id]!==null) $row['ends']=min($row['ends'],$limits[$id]);
                if ($row['ends']<$first || ($row['starts']!==null && $row['ends']<$row['starts'])) continue;
            }
            $leases[$row['object_id']][]=$row;
        }
        return $leases;
    }

    private static function ttkNovemberPeriods(PDO $db,int $objectId,array $periods): array
    {
        // Confirmed by the owner from the accountant's letter of 04.12.2026.
        // These dates apply to variable expenses for this office in November only.
        $physical = ContractOccupancy::contractPredicate('co');
        $read = $db->prepare("SELECT c.id,c.number,c.party_id,c.status,c.signed,c.version,p.name tenant
            FROM contract_objects co JOIN contracts c ON c.id=co.contract_id JOIN parties p ON p.id=c.party_id
            WHERE co.object_id=? AND $physical AND c.status IN ('active','reconciling','closed','ended')
                AND ((c.number='140' AND p.inn='9725050020') OR (c.number='162' AND p.inn='9728162187'))
            ORDER BY c.number");
        $read->execute([$objectId]);
        $matched = $read->fetchAll();
        if (array_column($matched,'number')!==['140','162']) {
            foreach ($matched as $contract) $periods[] = $contract+['starts'=>null];
            $periods[] = ['id'=>0,'starts'=>null];
            return $periods;
        }
        $matchedIds = array_column($matched,'id');
        $periods = array_values(array_filter($periods,static fn(array $period): bool => !in_array($period['id'],$matchedIds,true)));
        $periods[] = $matched[0]+['starts'=>'2026-11-01','ends'=>'2026-11-04'];
        $periods[] = $matched[1]+['starts'=>'2026-11-05','ends'=>'2026-11-30'];
        return $periods;
    }

    private static function splitRoom(array $room,?array $object,array $periods,string $first,string $last): array
    {
        if (!$object || count($room['contract_ids'])<2 || in_array(null,array_column($periods,'starts'),true)) return [];
        $byContract = [];
        foreach ($periods as $period) $byContract[$period['id']][] = $period;
        $allocations = $occupiedDays = [];
        foreach ($byContract as $contractPeriods) {
            $allocation = self::room($room['name'],$object,$room['sources'],$contractPeriods,$first,$last);
            if (!$allocation['contract'] || array_intersect($occupiedDays,$allocation['days'])) return [];
            $occupiedDays = array_merge($occupiedDays,$allocation['days']);
            $allocations[] = $allocation;
        }
        usort($allocations,static fn(array $a,array $b): int => $a['days'][0]<=>$b['days'][0]);
        return $allocations;
    }

    private static function room(string $name,?array $object,array $sources,array $periods,string $first,string $last): array
    {
        $area = $object['area'] ?? null;
        $total = null;
        if (isset($sources['pik']['amount'],$sources['mosvodokanal']['amount'])) {
            $total = bcadd($sources['pik']['amount'],$sources['mosvodokanal']['amount'],2);
        }
        $occupancy = 'vacant';
        $reason = 'В ноябре нет действовавшего договора аренды.';
        $contract = null;
        $days = [];
        $contractIds = array_values(array_unique(array_map('intval',array_column($periods,'id'))));
        if (!$object || $area===null || bccomp((string)$area,'0',4)<=0) {
            $occupancy = 'check';
            $reason = 'Проверьте привязку помещения и его площадь в ERP.';
        } elseif (count($contractIds)>1 || ($periods && in_array(null,array_column($periods,'starts'),true))) {
            $occupancy = 'check';
            $reason = 'Уточните, по какому договору и за какие дни выставлять счёт.';
        } elseif ($periods) {
            $occupancy = 'rented';
            $reason = '';
            $contract = array_intersect_key($periods[0],array_flip(['id','number','tenant','party_id','status','signed','version']));
            foreach ($periods as $period) {
                $start = (int)substr(max($first,$period['starts']),-2);
                $end = (int)substr(min($last,$period['ends']),-2);
                foreach (range($start,$end) as $day) $days[$day] = $day;
            }
            sort($days);
        }
        return compact('name','area','sources','total','occupancy','reason','contract','days')+['contract_ids'=>$contractIds];
    }

    public static function save(PDO $db,array $actor,string $action,array $input): array
    {
        $scope = VariableExpenseScope::fromInput($input['type'] ?? null);
        $month = UpdRegister::month($input['month'] ?? '');
        $group = self::registry($db,$month,$scope)['groups'][(int)($input['id'] ?? 0)] ?? null;
        if (!$group || !hash_equals($group['basis'],(string)($input['basis'] ?? ''))) {
            throw new RuntimeException('Данные сверки изменились. Откройте расчёт заново.',409);
        }
        $job=VariableExpenseIssue::current($db,$scope)['jobs'][(int)$group['contract']['id']] ?? [];
        if ($job && $job['state']!=='rolled_back') throw new RuntimeException('Счёт в очереди выпуска. Сначала завершите выпуск или откат.',409);
        $saved = $group['saved'];
        if ((int)($input['version'] ?? 0)!==($saved['version'] ?? 0)) {
            throw new RuntimeException('Решение уже обновили. Откройте расчёт заново.',409);
        }
        $event=[];
        if ($action===self::WITHDRAW) {
            if (!self::canWithdraw($group,$job)) {
                throw new RuntimeException('Снять исключение можно до оформления счёта в 1С.',409);
            }
            $event['previous_amount']=$saved['amount'];
            $saved=['basis'=>$group['basis']];
            $message='Исключение из выпуска снято.';
        } elseif ($action===self::EXCLUDE) {
            if ($scope!==VariableExpenseScope::Second || !$group['ready'] || !empty($group['invoice_format_problem'])
                || isset($saved['invoice_number']) || $group['basis']==='') {
                throw new RuntimeException('Исключение недоступно для этого счёта.',409);
            }
            $saved=['basis'=>$group['basis'],'amount'=>'0.00','excluded_by'=>(int)$actor['id']];
            $message='Договор исключён из выпуска. Счёт не требуется.';
        } elseif ($action===self::REVIEW) {
            if ($scope!==VariableExpenseScope::Second || empty($group['rule_review']) || !$group['ready']
                || self::pricingUnavailable($group) || isset($saved['invoice_number']) || ($saved['amount'] ?? null)==='0.00') {
                throw new RuntimeException('Подтверждение редакции расчёта недоступно.',409);
            }
            $saved['basis']=$saved['review_basis']=$group['basis'];
            $saved['effective_review_basis']=$group['effective_review_basis'];
            $message='Новая редакция расчёта подтверждена.';
        } else {
            if (!isset($saved['invoice_number'])) {
                $amount = self::confirmedAmount($group);
                if ($amount===null || bccomp($amount,'0',2)<=0) {
                    throw new RuntimeException('Сначала сверьте сумму счёта в расчёте.',409);
                }
                $saved = array_replace($saved,['basis'=>$group['basis'],'amount'=>$amount,
                    'contract'=>$group['contract'],'rooms'=>$group['rooms']]);
            }
            $saved = self::record($db,$actor,$input,$saved,$month);
            $message = 'Отметка бухгалтера сохранена.';
        }
        $saved['version'] = (int)$input['version']+1;
        $key = $month.':'.$group['contract']['id'];
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')->execute([$scope->namespace(self::NS),$key,Importer::json($saved)]);
        Service::event($db,$actor,$action,$message,(int)$group['contract']['id'],[
            'month'=>$month,'type'=>$scope->value,'amount'=>$saved['amount'] ?? null,'basis'=>$saved['basis'],'version'=>$saved['version'],
            'invoice_number'=>$saved['invoice_number'] ?? null,'invoice_date'=>$saved['invoice_date'] ?? null,
            'edo'=>$saved['edo'] ?? null,'edo_reference'=>$saved['edo_reference'] ?? null,
        ]+$event);
        return ['contract_id'=>(int)$group['contract']['id'],'message'=>$message];
    }

    private static function record(PDO $db,array $actor,array $input,array $saved,string $month): array
    {
        if (!isset($saved['invoice_number'])) {
            $number = trim((string)($input['invoice_number'] ?? ''));
            $date = Service::date((string)($input['invoice_date'] ?? ''));
            if ($number==='' || mb_strlen($number)>80 || $date<$month.'-01' || $date>date('Y-m-d')) {
                throw new RuntimeException('Укажите номер и дату счёта, созданного в 1С.',422);
            }
            $query = $db->prepare("SELECT 1 FROM rental_facts WHERE namespace=? AND operative=1
                AND JSON_UNQUOTE(JSON_EXTRACT(fact_json,'$.invoice_number'))=?
                AND JSON_UNQUOTE(JSON_EXTRACT(fact_json,'$.invoice_date'))=? LIMIT 1");
            $query->execute([self::NS,$number,$date]);
            if ($query->fetchColumn()) throw new RuntimeException('Этот счёт 1С уже указан в реестре переменных расходов.',409);
            $saved += ['invoice_number'=>$number,'invoice_date'=>$date,'recorded_by'=>(int)$actor['id']];
        }
        if (($saved['edo'] ?? '')==='sent') throw new RuntimeException('Отправка этого счёта уже отмечена.',409);
        $status = (string)($input['edo'] ?? '');
        if (!in_array($status,['','sent','no_exchange'],true)) throw new RuntimeException('Укажите результат отправки.',422);
        if ($status==='sent') {
            $reference = trim((string)($input['edo_reference'] ?? ''));
            if ($reference==='' || mb_strlen($reference)>200) throw new RuntimeException('Укажите номер или идентификатор отправки из Диадока.',422);
            $saved['edo_reference'] = $reference;
        }
        $saved['edo'] = $status;
        $saved['edo_recorded_by'] = (int)$actor['id'];
        return $saved;
    }
}
