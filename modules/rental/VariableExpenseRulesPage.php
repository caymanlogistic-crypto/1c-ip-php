<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB,Http,RoleService,View};
use RuntimeException;

final class VariableExpenseRulesPage
{
    private const TITLE='Настройки расчёта';

    public static function route(string $month,string $flag,array $query=[]): string
    {
        return VariableExpensesPage::route($month,$flag,VariableExpenseScope::Second).'&'.http_build_query(['settings'=>1]+$query);
    }

    public static function ruleReturn(string $month,string $flag,string $id,array $input): string
    {
        return self::route($month,$flag,['rule'=>$id]+self::filters($input,'filter_'));
    }

    private static function filters(array $input,string $prefix=''): array
    {
        $office=DirectoryDetails::text($input,$prefix.'office',50);
        $provider=DirectoryDetails::text($input,$prefix.'provider',32);
        return array_filter(['office'=>isset(VariableExpensePartTwo::offices()[$office])?$office:'',
            'provider'=>isset(VariableExpensePartTwo::PROVIDERS[$provider])?$provider:'']);
    }

    private static function registry(string $month,string $flag): string
    {
        return VariableExpensesPage::route($month,$flag,VariableExpenseScope::Second);
    }

    public static function page(string $month,string $flag): string
    {
        VariableExpenseRules::requireManage(Auth::user());
        $db=DB::pdo();
        $state=VariableExpenseRules::read($db,$month);
        $filters=self::filters($_GET);
        $room=$filters['office'] ?? '';
        $provider=$filters['provider'] ?? '';
        $id=(string)($_GET['rule'] ?? '');
        $revision=isset($_GET['revision'])?(int)$_GET['revision']:null;
        $rules=$state['rules'];
        $back=self::link('К реестру',self::registry($month,$flag));
        $period=MonthlyRentReconciliationPage::monthLabel($month).' · часть 2';
        if ($id==='' && $room!=='') $period.=' · офис '.$room;
        $notice=RentalUI::notice();
        $body=View::heading(self::TITLE,$period,actions:$back).$notice;
        if ($month!==VariableExpenses::MONTH) {
            return View::page(self::TITLE,$body.RentalUI::alert('Расчёт за этот месяц ещё не настроен.',''),DocumentSchedulePage::MENU_KEY);
        }
        if ($id!=='') {
            $rule=$rules[$id] ?? throw new RuntimeException('Правило не найдено.',404);
            $history=VariableExpenseRules::history($db,$month,$id);
            if ($revision!==null && $revision!==$rule['revision']) {
                $rule=VariableExpenseRules::defaults()[$id];
                foreach ($history as $entry) if ($entry['after']['revision']===$revision) $rule=$entry['after'];
                if ($revision!==$rule['revision']) throw new RuntimeException('Редакция правила не найдена.',404);
            }
            $ruleList=self::link('К списку правил',self::route($month,$flag,$filters));
            $caption=$period.' · '.self::component($rule);
            if ($revision!==null) $caption.=' · редакция '.$rule['revision'];
            $body=View::heading(VariableExpenseRules::sourceLabel($rule),$caption,actions:$ruleList).$notice;
            if ($revision===null) {
                $body.=self::editor($rule,self::baseFields($month,$flag,$id,$state['version'],VariableExpenseRules::PREVIEW,$filters));
                $body.=self::confirmPrimary($month,$flag,$id,$state['version'],$rule,$filters);
            } else {
                $body.=self::card('<div class="panel-section registry-ui-modal-grid"><p>'.View::e(self::distribution($rule))
                    .'</p>'.self::officeShareTables($rule,false).self::ruleNotes($rule).'</div>',allocation:true);
            }
            if ($history) {
                $entries=[];
                foreach ($history as $entry) {
                    $after=$entry['after'];
                    $entries[]=[View::e((string)$after['revision']),View::e($entry['author'] ?? (string)$entry['actor']),View::e($entry['saved_at']),
                        View::e(self::short($entry['before'])),View::e(self::short($after)),View::e($after['reason']),
                        View::e($after['reference'])];
                }
                $historyTable=Controller::table(['Редакция','Автор','Дата','Прежнее правило','Новое правило','Причина','Основание'],
                    $entries,array_fill(0,7,'text'),inferRowLinks:false,horizontalScroll:true);
                $body.=self::card('<div class="panel-section">'.self::disclosure('История изменений',$historyTable).'</div>');
            }
        } else {
            $tabs=array_map(static fn(string $label): array=>[$label,null],[''=>'Все']+VariableExpensePartTwo::PROVIDERS);
            $body.=Controller::tabs($tabs,$provider,context:[
                'month'=>$month,'type'=>VariableExpenseScope::Second->value,'flag'=>$flag,'settings'=>'1',
            ],parameter:'provider');
            $rows=[];
            foreach ($rules as $id=>$rule) {
                if (($room!=='' && !in_array($room,$rule['offices'],true)) || ($provider!=='' && $rule['provider']!==$provider)) continue;
                $rows[]=[
                    View::e(VariableExpenseRules::sourceLabel($rule)),
                    View::e(self::component($rule)),implode(', ',array_map(
                        static fn(string $label): string=>'<span class="nowrap">'.View::e($label).'</span>',
                        self::officeShares($rule))),
                    View::e(self::distribution($rule)),View::e(MonthlyRentReconciliationPage::monthLabel($month)),
                    View::e((string)$rule['revision']),
                    self::link('Открыть',self::route($month,$flag,['rule'=>$id]+$filters)),
                ];
            }
            $body.=self::card(Controller::table(['Поставщик и основание','Услуга','Офисы и доли','Распределение','Период','Редакция','Действия'],
                $rows,array_fill(0,7,'text'),columnWidths:['account','code','flex','code','code','short','code'],
                inferRowLinks:false,horizontalScroll:true));
        }
        return View::page(self::TITLE,$body,DocumentSchedulePage::MENU_KEY);
    }

    private static function editor(array $rule,string $fields): string
    {
        $officeOptions=[''=>'Выберите офис'];
        $checkboxes='';
        foreach (VariableExpensePartTwo::offices() as $office) {
            $name=$office['name'];
            $officeOptions[$name]=$name;
            $checkboxes.='<label class="registry-ui-checkbox"><input type="checkbox" name="offices[]" value="'.View::e($name).'"'
                .(in_array($name,$rule['offices'],true)?' checked':'').'> '.View::e($name).'</label>';
        }
        $areaMode=$rule['mode']==='area';
        $parameters='<div class="form-grid-3">'
            .DirectoryUi::select('provider','Поставщик',VariableExpensePartTwo::PROVIDERS,$rule['provider'])
            .Controller::input('account','Лицевой счёт или основание',$rule['key'])
            .DirectoryUi::select('mode','Способ распределения',VariableExpenseRules::MODES,$rule['mode'])
            .DirectoryUi::select('kind','Компонент',VariableExpenseRules::KINDS,$rule['kind'])
            .DirectoryUi::select('service','Услуга',VariableExpenseRules::SERVICES,$rule['service']).'</div>'
            .'<fieldset data-rule-mode="area"'.($areaMode?'':' hidden disabled').'><div class="form-grid-3">'
            .Controller::input('base','База, м²',$areaMode?$rule['base']:'')
            .DirectoryUi::select('area_office','Исключение по площади',$officeOptions,'')
            .Controller::input('area','Площадь офиса, м². Пустое поле снимает исключение.','','text',false).'</div></fieldset>'
            .self::ruleNotes($rule);
        return self::card('<form class="panel-section registry-ui-modal-grid" method="post" action="/rental/action" data-variable-expense-rule>'
            .$fields.'<div class="inline-actions"><strong>'.View::e(self::distribution($rule)).'</strong>'
            .self::dialogTrigger('allocation-offices','Состав офисов')
            .self::dialogTrigger('allocation-parameters','Параметры правила').'</div>'
            .self::officeShareTables($rule,true)
            .'<div class="inline-actions"><button class="btn btn-primary" type="submit">Проверить изменения</button></div>'
            .self::editorDialog('allocation-offices','Состав офисов','<div class="registry-ui-checkboxes">'.$checkboxes.'</div>')
            .self::editorDialog('allocation-parameters','Параметры правила',$parameters).'</form>',
            allocation:true);
    }

    private static function dialogTrigger(string $id,string $label): string
    {
        return '<button class="btn btn-secondary" type="button" aria-haspopup="dialog" aria-controls="'.$id
            .'" data-drawer-open>'.View::e($label).'</button>';
    }

    private static function editorDialog(string $id,string $label,string $body): string
    {
        return '<dialog class="modal registry-ui-modal registry-ui-modal--reading ui-detail-card" id="'.$id.'"'
            .' aria-labelledby="'.$id.'-title" data-drawer-reveal-invalid>'
            .'<div class="modal-head"><h2 class="modal-title" id="'.$id.'-title">'.View::e($label).'</h2>'
            .'<button class="modal-close" type="button" aria-label="Закрыть" data-drawer-close>×</button></div>'
            .'<div class="modal-body registry-ui-modal-grid">'.$body.'</div><div class="modal-foot">'
            .'<div class="modal-foot-actions"><button class="btn btn-secondary" type="button" data-drawer-close>Готово</button></div>'
            .'</div></dialog>';
    }

    private static function ruleNotes(array $rule): string
    {
        $areas=self::areaOverrides($rule);
        $notes=$areas===''?'':'<p class="registry-ui-secondary">Исключения по площади · '.View::e($areas).'</p>';
        return $notes.'<p class="registry-ui-secondary">'.View::e($rule['reference'].' · редакция '.$rule['revision']).'</p>';
    }

    private static function disclosure(string $label,string $body): string
    {
        return '<details class="registry-ui-form-disclosure" data-form-disclosure><summary class="btn btn-secondary">'
            .View::e($label).'</summary><div class="registry-ui-form-section">'.$body.'</div></details>';
    }

    private static function officeShareTables(array $rule,bool $editable): string
    {
        $selected=[];
        $available=[];
        foreach (VariableExpensePartTwo::offices() as $office) {
            $name=$office['name'];
            $included=in_array($name,$rule['offices'],true);
            if (!$included && !$editable) continue;
            $row=self::officeShareRow($office,$rule,$included,$editable);
            if ($included) $selected[]=$row;
            else $available[]=$row;
        }
        $split=count($selected)>6;
        $groups=$split?array_chunk($selected,(int)ceil(count($selected)/2)):[$selected];
        foreach ($available as $index=>$row) $groups[$index%count($groups)][]=$row;
        $tables='';
        foreach ($groups as $rows) {
            $tables.='<div class="table-scroll registry-ui-compact-table-scroll">'
                .'<table class="table registry-ui-table registry-ui-compact-table registry-ui-compact-table--allocation">'
                .'<colgroup><col><col><col></colgroup>'
                .'<thead><tr><th scope="col">Офис</th><th scope="col">Доля, %</th><th scope="col">Расчёт</th></tr></thead><tbody>'
                .implode('',$rows).'</tbody></table></div>';
        }
        return $split?'<div class="form-grid-2">'.$tables.'</div>':$tables;
    }

    private static function officeShareRow(array $office,array $rule,bool $included,bool $editable): string
    {
        $name=$office['name'];
        $area=$rule['areas'][$name] ?? $office['area'];
        $manual=$rule['percentages'][$name] ?? null;
        $areaMode=$rule['mode']==='area';
        $source=match($rule['mode']){
            'direct'=>'Весь расход',
            'excluded'=>'Исключение',
            'area'=>$manual===null?'По площади':'Вручную',
        };
        $value=rtrim(self::officePercent($rule,$name,$area),'%');
        $officeLabel=View::e($name);
        $row='<tr data-office-share="'.$officeLabel.'" data-share-area="'.View::e($area)
            .'" data-share-default-area="'.View::e($office['area']).'"'.($included?'':' hidden').'>';
        $row.='<td>'.$officeLabel.'</td>';
        if (!$editable) return $row.'<td>'.View::e($value).'</td><td>'.View::e($source).'</td></tr>';
        return $row.'<td><input class="field-input" type="text" size="8" inputmode="decimal" readonly data-share-value'
            .' aria-label="Доля офиса '.$officeLabel.', %" value="'.View::e($value).'">'
            .'<input type="hidden" name="percentages['.$officeLabel.']" data-share-manual value="'.View::e($manual ?? '').'"'
            .($included && $areaMode?'':' disabled').'></td>'
            .'<td><div class="inline-actions"><span data-share-source>'.View::e($source).'</span>'
            .'<span data-share-reset-wrap'.($areaMode && $manual!==null?'':' hidden').'>'
            .'<button class="btn btn-ghost" type="button" data-share-reset aria-label="Вернуть расчёт по площади для офиса '
            .$officeLabel.'">Сбросить</button></span></div></td></tr>';
    }

    private static function confirmPrimary(string $month,string $flag,string $id,int $version,array $rule,array $filters): string
    {
        if (!in_array($rule['provider'],['mosenergo','ecotechprom'],true) || $rule['mode']==='excluded') return '';
        $db=DB::pdo();
        $archive=VariableExpensePrimary::archive($db,$rule,$month);
        if (!$archive) {
            return $rule['provider']==='ecotechprom'?'':RentalUI::alert(
                'Первичный документ за ноябрь','Загрузите оригинал в архив поставщика.','warning'
            );
        }
        $state=UpdEvidence::fact($db,VariableExpensePrimary::FACT,$month);
        $proof=$state['documents'][VariableExpensePartTwo::sourceId($rule)] ?? [];
        $entries=[''=>'Выберите оригинал'];
        foreach ($archive as $key=>$file) $entries[$key]=$file['document_date'].' · '.$file['number'].' · '.$file['title'];
        $rows=array_map(static fn(array $row): string=>implode(' ',[$row['quantity'],$row['rate'],$row['amount'],$row['correction']]),$proof['rows'] ?? []);
        $fields=self::baseFields($month,$flag,$id,$version,VariableExpensePrimary::SAVE,$filters)
            .self::hidden(['source_version'=>$proof['version'] ?? 0])
            .DirectoryUi::select('pdf','Оригинал первичного документа',$entries,$proof['pdf'] ?? '')
            .'<label>Строки документа, по одной на строку. Укажите объём, тариф, начисление и корректировку через пробел.'
            .'<textarea name="primary_rows" rows="4" required>'.View::e(implode("\n",$rows)).'</textarea></label>'
            .Controller::input('primary_payable','К оплате по документу, ₽',$proof['payable'] ?? '','text',false)
            .Controller::input('primary_reference','Где в документе указан расчётный период',$proof['reference'] ?? '')
            .'<label class="registry-ui-checkbox"><input type="checkbox" name="confirmed_period" value="1" required>'
            .' Подтверждаю начисления за 1–30 ноября 2026 года</label>';
        return self::card('<form class="panel-section registry-ui-modal-grid" method="post" action="/rental/action">'
            .'<h2 class="section-title">Первичный документ за ноябрь</h2>'.$fields
            .'<div><button class="btn btn-primary" type="submit">Подтвердить основание</button></div></form>');
    }

    public static function preview(array $input): string
    {
        VariableExpenseRules::requireManage(Auth::user());
        $month=UpdRegister::month($input['month'] ?? '');
        $flag=(string)($input['flag'] ?? 'all');
        $draft=VariableExpenseRules::draft(DB::pdo(),$month,$input);
        $rows=[];
        foreach ($draft['oldRegistry']['groups']+$draft['newRegistry']['groups'] as $id=>$group) {
            $offices=array_intersect(array_keys($group['rooms']),$draft['offices']);
            if (!$offices) continue;
            $prior=$draft['oldRegistry']['groups'][$id] ?? [];
            $after=$draft['newRegistry']['groups'][$id] ?? [];
            $oldAmount=$prior['invoice_total'] ?? $prior['preview_total'] ?? $prior['calculated_gross'] ?? null;
            $newAmount=$after['invoice_total'] ?? $after['preview_total'] ?? $after['calculated_gross'] ?? null;
            $rows[]=[View::e($group['contract']['tenant'].' · №'.$group['contract']['number']),View::e(implode(', ',$offices)),
                self::amount($oldAmount),self::amount($newAmount),
                $oldAmount===null || $newAmount===null ? View::e(implode(' ',$after['needs'] ?? []))
                    : self::amount(bcsub($newAmount,$oldAmount,2))];
        }
        $old=self::description($draft['old'],$month);
        $next=self::description($draft['next'],$month);
        $comparison=[];
        foreach ($old as $index=>[$label,$before]) $comparison[]=[View::e($label),View::e($before),View::e($next[$index][1])];
        $props=['provider','account','kind','service','mode','base','offices','area_office','area','percentages','reason','reference'];
        $data=array_intersect_key($input,array_fill_keys($props,true));
        if ($draft['next']['mode']!=='area') unset($data['percentages']);
        $data['preview']=VariableExpenseRules::signature($month,$draft['id'],$draft['next']);
        $fields=self::baseFields($month,$flag,$draft['id'],$draft['current']['version'],VariableExpenseRules::SAVE,
            self::filters($input,'filter_')).self::hidden($data);
        $body=View::heading('Проверка изменений',MonthlyRentReconciliationPage::monthLabel($month).' · часть 2')
            .self::card(Controller::table(['Параметр','Прежнее правило','Новое правило'],$comparison,
                ['text','text','text'],columnWidths:['text','flex','flex'],inferRowLinks:false,horizontalScroll:true))
            .self::card(Controller::table(['Арендатор и договор','Офисы','Было с НДС','Станет с НДС','Разница или причина сверки'],
                $rows,['text','text','money','money','text'],columnWidths:['flex','short','money','money','long'],
                inferRowLinks:false,horizontalScroll:true))
            .'<form class="inline-actions" method="post" action="/rental/action">'.$fields
            .self::link('К правилу',self::ruleReturn($month,$flag,$draft['id'],$input))
            .'<button type="submit" class="btn btn-primary">Сохранить</button></form>';
        return View::page('Проверка изменений',$body,DocumentSchedulePage::MENU_KEY);
    }

    public static function chargeSummary(string $month,string $flag,array $rooms,int $id): string
    {
        $rows=[];
        foreach ($rooms as $room) foreach ($room['line_allocations'] ?? [] as $key=>$line) {
            $url=VariableExpensesPage::route($month,$flag,VariableExpenseScope::Second).'&'.http_build_query([
                'contract'=>$id,'explain'=>$room['name'],'charge'=>$key,
            ]);
            $rows[]=[View::e($room['name']),View::e(VariableExpenseRules::SERVICES[$line['service']]),
                View::e(VariableExpensePartTwo::PROVIDERS[$line['provider']].' · '.$line['account']),
                self::amount(bcadd($line['amount'],$line['correction'],2)),self::amount($line['gross']),
                '<a class="btn btn-secondary" href="'.View::e($url).'" data-rental-open="'.View::e($url).'">Как посчитано</a>'];
        }
        return $rows?Controller::table(['Офис','Услуга','Основание','За дни договора без НДС','По основанию с НДС','Действия'],
            $rows,array_fill(0,6,'text'),inferRowLinks:false,horizontalScroll:true):'';
    }

    public static function explain(string $month,string $flag,array $rooms,array $registry,string $back,bool $historical=false,
        ?string $billTotal=null,?string $charge=null): string
    {
        $rows=[];
        $actor=Auth::user();
        $canManage=RoleService::canAdmin($actor);
        $sum='0.00';
        foreach ($rooms as $room) {
            foreach ($room['explanation'] ?? [] as $id=>$item) {
                $rule=$item['rule'];
                $source=$item['source'];
                $sublabel=VariableExpensePartTwo::PROVIDERS[$rule['provider']].' · '.($source['account'] ?? $rule['key']);
                $scale=match($rule['mode']){
                    'direct'=>'Весь расход по этому лицевому счёту',
                    'excluded'=>'Услуга к офису не применяется. 0% · '.$rule['reference'],
                    'area'=>isset($rule['manual_percentage'])
                        ? 'Доля задана вручную · '.str_replace('.',',',$rule['manual_percentage']).'%'
                        : str_replace('.',',',$rule['numerator']).' м² ÷ '.str_replace('.',',',$rule['denominator']).' м² = '
                            .self::percent($rule['numerator'],$rule['denominator']),
                };
                $period=$room['days']?VariableExpensesPage::rentedDays($room['days']).' / 30 дней':'Без аренды · за счёт собственника';
                $doc=self::document($source,$actor,$month);
                $descriptor=View::e($room['name'].' · '.$sublabel).'<br>'.View::e(self::component($rule));
                $distribution=View::e($scale).'<br>'.View::e($period);
                if ($canManage) {
                    $distribution.='<br>'.self::link('Правило · редакция '.$rule['revision'],self::route($month,$flag,
                        array_filter(['rule'=>$id,'office'=>$room['name']])+($historical?['revision'=>$rule['revision']]:[])));
                }
                if (!$item['lines'] && $charge===null) {
                    $rows[]=[$descriptor,$doc,$distribution,'—','—','—',
                        $rule['mode']==='excluded'?'0,00 ₽':View::e($source['note'] ?? 'Нет начисления этой услуги.')];
                }
                foreach ($item['lines'] as $line) {
                    if ($charge!==null && $charge!==($line['source_line'] ?? null)) continue;
                    $charges=self::amount($line['source_amount']);
                    if ($rule['provider']==='mosenergo') {
                        $decimal=static fn(string $number):string=>str_replace('.',',',rtrim(rtrim($number,'0'),'.'));
                        if (isset($line['source_amount_without_supplier_vat'])) $charges.=' с НДС поставщика 22%';
                        $charges.='<br>'.View::e($decimal(bcadd($line['quantity'],'0',6)).' кВт·ч × '
                            .$decimal(bcadd($line['rate'],'0',6)).' ₽/кВт·ч'
                            .(isset($line['source_amount_without_supplier_vat'])?' без НДС поставщика':''));
                    }
                    if (bccomp($line['source_correction'],'0',2)!==0) $charges.='<br>Корректировка '.self::amount($line['source_correction']);
                    $net=bcadd($line['amount'],$line['correction'],2);
                    if ($room['days']) $sum=bcadd($sum,$line['gross'],2);
                    $rows[]=[$descriptor.'<br><strong>'.View::e(VariableExpenseRules::SERVICES[$line['service']]).'</strong>',
                        $doc.'<br>'.$charges,$distribution,self::amount($line['allocated_month']),
                        $room['days']?self::amount($net):'За счёт собственника',
                        $room['days']?self::amount($line['vat']):'—',$room['days']?self::amount($line['gross']):'—'];
                }
            }
        }
        if (!$rows) throw new RuntimeException('Объяснение этой строки не найдено.',404);
        $body=Controller::table(['Офис, источник и услуга','Первичный документ и начисление','Правило и дни','За полный месяц',
            'За дни договора без НДС','НДС 5%','По основанию с НДС'],$rows,array_fill(0,7,'text'),inferRowLinks:false,horizontalScroll:true);
        if ($rows && array_filter($rooms,static fn(array $room): bool=> (bool)$room['days'])) {
            $body.='<p>Начисления с НДС по указанным основаниям · '.self::amount($sum).'</p>';
        }
        if ($billTotal!==null) $body.='<p>Всего по счёту с НДС · '.self::amount($billTotal).'</p>';
        if (!$historical) $body.=self::shares($rooms,$registry);
        return RentalUI::reviewModal('Как посчитано · '.MonthlyRentReconciliationPage::monthLabel($month),$body,'',
            DocumentSchedulePage::MENU_KEY,closeLabel:'Закрыть',returnUrl:$back,fullWidth:true);
    }

    private static function shares(array $rooms,array $registry): string
    {
        $forRoom=[];
        foreach ($rooms as $room) foreach ($room['explanation'] ?? [] as $id=>$item) {
            if ($item['rule']['mode']==='area') $forRoom[$id]=$item['rule'];
        }
        $rows=[];
        foreach ($forRoom as $id=>$rule) {
            $numerator=$owner='0';
            $allocated='0.00';
            foreach ($registry['rooms'] as $room) {
                $item=$room['explanation'][$id] ?? null;
                if ($item===null) continue;
                $area=$item['rule']['numerator'];
                $numerator=bcadd($numerator,$area,8);
                $owner=bcadd($owner,bcdiv(bcmul($area,(string)(30-count($room['days'])),8),'30',8),8);
                $allocated=bcadd($allocated,VariableExpensePartTwo::sum($item['lines']),2);
            }
            $sourceTotal=$registry['supplierSources'][VariableExpensePartTwo::sourceId($rule)]['rows'] ?? null;
            $difference=null;
            if ($sourceTotal!==null) {
                $filter=static fn(array $line): bool => (($rule['kind']==='water')===in_array($line['service'],VariableExpensePartTwo::WATER_SERVICES,true))
                    && ($rule['service']==='' || $rule['service']===$line['service']);
                $difference=bcsub($allocated,VariableExpensePartTwo::sum(array_filter($sourceTotal,$filter)),2);
            }
            $rows[]=[View::e(VariableExpenseRules::sourceLabel($rule)),View::e(self::component($rule)),
                self::percent($numerator,$rule['denominator']),self::percent($owner,$rule['denominator']),self::amount($difference)];
        }
        return $rows?Controller::table(['Общий источник','Компонент','Сумма долей','Доля собственника за дни простоя','Разница с начислением'],
            $rows,array_fill(0,5,'text'),inferRowLinks:false,horizontalScroll:true):'';
    }

    private static function document(?array $source,?array $actor,string $month): string
    {
        if (!$source) return '—';
        $name=View::e((!empty($source['original']) ? 'УПД № ' : '')
            .($source['number'] ?? $source['account']).' · '.($source['date'] ?? $month));
        $provider=$source['provider']==='ecotechprom'?'diadoc':$source['provider'];
        if ((!empty($source['pdf']) || !empty($source['original'])) && $actor && Auth::canFor($actor,'integrations.read')
            && (empty($actor['grants_configured']) || \App\PagePolicy::level('connections.'.$provider,$actor)>=1)) {
            $url=!empty($source['original']) ? '/connections/diadoc?'.http_build_query(['document'=>$source['document']])
                : '/integrations/file?'.http_build_query(['provider'=>$provider,'id'=>$source['pdf'],'preview'=>1]);
            $name='<a href="'.View::e($url)
                .'" target="_blank" rel="noopener">'.$name.'</a>';
        }
        if (($source['payable'] ?? null)!==null) $name.='<br>К оплате поставщику '.self::amount($source['payable']);
        return $name;
    }

    private static function description(array $rule,string $month): array
    {
        return [
            ['Период',MonthlyRentReconciliationPage::monthLabel($month)],['Поставщик и основание',VariableExpenseRules::sourceLabel($rule)],
            ['Услуга',self::component($rule)],['Офисы',implode(', ',$rule['offices'])],['Распределение',self::distribution($rule)],
            ['Расчётная площадь',$rule['mode']==='area'?(self::areaOverrides($rule) ?: 'По исходной схеме'):'—'],
            ['Коэффициенты',implode('; ',self::officeShares($rule))],
            ['Основание правила',$rule['reference']],['Редакция',(string)$rule['revision']],
        ];
    }

    private static function areaOverrides(array $rule): string
    {
        $areas=[];
        foreach ($rule['areas'] as $office=>$area) $areas[]=$office.' · '.str_replace('.',',',$area).' м²';
        return implode('; ',$areas);
    }

    private static function officeShares(array $rule): array
    {
        $positions=VariableExpensePartTwo::offices();
        $labels=[];
        foreach ($rule['offices'] as $name) {
            $area=$rule['areas'][$name] ?? $positions[$name]['area'];
            $labels[]=$name.' · '.self::officePercent($rule,$name,$area);
        }
        return $labels;
    }

    private static function officePercent(array $rule,string $office,string $area): string
    {
        $override=$rule['percentages'][$office] ?? null;
        return match($rule['mode']){
            'area'=>$override===null?self::percent($area,$rule['base']):str_replace('.',',',$override).'%',
            'direct'=>'100%',
            'excluded'=>'0%',
        };
    }

    private static function component(array $rule): string
    {
        return VariableExpenseRules::KINDS[$rule['kind']].($rule['service']!==''?' · '.VariableExpenseRules::SERVICES[$rule['service']]:'');
    }

    private static function distribution(array $rule): string
    {
        return VariableExpenseRules::MODES[$rule['mode']].' · '.match($rule['mode']){
            'area'=>str_replace('.',',',$rule['base']).' м²'.(!empty($rule['percentages'])?' · ручные доли':''),
            'direct'=>'100%',
            'excluded'=>'0%',
        };
    }

    private static function short(array $rule): string
    {
        return VariableExpenseRules::sourceLabel($rule).' · '.self::component($rule).' · '.self::distribution($rule)
            .' · '.implode(', ',self::officeShares($rule));
    }

    private static function baseFields(string $month,string $flag,string $id,int $version,string $action,array $filters): string
    {
        return self::hidden(['_csrf'=>Http::csrf(),'command_key'=>bin2hex(random_bytes(16)),'action'=>$action,
            'month'=>$month,'flag'=>$flag,'type'=>VariableExpenseScope::Second->value,'rule'=>$id,'version'=>$version,
            'filter_office'=>$filters['office'] ?? '', 'filter_provider'=>$filters['provider'] ?? '']);
    }

    private static function hidden(array $values): string
    {
        $html='';
        foreach ($values as $key=>$value) foreach ((array)$value as $index=>$item) {
            $name=$key.(is_array($value)?'['.(array_is_list($value)?'':$index).']':'');
            $html.='<input type="hidden" name="'.View::e($name).'" value="'.View::e((string)$item).'">';
        }
        return $html;
    }

    private static function percent(string $numerator,string $denominator): string
    {
        if ($denominator==='0') return '—';
        return str_replace('.',',',bcadd(bcdiv(bcmul($numerator,'100',10),$denominator,10),'0.005',2)).'%';
    }

    private static function amount(?string $value): string
    {
        return $value===null?'—':Controller::money($value);
    }

    private static function card(string $body,bool $allocation=false): string
    {
        return '<section class="table-card registry-ui-card registry-ui-card--full-width'
            .($allocation?' registry-ui-allocation-card':'').'">'.$body.'</section>';
    }

    private static function link(string $label,string $url): string
    {
        return '<a class="btn btn-secondary" href="'.View::e($url).'">'.View::e($label).'</a>';
    }

}
