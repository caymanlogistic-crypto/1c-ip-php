<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth, DB, Http, PagePolicy, RoleService, View};
use Modules\Integrations\{PageView as ConnectionPage,Support,YakovlevSandbox,YakovlevTestProgress};
use RuntimeException;

final class VariableExpensesPage
{
    private const ISSUE_SCRIPT='variable-expense-issue.js?v=2';
    private const MANUAL_PDF='PDF счёта из 1С передать вручную.';
    private const TABS = ['all'=>'Все','rented'=>'Компенсируемые','vacant'=>'Некомпенсируемые','check'=>'Нужно проверить'];
    private const PROVIDERS = ['pik'=>'ПИК Комфорт','mosvodokanal'=>'Мосводоканал','mosenergo'=>'Мосэнергосбыт','ecotechprom'=>'Экотехпром'];

    private function __construct(private VariableExpenseScope $scope) {}

    public static function route(string $month,string $flag = 'all',VariableExpenseScope $scope=VariableExpenseScope::First): string
    {
        $route = DocumentSchedulePage::route($month,$scope->value);
        return isset(self::TABS[$flag]) && $flag!=='all' ? $route.'&flag='.$flag : $route;
    }

    public static function scheduleStatus(array $summary): string
    {
        if (!$summary['expected']) return 'Расчёт за этот месяц ещё не настроен.';
        return '<div>'.self::receiptCount($summary).'</div>'
            .'<div>'.self::TABS['rented'].' <strong>'.$summary['rented'].'</strong> · '
                .self::TABS['vacant'].' <strong>'.$summary['vacant'].'</strong></div>'
            .($summary['check'] ? '<div>Нужно проверить занятость <strong>'.$summary['check'].'</strong></div>' : '')
            .($summary['needs_sources'] ? '<div>Нужно уточнить данные по договорам <strong>'.$summary['needs_sources'].'</strong></div>' : '')
            .($summary['needs_pricing'] ? '<div>Договоров на сверке строк счёта <strong>'.$summary['needs_pricing'].'</strong></div>' : '')
            .($summary['approved'] ? '<div>Рассчитано счетов <strong>'.$summary['approved'].'</strong></div>' : '')
            .($summary['onec'] ? '<div>Оформлено в 1С <strong>'.$summary['onec'].'</strong> · черновики Диадока <strong>'
                .$summary['drafts'].'</strong> · отправлено в ЭДО <strong>'.$summary['sent'].'</strong></div>' : '');
    }

    public static function page(string $month,VariableExpenseScope $scope=VariableExpenseScope::First): string
    {
        RegularInvoice::requireAccess(1);
        return (new self($scope))->render($month);
    }

    private function render(string $month): string
    {
        $flag = $_GET['flag'] ?? 'all';
        if (!is_string($flag) || !isset(self::TABS[$flag])) $flag = 'all';
        $export = ($_GET['export'] ?? null)==='xlsx';
        if ($export && ($this->scope!==VariableExpenseScope::Second || $month!==VariableExpenses::MONTH)) {
            throw new RuntimeException('Расчёт для выгрузки не найден.',404);
        }
        if (!$export && $this->scope===VariableExpenseScope::Second && ($_GET['settings'] ?? null)==='1') {
            return VariableExpenseRulesPage::page($month,$flag);
        }
        $registry = VariableExpenses::registry(DB::pdo(),$month,$this->scope);
        $batch=$month===VariableExpenses::MONTH ? VariableExpenseIssue::current(DB::pdo(),$this->scope) : [];
        $jobs=$batch['jobs'] ?? [];
        $settings=$month===VariableExpenses::MONTH ? YakovlevSandbox::expenseSettings($this->scope) : [];
        $ready=$settings ? VariableExpenseIssue::selection(
            array_intersect_key($registry['groups'],$settings['billing']),$jobs,'mass') : [];
        if ($export) {
            if (!$registry['summary']['expected']) {
                throw new RuntimeException('Расчёт для выгрузки не найден.',404);
            }
            $workbook=VariableExpensePartTwoExcel::build($registry,$month,$batch,$ready);
            $filename='Переменные расходы, часть 2 — '.$month.'.xlsx';
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header("Content-Disposition: attachment; filename=variable-expenses-part-2-".$month.".xlsx; filename*=UTF-8''".rawurlencode($filename));
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            return $workbook;
        }
        if (($_GET['report'] ?? null)==='1') return VariableExpenseReportPage::page($month,$registry,$this->scope);
        $busy=in_array($batch['state'] ?? '',['starting','running'],true) && VariableExpenseIssue::busy(DB::pdo(),$batch);
        $targets=$batch['targets'] ?? [];
        $rollingBack=($batch['rollback'] ?? false) ? array_fill_keys($targets,true) : [];
        $displayJobs=$jobs;
        if ($busy) {
            foreach ($targets as $id) {
                if (isset($jobs[$id]) && ($jobs[$id]['progress']['batch'] ?? null)!==$batch['key']) {
                    $displayJobs[$id]['state']='queued';
                }
            }
        }
        $previewSettings=$month===VariableExpenses::MONTH ? YakovlevSandbox::expensePreviewSettings($this->scope) : [];
        $issueEnabled=(bool)$settings;
        $trialContract=$settings['trial_contract'] ?? null;
        $canManage=self::canIssue();
        $updEnabled=$issueEnabled && $trialContract===null;
        $updBatch=$canManage && $month===VariableExpenses::MONTH ? VariableExpenseUpd::current(DB::pdo(),$this->scope) : [];
        $updBusy=in_array($updBatch['state'] ?? '',['starting','running'],true) && VariableExpenseIssue::busy(DB::pdo(),$updBatch);
        $canUseIssueProfile=static fn(int $id): bool => isset($settings['billing'][$id]) && ($trialContract===null || $trialContract===$id);
        $controlJobs=$trialContract===null ? $displayJobs : array_intersect_key($displayJobs,[$trialContract=>true]);
        if ($this->scope===VariableExpenseScope::Second && isset($_GET['explain'])) {
            $id=(int)($_GET['contract'] ?? 0);
            $job=$jobs[$id] ?? [];
            $historical=($job['state'] ?? '')!=='rolled_back' && isset($job['invoice'],$job['calculation']['rooms']);
            $group=$registry['groups'][$id] ?? [];
            $name=(string)$_GET['explain'];
            $available=$historical?$job['calculation']['rooms']:($id?($group['rooms'] ?? []):$registry['rooms']);
            if ($name!=='all') $available=array_intersect_key($available,[$name=>true]);
            if (!$available) throw new RuntimeException('Объяснение расчёта не найдено.',404);
            $back=self::route($month,$flag,$this->scope).($id?'&contract='.$id:'');
            $billTotal=$historical?$job['calculation']['amount']:($group['invoice_total'] ?? $group['preview_total'] ?? null);
            return VariableExpenseRulesPage::explain($month,$flag,$available,$registry,$back,$historical,$billTotal,
                isset($_GET['charge'])?(string)$_GET['charge']:null);
        }
        if (($_GET['issue_status'] ?? null)==='1') {
            if (!$canManage) throw new RuntimeException('Действие недоступно для этой роли.',403);
            header('Cache-Control: no-store');
            $statuses=$customerCharges=$rowActions=[];
            foreach ($registry['groups'] as $id=>$group) {
                $job = $jobs[$id] ?? [];
                $rowActions[$id]=$this->rowAction($month,$flag,$group,$job,$previewSettings,$canManage,$canUseIssueProfile($id));
                foreach ($group['rooms'] as $room) {
                    $name = $room['name'];
                    $statuses[$id][$name]=self::status($room,$group,$displayJobs[$id] ?? [],isset($rollingBack[$id]),$busy);
                    $statuses[$id][$name].=self::updRowStatus($job,$updBatch,$updBusy);
                    $customerCharges[$id][$name]=self::customerCharges($registry['accountShares'][$id][$name] ?? [],$group,$job,$room);
                }
            }
            $queue=$this->issueQueue($month,$flag,$registry['groups'],$batch,$controlJobs,$ready,$issueEnabled,$busy,$trialContract,$updBusy);
            Http::json(['busy'=>$busy || $updBusy,'invoiceReady'=>count($ready),'statuses'=>$statuses,'customerCharges'=>$customerCharges,'rowActions'=>$rowActions,
                'toolbar'=>$this->issueToolbar($month,$flag,$issueEnabled,$busy,$batch,$updEnabled,$updBatch,$updBusy),'queue'=>$queue,
                'progress'=>self::operationProgress($batch,$busy),'updQueue'=>$this->updQueue($month,$flag,$registry['groups'],
                    array_intersect_key($jobs,$settings['billing'] ?? []),$updBatch,$updBusy,$busy,$updEnabled),
                'updProgress'=>self::operationProgress($updBatch,$updBusy,true)]);
        }
        if (($_GET['upd_rollback_review'] ?? null)==='1') {
            if (!$canManage || !$updEnabled) throw new RuntimeException('Откат УПД недоступен.',403);
            if ($busy || $updBusy) throw new RuntimeException('Выпуск или откат уже выполняется.',409);
            return $this->updRollbackReview($month,$flag,$updBatch,$registry['groups']);
        }
        if (($_GET['upd'] ?? null)==='1') {
            if (!$canManage || !$updEnabled) throw new RuntimeException('Выпуск УПД недоступен.',403);
            $queue=$this->updQueue($month,$flag,$registry['groups'],array_intersect_key($jobs,$settings['billing']),
                $updBatch,$updBusy,$busy,$updEnabled);
            $showProgress=self::showProgress($updBatch,$updBusy);
            return RentalUI::reviewModal('Выпуск УПД по переменным расходам за ноябрь',
                '<p class="registry-ui-modal-help">'.($this->scope===VariableExpenseScope::Second
                    ? 'Сначала выпустите счёт в 1С. После этого по нему можно оформить УПД.'
                    : 'УПД оформляются по выставленным счетам. Для Р‑СТРОЙ PDF из 1С передаётся вручную.').'</p>'
                .'<div data-expense-upd data-expense-queue="'.View::e(self::route($month,$flag,$this->scope).'&issue_status=1').'" data-version="'.$queue['version'].'"'
                .($showProgress ? ' data-expense-open-progress="'.View::e($updBatch['key']).'"' : '').'>'.$queue['body'].'</div>'
                .YakovlevTestProgress::dialog('variable-expense-upd-progress',queueSummary:true),
                '<div class="inline-actions" data-expense-queue-controls>'.$queue['actions'].'</div>',DocumentSchedulePage::MENU_KEY,
                returnUrl:self::route($month,$flag,$this->scope),fullWidth:true,pageScripts:[self::ISSUE_SCRIPT],
                leadingActions:'<div data-expense-queue-footer>'.$queue['footer'].'</div>');
        }
        if (($_GET['issue'] ?? null)==='1') {
            if (!$canManage) throw new RuntimeException('Действие недоступно для этой роли.',403);
            $queue=$this->issueQueue($month,$flag,$registry['groups'],$batch,$controlJobs,$ready,$issueEnabled,$busy,$trialContract,$updBusy);
            $showProgress=self::showProgress($batch,$busy);
            return RentalUI::reviewModal('Выпуск счетов за ноябрь',
                ($this->scope===VariableExpenseScope::First
                    ? '<p class="registry-ui-modal-help">ERP создаст счета в 1С. При выпуске через Диадок PDF сохранится в черновиках.</p>'
                    : '')
                .'<div data-expense-queue="'.View::e(self::route($month,$flag,$this->scope).'&issue_status=1').'" data-version="'.$queue['version'].'"'
                .($showProgress ? ' data-expense-open-progress="'.View::e($batch['key']).'"' : '').'>'.$queue['body'].'</div>'
                .YakovlevTestProgress::dialog('variable-expense-progress',queueSummary:true),
                '<div class="inline-actions" data-expense-queue-controls>'.$queue['actions'].'</div>',DocumentSchedulePage::MENU_KEY,
                returnUrl:self::route($month,$flag,$this->scope),fullWidth:true,pageScripts:[self::ISSUE_SCRIPT],
                leadingActions:'<div data-expense-queue-footer>'.$queue['footer'].'</div>');
        }
        if (($_GET['rollback_review'] ?? null)==='1' && self::canIssue() && $issueEnabled && !$busy && !$updBusy) {
            if ($this->scope===VariableExpenseScope::Second) {
                $choices='';
                $options=array_filter($controlJobs,static fn(array $job): bool=>$job['state']!=='rolled_back');
                foreach ($options as $id=>$job) {
                    $name=$registry['groups'][$id]['contract']['tenant'] ?? '';
                    $label=$name.' · Договор № '.$job['number'];
                    if (isset($job['invoice']['number'])) $label.=' · Счёт № '.$job['invoice']['number'];
                    $choices.='<div><label class="registry-ui-checkbox"><input type="checkbox" name="invoice_targets[]"'
                        .' form="expense-invoice-rollback" value="'.(int)$id.'"'.(count($options)===1?' checked':'')
                        .'> '.View::e($label).'</label></div>';
                }
                $actions=$this->issueForm($month,$flag,$batch,VariableExpenseIssue::ROLLBACK,'Откатить выбранные счета');
                return RentalUI::reviewModal('Откат счетов за ноябрь','<p>Выберите счета для отката.</p>'.$choices,
                    $actions,DocumentSchedulePage::MENU_KEY,closeLabel:'Отмена',returnUrl:self::route($month,$flag,$this->scope).'&issue=1');
            }
            $actions=$this->issueForm($month,$flag,$batch,VariableExpenseIssue::ROLLBACK,'Подтвердить полный откат');
            return RentalUI::reviewModal('Откат выпуска за ноябрь',
                '<p>ERP удалит черновики Диадока и отменит проведение и создание счетов, которые выпустила через этот реестр.</p>'
                .'<p>Изменённые и отправленные черновики потребуют ручной сверки.</p>',$actions,DocumentSchedulePage::MENU_KEY,
                closeLabel:'Отмена',returnUrl:self::route($month,$flag,$this->scope).'&issue=1');
        }
        if (isset($_GET['contract'])) {
            $id = (int)$_GET['contract'];
            if (!isset($registry['groups'][$id])) throw new RuntimeException('Расчёт по договору не найден.',404);
            $group=$registry['groups'][$id];
            $job=$jobs[$id] ?? [];
            $previewKind=self::previewKind($group,$previewSettings,$canUseIssueProfile($id));
            $canPreview=$previewKind!==null && self::canPreview($group,$job,$previewKind);
            if (($_GET['invoice_preview'] ?? null)==='1') {
                if (!$canManage) throw new RuntimeException('Действие недоступно для этой роли.',403);
                if (!$canPreview) {
                    throw new RuntimeException(self::previewProblem($group),409);
                }
                self::invoicePreview($id,$group,$registry['accountShares'][$id],$previewKind==='preview' ? $previewSettings : $settings,$previewKind);
            }
            return $this->contract($month,$flag,$group,$job,$canPreview);
        }

        $summary = $registry['summary'];
        $download = $this->scope===VariableExpenseScope::Second && $summary['expected']
            ? '<a class="btn btn-secondary" href="'.View::e(self::route($month,scope:$this->scope).'&export=xlsx').'" download>Скачать Excel</a>'
            : '';
        $back = $download.'<a class="btn btn-secondary" href="'.View::e(VariableExpenseReportPage::route($month,$this->scope)).'">Отчёт</a>'
            .($this->scope===VariableExpenseScope::Second && RoleService::canAdmin(Auth::user())?'<a class="btn btn-secondary" href="'
                .View::e(VariableExpenseRulesPage::route($month,$flag)).'">Настройки расчёта</a>':'')
            .'<a class="btn btn-secondary" href="'.View::e(DocumentSchedulePage::route($month)).'">Вернуться к графику</a>';
        $label = 'Офисы за '.mb_strtolower(MonthlyRentReconciliationPage::monthLabel($month));
        $body = View::heading($this->scope->title(),$label,actions:$back).RentalUI::notice();
        if (!$summary['expected']) {
            $body .= RentalUI::alert('Расчёт за этот месяц ещё не настроен.',
                'Сверка доступна за ноябрь 2026 года.');
            return View::page($this->scope->title(),$body,DocumentSchedulePage::MENU_KEY);
        }
        $items = [];
        foreach (self::TABS as $key=>$name) {
            if ($key==='check' && $this->scope===VariableExpenseScope::Second) $name='Сверка занятости';
            $items[$key]=[$name,$key==='all'?count($registry['rooms']):$summary[$key]];
        }
        $body .= Controller::tabs($items,$flag,context:['month'=>$month,'type'=>$this->scope->value]);
        if ($canManage) {
            $body .= '<div data-expense-issue-status="'.View::e(self::route($month,$flag,$this->scope).'&issue_status=1').'"'
                .' data-watch="'.($busy || $updBusy ? '1' : '0').'">'.$this->issueToolbar($month,$flag,$issueEnabled,$busy,$batch,$updEnabled,$updBatch,$updBusy).'</div>';
        }
        $body .= '<section class="table-card registry-ui-card registry-ui-card--full-width">'
            .'<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'
            .'<span>'.self::receiptCount($summary).'</span>'
            .($this->scope===VariableExpenseScope::Second?'<span>Редакция правил <strong>'.$registry['ruleState']['version'].'</strong></span>':'')
            .'<span>'.($this->scope===VariableExpenseScope::Second?'Предварительный расчёт':'Рассчитано к перевыставлению')
                .' <strong>'.$summary['approved'].'</strong> счетов на <strong>'
                .Controller::money($summary['approved_total']).'</strong></span>'
            .($this->scope===VariableExpenseScope::Second?'<span>Готовы к выпуску <strong data-expense-invoice-ready>'.count($ready).'</strong></span>':'')
            .($summary['needs_sources'] ? '<span>'.($this->scope===VariableExpenseScope::Second
                ? 'Нужно сверить документы и расчёт' : 'Договоров с неполными данными')
                .' <strong>'.$summary['needs_sources'].'</strong></span>' : '')
            .($summary['needs_pricing'] ? '<span>'.($this->scope===VariableExpenseScope::Second
                ? 'Есть расчёт, выпуск заблокирован' : 'Договоров на сверке строк счёта')
                .' <strong>'.$summary['needs_pricing'].'</strong></span>' : '')
            .'<span>Расходы за дни без аренды <strong>'.Controller::money($summary['noncompensated_total']).'</strong>'
            .($this->scope===VariableExpenseScope::Second && $summary['expected']!==$summary['received']?' · по полученным документам':'').'</span>'
            .($summary['not_billed'] ? '<span>Договоров без счёта <strong>'.$summary['not_billed'].'</strong></span>' : '')
            .'</div></div>';
        $rows = [];
        $receiptAccess = self::receiptAccess();
        $rooms = array_filter($registry['rooms'],static fn(array $room): bool => $flag==='all' || $room['occupancy']===$flag);
        $allocations = array_merge(...array_values(array_map(static fn(array $room): array => $room['allocations'] ?? [$room],$rooms)));
        foreach ($allocations as $room) {
            $contract = $room['contract'];
            $group = $contract ? $registry['groups'][(int)$contract['id']] : null;
            $job = $contract ? ($jobs[(int)$contract['id']] ?? []) : [];
            $accounts = $contract ? ($registry['accountShares'][(int)$contract['id']][$room['name']] ?? []) : [];
            $rows[] = [
                '<strong>'.View::e($room['name']).'</strong>'.($room['area']===null ? '' :
                    '<div class="registry-ui-reason">'.DirectoryUi::area((string)$room['area']).' м²</div>'),
                $contract ? View::e($contract['tenant']).'<div class="registry-ui-reason">Договор № '.View::e($contract['number']).'</div>' : '—',
                self::rentedDays($room['days']),
                ...$this->receiptCells($room,$receiptAccess),
                $contract ? '<div data-expense-charge-contract="'.(int)$contract['id'].'" data-expense-office="'.View::e($room['name']).'">'
                    .self::customerCharges($accounts,$group,$job,$room).'</div>' : '—',
                $contract ? '<div data-expense-contract="'.(int)$contract['id'].'" data-expense-office="'.View::e($room['name']).'">'
                    .self::status($room,$group,$displayJobs[(int)$contract['id']] ?? [],isset($rollingBack[(int)$contract['id']]),$busy)
                    .self::updRowStatus($job,$updBatch,$updBusy)
                    .'</div>' : self::status($room,null,[]),
                $group ? '<div data-expense-row-action="'.(int)$contract['id'].'">'
                    .$this->rowAction($month,$flag,$group,$job,$previewSettings,$canManage,$canUseIssueProfile((int)$contract['id'])).'</div>'
                    : ($this->scope===VariableExpenseScope::Second?$this->explainLink($month,$flag,$room['name']):''),
            ];
        }
        $head=['Помещение','Арендатор','Дни аренды',...$this->providerHeaders(),
            $this->scope===VariableExpenseScope::Second?'К возмещению арендатором':'Выставлено клиенту','Состояние','Действия'];
        $body .= Controller::table($head,$rows,array_fill(0,count($head),'text'),
            columnWidths:['code','text','code',...array_fill(0,count($this->providerHeaders()),'text'),'long','long','account'],
            inferRowLinks:false,horizontalScroll:true);
        if ($summary['onec']) {
            $body .= '<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions" role="status">'
                .'<span>Оформлено в 1С <strong>'.$summary['onec'].'</strong></span>'
                .'<span>Черновики Диадока <strong>'.$summary['drafts'].'</strong></span>'
                .'<span>Отправлено в ЭДО <strong>'.$summary['sent'].'</strong></span>'
                .'<span>Нет активного ЭДО <strong>'.$summary['without_edo'].'</strong></span>'
                .'</div></div>';
        }
        $body .= '</section>';
        foreach ($registry['groups'] as $id=>$group) {
            $invoiceNumber=$group['saved']['invoice_number'] ?? $jobs[$id]['invoice']['number'] ?? null;
            if ($group['basis']!=='' || $invoiceNumber===null) continue;
            $body .= RentalUI::alert('Счёт № '.$invoiceNumber.' · '.$group['contract']['tenant'],
                'После оформления изменились данные по аренде. Откройте расчёт и проверьте, нужно ли исправление.','warning')
                .$this->detailsLink($month,$flag,$id);
        }
        return View::page($this->scope->title(),$body,DocumentSchedulePage::MENU_KEY,[self::ISSUE_SCRIPT]);
    }

    private function detailsLink(string $month,string $flag,int $id): string
    {
        $url = View::e(self::route($month,$flag,$this->scope).'&contract='.$id);
        return '<a class="btn btn-secondary" href="'.$url.'" data-rental-open="'.$url.'">Подробнее</a>';
    }

    private function rowAction(string $month,string $flag,array $group,array $job,array $previewSettings,
        bool $canManage,bool $canUseIssueProfile): string
    {
        $id=(int)$group['contract']['id'];
        if ($canManage && VariableExpenses::canWithdraw($group,$job)) {
            return $this->form(null,VariableExpenses::WITHDRAW,$group,$month,$flag,
                '<button class="btn btn-danger" type="submit">Снять исключение</button>');
        }
        $previewKind=self::previewKind($group,$previewSettings,$canUseIssueProfile);
        if ($canManage && $previewKind!==null && self::canPreview($group,$job,$previewKind)) {
            return $this->previewLink($month,$flag,$id);
        }
        if ($canManage && VariableExpenses::confirmedAmount($group)==='0.00'
            && !isset($group['saved']['invoice_number']) && (!$job || $job['state']==='rolled_back')) return '';
        return $this->detailsLink($month,$flag,$id);
    }

    private function explainLink(string $month,string $flag,string $name,int $id=0): string
    {
        $url=View::e(self::route($month,$flag,$this->scope).'&'.http_build_query(['explain'=>$name]+($id?['contract'=>$id]:[])));
        return '<a class="btn btn-secondary" href="'.$url.'" data-rental-open="'.$url.'">Как посчитано</a>';
    }

    private function previewLink(string $month,string $flag,int $id): string
    {
        $url=View::e(self::route($month,$flag,$this->scope).'&contract='.$id.'&invoice_preview=1');
        $short=$this->scope===VariableExpenseScope::Second;
        $label=$short?'Предпросмотр':'Предпросмотр счёта';
        return '<a class="btn btn-secondary" href="'.$url.'" target="_blank" rel="noopener"'
            .($short?' aria-label="Предпросмотр счёта"':'').'>'.$label.'</a>';
    }

    private static function areaReview(string $reason): bool
    {
        return str_starts_with($reason,'Уточните площадь офиса 404');
    }

    private static function reviewLabel(string $reason): string
    {
        return self::areaReview($reason)?'Подтвердите площадь офиса 404 для расчёта за ноябрь.':$reason;
    }

    private static function receiptCount(array $summary): string
    {
        return ($summary['received']===$summary['expected'] ? 'Все квитанции получены' : 'Квитанции получены')
            .' <strong>'.$summary['received'].' из '.$summary['expected'].'</strong>';
    }

    public static function rentedDays(array $days): string
    {
        if (!$days) return '—';
        if (count($days)===30) return 'Весь ноябрь';
        return count($days)===(end($days)-$days[0]+1)
            ? $days[0].'–'.end($days).' ноября'
            : implode(', ', $days).' ноября';
    }

    private static function receiptAccess(): array
    {
        $actor = Auth::user();
        $canRead = $actor && Auth::canFor($actor,'integrations.read');
        $access = [];
        foreach (['pik','mosvodokanal','mosenergo','diadoc'] as $provider) {
            $access[$provider] = $canRead && (empty($actor['grants_configured'])
                || PagePolicy::level('connections.'.$provider,$actor)>=1);
        }
        return $access;
    }

    private static function receipt(array $source,bool $canRead): string
    {
        $pdf = $source['pdf'];
        if (!$pdf && !empty($source['original'])) {
            $label='УПД № '.$source['number'].' · '.Controller::money($source['payable']);
            $url='/connections/diadoc?'.http_build_query(['document'=>$source['document']]);
            return $canRead ? '<a href="'.View::e($url).'" target="_blank" rel="noopener">'.View::e($label).'</a>' : View::e($label);
        }
        if (!$pdf) return '<span class="registry-ui-error">'.View::e($source['note']).'</span>';
        $payable = $source['payable'] ?? null;
        $label = $payable===null ? 'К оплате · см. квитанцию' : 'К оплате '.Controller::money($payable);
        $provider=$source['provider']==='ecotechprom'?'diadoc':$source['provider'];
        $url = '/integrations/file?'.http_build_query(['id'=>$pdf,'provider'=>$provider,'preview'=>1]);
        $html = $canRead ? '<a href="'.View::e($url).'" target="_blank" rel="noopener" aria-label="'
            .View::e('Открыть квитанцию PDF · '.$label).'">'.View::e($label).'</a>' : View::e($label);
        if ($source['amount']===null) {
            $html .= '<div class="registry-ui-error">'.View::e($source['note']).'</div>';
        } elseif ($source['amount']!==$payable) {
            $html .= '<div class="registry-ui-reason">Начислено '.Controller::money($source['amount']).'</div>';
        }
        if ($source['adjustment']!==null && bccomp($source['adjustment'],'0',2)!==0) {
            $html .= '<div class="registry-ui-reason">Корректировка '.self::signedMoney($source['adjustment']).'</div>';
        }
        return $html;
    }

    private function providerHeaders(): array
    {
        return $this->scope===VariableExpenseScope::Second ? ['ПИК Комфорт','Мосводоканал','Мосэнергосбыт','Экотехпром']
            : ['ПИК Комфорт','Мосводоканал'];
    }

    private function receiptCells(array $room,array $access): array
    {
        if ($this->scope===VariableExpenseScope::First) {
            return [self::receipt($room['sources']['pik'],$access['pik']),self::receipt($room['sources']['mosvodokanal'],$access['mosvodokanal'])];
        }
        $cells=array_fill_keys(array_keys(self::PROVIDERS),[]);
        foreach ($room['sources'] as $source) {
            $provider=$source['provider'];
            $canRead=$access[$provider==='ecotechprom'?'diadoc':$provider] ?? false;
            $cells[$provider][]='<div><strong>'.View::e($source['account']).'</strong> · '.self::receipt($source,$canRead).'</div>';
        }
        if ($room['name']==='201' && !$cells['mosenergo']) $cells['mosenergo'][]='0% · отдельное электричество ПИК';
        return array_map(static fn(array $entries): string => $entries?implode('',$entries):'—',array_values($cells));
    }

    private static function signedMoney(string $amount): string
    {
        return (bccomp($amount,'0',2)>0 ? '+' : '').Controller::money($amount);
    }

    private static function customerCharges(array $accounts,array $group,array $job,array $room): string
    {
        $saved = $group['saved'];
        $issued = isset($saved['invoice_number']) || (($job['state'] ?? '')!=='rolled_back' && isset($job['invoice']));
        $html = '';
        if ($issued && array_key_first($group['rooms'])===$room['name']) {
            $amount = isset($saved['invoice_number']) ? $saved['amount'] : $job['amount'];
            $html .= '<div><strong>Счёт в 1С · <span class="nowrap">'.Controller::money($amount).'</span></strong></div>';
        }
        if (!$group['ready'] || !$accounts) return $html ?: '—';
        if (isset($group['type']) && !$issued && array_key_first($group['rooms'])===$room['name']) {
            $total=$group['invoice_total'] ?? $group['preview_total'] ?? $group['calculated_gross'] ?? null;
            if ($total!==null) $html.='<div><strong>Счёт с НДС · '.Controller::money($total).'</strong></div>';
        }
        if (!$issued && VariableExpenses::confirmedAmount($group)==='0.00') return 'Счёт не требуется';
        foreach ($accounts as $provider=>$entry) {
            $html .= '<div>'.self::PROVIDERS[$entry['provider'] ?? $provider].' · ЛС '.View::e($entry['account']).' · '
                .'<strong class="nowrap">'.Controller::money($entry['amount']).'</strong></div>';
        }
        if (!isset($group['type']) && count($room['days'])<30) {
            $pik = $room['sources']['pik']['payable'] ?? null;
            $water = $room['sources']['mosvodokanal']['payable'] ?? null;
            $fullMonth = $pik!==null && $water!==null ? '<span class="nowrap">'
                .Controller::money(bcadd($pik,$water,2)).'</span>' : 'см. квитанции';
            $html .= '<div class="registry-ui-reason">К оплате нами за весь месяц · '.$fullMonth.'</div>';
        }
        return $html;
    }

    private static function status(array $room,?array $group,array $job,bool $rollback=false,bool $busy=false): string
    {
        if (!$group) return '<span class="'.($room['occupancy']==='check' ? 'registry-ui-error' : 'registry-ui-reason').'">'
            .View::e(self::reviewLabel($room['reason'])).'</span>';
        if ($job && $job['state']!=='rolled_back') return self::issueStatus($job,$rollback,$busy);
        $saved = $group['saved'];
        if (!empty($saved['invoice_number'])) {
            $html = '<strong class="registry-ui-success">Счёт 1С № '.View::e($saved['invoice_number'])
                .' от '.View::e(self::dateText($saved['invoice_date'])).'</strong>';
            $html .= match ($saved['edo'] ?? '') {
                'sent'=>'<div class="registry-ui-success">Отправлен в Диадоке</div>',
                'no_exchange'=>'<div class="registry-ui-error">В ЭДО не отправлен. Нет активного обмена с контрагентом.</div>',
                default=>'<div>Ожидает отправки счёта в Диадоке.</div>',
            };
            $html .= '<div class="registry-ui-reason">Отмечено бухгалтером</div>';
            if (($saved['basis'] ?? null)!==$group['basis']) $html .= '<div class="registry-ui-error">После выставления изменились данные сверки.</div>';
            return $html;
        }
        if (VariableExpenses::confirmedAmount($group)==='0.00') return 'Счёт по договору не требуется.';
        if (!$group['ready'] && !empty($group['needs'])) {
            return '<span class="registry-ui-error">'.View::e(implode(' ',array_map(self::reviewLabel(...),$group['needs']))).'</span>';
        }
        if (!$group['ready']) return '<span class="registry-ui-error">'
            .($group['conflicts'] ? 'Уточните, к какому договору относится помещение.' : 'Проверьте квитанции по договору.').'</span>';
        $amount = VariableExpenses::confirmedAmount($group);
        if ($amount==='0.00') return 'Счёт по договору не требуется.';
        $rounding=VariableExpenses::rounding($group);
        if (($rounding['allowed'] ?? true)===false) {
            return '<span class="registry-ui-error">'.View::e(self::roundingProblem($rounding)).'</span>';
        }
        if (!empty($group['invoice_format_problem'])) {
            return VariableExpensePartTwo::TARIFF_HOLD;
        }
        if (!empty($group['rule_review'])) return 'Нужно подтвердить расчёт';
        if (VariableExpenses::pricingUnavailable($group)) {
            return '<span class="registry-ui-error">'.(isset($group['preview_total']) ? 'Предпросмотр готов. ' : '')
                .'Выпуск пока недоступен. Системе не удалось сверить строки квитанции.</span>';
        }
        if ($amount!==null) {
            if (!empty($group['invoice_profile_missing'])) return 'Нужна сверка реквизитов 1С';
            return '<strong class="registry-ui-success">Сумма рассчитана автоматически.</strong>'
                .(!empty($group['invoice_profile_stale']) || !empty($group['preview_calculation_failed'])
                    ? '<div>Счёт пока недоступен. Требуется сверка строк для 1С.</div>' : '');
        }
        return 'Сумма счёта пока недоступна.';
    }

    private static function dateText(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('d.m.Y');
    }

    private function contract(string $month,string $flag,array $group,array $job,bool $canPreview): string
    {
        $contract = $group['contract'];
        $saved = $group['saved'];
        $recorded = isset($saved['invoice_number']);
        $confirmedAmount = VariableExpenses::confirmedAmount($group);
        $contractUrl=self::route($month,$flag,$this->scope).'&contract='.(int)$contract['id'];
        $canExclude=$this->scope===VariableExpenseScope::Second && self::canIssue()
            && !$recorded && (!$job || $job['state']==='rolled_back')
            && $group['ready'] && empty($group['invoice_format_problem']) && !VariableExpenses::canWithdraw($group,$job);
        if (($_GET['exclude'] ?? '')==='confirm' && $this->scope===VariableExpenseScope::Second) {
            if (!$canExclude) throw new RuntimeException('Исключение недоступно для этого счёта.',409);
            $body='<p>'.View::e($contract['tenant'].' · договор № '.$contract['number']).'</p>'
                .'<p>Счёт по договору не попадёт в выпуск. Причины сверки останутся.</p>'
                .$this->form('variable-exclude',VariableExpenses::EXCLUDE,$group,$month,$flag,'');
            return RentalUI::modal('Исключить из выпуска',$body,self::submit('variable-exclude','Исключить из выпуска'),
                DocumentSchedulePage::MENU_KEY,closeLabel:'Отмена',confirmation:true,returnUrl:$contractUrl);
        }
        $body = '<p><strong>'.View::e($contract['tenant']).' · договор № '.View::e($contract['number']).'</strong></p>';
        if ($this->scope===VariableExpenseScope::Second && ($job['state'] ?? '')!=='rolled_back'
            && isset($job['invoice'],$job['calculation'])) {
            $group['rooms']=$job['calculation']['rooms'];
            $body.='<p>Сохранённая редакция счёта · '.Controller::money($job['calculation']['amount']).'</p>';
        }
        $rows = [];
        $receiptAccess = self::receiptAccess();
        if ($this->scope===VariableExpenseScope::Second && !$recorded && (!$job || $job['state']==='rolled_back')) {
            if (!$group['ready']) $body.=$this->partTwoReview($month,$flag,$group,$receiptAccess);
            elseif (!empty($group['invoice_format_problem'])) $body.=RentalUI::alert($group['invoice_format_problem'],'','warning');
        }
        foreach ($group['rooms'] as $room) {
            $rows[] = [View::e($room['name']),self::rentedDays($room['days']),...$this->receiptCells($room,$receiptAccess)];
            if ($this->scope===VariableExpenseScope::Second) {
                $rows[array_key_last($rows)][]=$this->explainLink($month,$flag,$room['name'],(int)$contract['id']);
            }
        }
        $head=['Помещение','Дни аренды',...$this->providerHeaders()];
        if ($this->scope===VariableExpenseScope::Second) $head[]='Действия';
        $body .= Controller::table($head,$rows,array_fill(0,count($head),'text'),
            columnWidths:$this->scope===VariableExpenseScope::Second?['code','code','long','long','long','long','account']:[],
            inferRowLinks:false,horizontalScroll:true);
        if ($this->scope===VariableExpenseScope::Second) {
            $body.=VariableExpenseRulesPage::chargeSummary($month,$flag,$group['rooms'],(int)$contract['id']);
        }
        if ($recorded) {
            $body .= RentalUI::pairs([['Сумма счёта',Controller::money($saved['amount'])],
                ['Счёт в 1С','№ '.$saved['invoice_number'].' от '.self::dateText($saved['invoice_date'])],
                ['Отметка об отправке',match ($saved['edo'] ?? '') {
                    'sent'=>'Отправлен в Диадоке · '.$saved['edo_reference'],
                    'no_exchange'=>'Нет активного обмена с контрагентом',
                    default=>'Ожидает отправки',
                }]]);
            if (!VariableExpenses::currentConfirmation($group)) $body .= RentalUI::alert('Данные сверки изменились после выставления.',
                'Проверьте ранее оформленный счёт в 1С.','warning');
        } elseif (!$group['ready'] && $this->scope===VariableExpenseScope::First) {
            if (!empty($group['needs'])) $body.=RentalUI::alert('Требуется сверка оснований',implode(' ',$group['needs']),'warning');
            $body .= RentalUI::alert($group['conflicts'] ? 'Уточните договор и даты аренды.'
                : 'Для расчёта нужны квитанции по всем помещениям этого договора.','По этому договору сумма пока не подтверждается.','warning');
        } elseif ($group['ready']) {
            $pairs = [
                ['Текущие начисления за весь ноябрь',Controller::money($group['supplier_total'])],
                ['К компенсации за дни аренды',Controller::money($group['compensation_total'])],
            ];
            $invoiceTotal=$group['invoice_total'] ?? $group['preview_total'] ?? null;
            $rounding=VariableExpenses::rounding($group);
            if ($invoiceTotal!==null) {
                $pairs[] = ['Сумма счёта по правилам 1С, с НДС',Controller::money($invoiceTotal)];
            }
            if ($rounding && $rounding['difference']!=='0.00') {
                $pairs[] = ['По квитанциям с НДС',Controller::money($rounding['expected'])];
            }
            $heatingRecalculated=false;
            foreach ($group['rooms'] as $room) foreach ($room['line_allocations'] ?? [] as $line) {
                if (isset($line['heating_cumulative_quantity'])) {
                    $heatingRecalculated=true;
                    break 2;
                }
            }
            $description=$heatingRecalculated
                ? 'Отопление рассчитано с перерасчётами. По остальным услугам учтены начисления и положительные корректировки за дни аренды.'
                : 'В сумму клиента входят начисления и положительные корректировки за дни аренды.';
            $body .= RentalUI::pairs($pairs).'<p>'.$description.'</p>';
            if (($rounding['allowed'] ?? true)===false) {
                $body .= RentalUI::alert(self::roundingProblem($rounding),'Выпуск станет доступен после сверки количества и суммы.','warning');
            }
        }

        $actions = '';
        if ($job && $job['state']!=='rolled_back') {
            $body .= self::issueStatus($job);
        } elseif (self::canIssue()) {
            if ($canExclude) {
                $url=View::e($contractUrl.'&exclude=confirm');
                $actions.='<a class="btn btn-secondary" href="'.$url.'" data-rental-open="'.$url.'">Исключить из выпуска</a>';
            }
            if ($this->scope===VariableExpenseScope::Second && !$recorded && !VariableExpenses::canWithdraw($group,$job)) {
                if (!empty($group['rule_review']) && $group['ready'] && !VariableExpenses::pricingUnavailable($group)) {
                    $body.=$this->form('variable-rule-review',VariableExpenses::REVIEW,$group,$month,$flag,'');
                    $actions.=self::submit('variable-rule-review','Подтвердить расчёт');
                }
            }
            if ($canPreview) {
                $actions .= $this->previewLink($month,$flag,(int)$contract['id']);
            } elseif (!$recorded && $group['ready'] && empty($group['invoice_format_problem'])
                && $confirmedAmount!=='0.00' && bccomp($group['compensation_total'],'0',2)>0) {
                $body .= RentalUI::alert(self::previewProblem($group),'','warning');
            }
            if ($recorded && ($saved['edo'] ?? '')!=='sent') {
                $fields = DirectoryUi::select('edo','Отправка счёта',[
                    ''=>'Ожидает отправки','sent'=>'Отправлен в Диадоке','no_exchange'=>'Нет активного обмена',
                ],$saved['edo'] ?? '').Controller::input('edo_reference','Номер отправки в Диадоке, если отправлен',$saved['edo_reference'] ?? '',required:false);
                $body .= $this->form('variable-record',VariableExpenses::RECORD,$group,$month,$flag,$fields);
                $actions .= self::submit('variable-record','Сохранить отметку об ЭДО');
            }
            if (!$recorded && bccomp($confirmedAmount ?? '0','0',2)>0 && !isset($group['preview_total'])) {
                $body .= '<p>Рассчитано автоматически '.Controller::money($confirmedAmount).'.</p>';
            }
        }
        return RentalUI::reviewModal('Расчёт счёта',$body,$actions,DocumentSchedulePage::MENU_KEY,
            closeLabel:'Закрыть',returnUrl:self::route($month,$flag,$this->scope));
    }

    private function partTwoReview(string $month,string $flag,array $group,array $receiptAccess): string
    {
        $body='';
        if ($group['conflicts']) {
            $body.=RentalUI::alert('Уточните договор и даты аренды.',
                'Сверьте карточку договора и периоды в таблице расчёта.','warning');
        }
        foreach ($group['needs'] as $reason) {
            if (self::areaReview($reason)) {
                $admin=RoleService::canAdmin(Auth::user());
                $basis='В исходном файле «СогласованиеFINAL.xlsx», строка 78, для сдачи и ТКО указано 76,3 м² (C78 и U78). '
                    .'В карточке офиса и квитанции ПИК указана кадастровая площадь 77,6 м² (D78).';
                $body.=RentalUI::alert(self::reviewLabel($reason),$basis.' '.($admin
                    ? 'В параметрах правила откройте «Исключение по площади», выберите офис 404, '
                        .'укажите согласованную площадь за ноябрь и нажмите «Проверить изменения».'
                    : 'Площадь подтверждает администратор.'),'warning');
                if ($admin) {
                    $url=VariableExpenseRulesPage::route($month,$flag,['office'=>'404']);
                    $body.='<p><a class="btn btn-secondary" href="'.View::e($url).'">Настройки расчёта · офис 404</a></p>';
                }
                continue;
            }
            if (str_starts_with($reason,'ПИК Комфорт') && str_contains($reason,'не сошлись')) {
                $body.=RentalUI::alert($reason,!empty($receiptAccess['pik'])
                    ? 'Сверьте строки услуг с итогом в оригинале. Если строки расходятся, передайте PDF на сверку.'
                    : 'Передайте номер лицевого счёта администратору для сверки оригинала.','warning');
                if (!empty($receiptAccess['pik'])) {
                    foreach ($group['rooms'] as $room) foreach ($room['sources'] as $source) {
                        if ($source['provider']!=='pik' || !$source['pdf'] || !str_contains($reason,$source['account'])) continue;
                        $url='/integrations/file?'.http_build_query(['id'=>$source['pdf'],'provider'=>'pik','preview'=>1]);
                        $body.='<p><a class="btn btn-secondary" href="'.View::e($url).'" target="_blank" rel="noopener">'
                            .'Открыть PDF · ЛС '.View::e($source['account']).'</a></p>';
                        break 2;
                    }
                }
                continue;
            }
            if (str_starts_with($reason,'Мосэнергосбыт') && str_contains($reason,'Нужен подтверждённый первичный документ')) {
                $canLoad=RoleService::canAdmin(Auth::user()) && ConnectionPage::canEdit('mosenergo','integrations.write');
                $body.=RentalUI::alert($reason,$canLoad
                    ? 'Получите документ за ноябрь в архиве и подтвердите его в настройках расчёта.'
                    : 'Передайте администратору номер лицевого счёта и период для загрузки документа.','warning');
                if (!empty($receiptAccess['mosenergo'])) {
                    $body.='<p><a class="btn btn-secondary" href="/connections/mosenergo">Архив Мосэнергосбыта</a></p>';
                }
                continue;
            }
            $body.=RentalUI::alert($reason,'Откройте «Как посчитано» и проверьте указанное первичное основание.','warning');
        }
        return $body;
    }

    private static function canPreview(array $group,array $job,string $kind): bool
    {
        return $group['ready'] && !isset($group['saved']['invoice_number'])
            && (!$job || $job['state']==='rolled_back')
            && VariableExpenses::confirmedAmount($group)!=='0.00'
            && bccomp($group[$kind.'_total'],'0',2)>0;
    }

    private static function previewKind(array $group,array $settings,bool $canUseIssueProfile): ?string
    {
        $id=(int)$group['contract']['id'];
        if ($canUseIssueProfile && isset($group['invoice_total'])) return 'invoice';
        return isset($group['preview_total']) && ($settings['trial_contract'] ?? $id)===$id ? 'preview' : null;
    }

    private static function roundingProblem(array $rounding): string
    {
        $difference=Controller::money(ltrim($rounding['difference'],'-'));
        return $rounding['limit']==='0.00'
            ? 'По договору нужна точная сумма. Разница после округления '.$difference.'.'
            : 'Разница после округления '.$difference.' превышает '.Controller::money($rounding['limit']).'.';
    }

    private static function previewProblem(array $group): string
    {
        if (!empty($group['invoice_format_problem'])) return $group['invoice_format_problem'];
        if (!$group['ready']) return 'Для PDF нужно сверить квитанции и дни аренды по договору.';
        if (!empty($group['invoice_calculation_failed']) || !empty($group['preview_calculation_failed'])) {
            return 'Для PDF нужно сверить строки квитанций и их номенклатуру в 1С.';
        }
        if (!empty($group['invoice_profile_stale'])) return 'Для PDF нужно обновить строки счёта по текущему расчёту.';
        if (isset($group['saved']['invoice_number'])) return 'Счёт уже оформлен в 1С.';
        if (VariableExpenses::confirmedAmount($group)==='0.00') return 'Счёт по договору не требуется.';
        return 'Для PDF нужно сопоставить договор и услуги с 1С и проверить платёжные реквизиты.';
    }

    private static function invoicePreview(int $id,array $group,array $shares,array $settings,string $kind): never
    {
        $contract=$group['contract'];
        $transport=new VariableExpenseInvoice(DB::pdo(),$settings,(int)Auth::user()['id'],previewOnly:true);
        $pdf=$transport->preview(['key'=>Support::uuid(),'contract'=>$id,'number'=>$contract['number'],
            'party'=>(int)$contract['party_id'],'basis'=>$group['basis'],
            'amount'=>$group[$kind.'_total'],
            'calculated_lines'=>$group[$kind.'_lines'] ?? null,
            'room_days'=>VariableExpenseIssue::roomDays($group,$shares)],$group[$kind.'_rounding'] ?? null);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="invoice-preview.pdf"');
        header('Content-Length: '.strlen($pdf));
        header('Cache-Control: private, no-store');
        echo $pdf;
        exit;
    }

    private static function canIssue(): bool
    {
        $actor=Auth::user();
        return $actor && (empty($actor['grants_configured']) || PagePolicy::level('rental.invoice-list',$actor)>=2);
    }

    private function issueToolbar(string $month,string $flag,bool $enabled,bool $busy,array $batch,
        bool $updEnabled,array $updBatch,bool $updBusy): string
    {
        $url=View::e(self::route($month,$flag,$this->scope).'&issue=1');
        $action=$enabled ? '<a class="btn btn-success-solid" href="'.$url.'" data-rental-open="'.$url.'">Выпуск счетов</a>'
            : '<span role="status">Выпуск через 1С и Диадок пока не подключён.</span>';
        $upd=View::e(self::route($month,$flag,$this->scope).'&upd=1');
        return '<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'.$action
            .($updEnabled ? '<a class="btn btn-success-solid" href="'.$upd.'" data-rental-open="'.$upd.'">Выпустить УПД</a>' : '')
            .self::batchStatus($batch,$busy).self::batchStatus($updBatch,$updBusy,true).'</div></div>';
    }

    private static function batchStatus(array $batch,bool $busy,bool $upd=false): string
    {
        if (!$busy || count($batch['targets'] ?? [])<2) return '';
        $counts=self::operationCounts($batch);
        return RentalUI::alert(self::operationTitle($batch,$upd).' · '.self::progressSummary($counts),
            'Окно и страницу можно закрыть. ERP продолжит работу.',filled:true);
    }

    private static function operationTitle(array $batch,bool $upd): string
    {
        $rollback=!empty($batch['rollback']);
        if ($upd) return $rollback?'Откат УПД':'Выпуск УПД';
        if (count($batch['targets'])===1) return $rollback?'Откат счёта':'Выпуск счёта';
        return $rollback?'Откат счетов':'Выпуск счетов';
    }

    private static function operationCounts(array $batch): array
    {
        $counts=['total'=>count($batch['targets']),'waiting'=>0,'running'=>0,'done'=>0,'failed'=>0];
        $success=empty($batch['rollback'])?'complete':'rolled_back';
        foreach ($batch['targets'] as $target) {
            $job=$batch['jobs'][$target] ?? [];
            $status=($job['progress']['batch'] ?? null)===$batch['key'] ? $job['state'] : 'queued';
            $counts[match ($status) {
                $success=>'done',
                'failed'=>'failed',
                'running'=>'running',
                default=>'waiting',
            }]++;
        }
        return $counts;
    }

    private static function progressSummary(array $counts,bool $running=true): string
    {
        $summary='Готово '.$counts['done'].' из '.$counts['total'];
        if ($counts['failed']) $summary.=' · ошибок '.$counts['failed'];
        if (!$running) {
            $remaining=$counts['waiting']+$counts['running'];
            return $remaining ? $summary.' · не завершено '.$remaining : $summary;
        }
        return $summary.' · в работе '.$counts['running'].' · в очереди '.$counts['waiting'];
    }

    private static function operationProgress(array $batch,bool $busy,bool $upd=false): ?array
    {
        $targets=$batch['targets'] ?? [];
        if (!$targets) return null;
        $single=count($targets)===1;
        $rollback=!empty($batch['rollback']);
        $numberKey=$upd?'contract_number':'number';
        $started=$batch['requested_ms'] ?? (1000*$batch['requested']);
        $counts=self::operationCounts($batch);
        $title=self::operationTitle($batch,$upd);
        $events=[];
        $lastEvent=0;
        $attention=false;
        $current=null;
        $result=null;
        foreach ($targets as $target) {
            $job=$batch['jobs'][$target] ?? [];
            $number=$job[$numberKey] ?? '—';
            $contract='Договор № '.$number;
            if ($single) $title.=' · договор № '.$number;
            $progress=$job['progress'] ?? [];
            if (($progress['batch'] ?? null)!==$batch['key']) continue;
            $offset=max(0,($progress['started_at'] ?? $started)-$started);
            $lastEvent=max($lastEvent,$offset);
            $last=null;
            foreach ($progress['events'] ?? [] as $event) {
                $last=$event;
                $event['elapsedMs']=$offset+($event['elapsedMs'] ?? 0);
                $lastEvent=max($lastEvent,$event['elapsedMs']);
                if (!$single && isset($event['label'])) $event['label']=$contract.' · '.$event['label'];
                $events[]=$event;
            }
            if ($job['state']==='running') {
                $current=($last['type'] ?? '')==='step'
                    ? ($single ? '' : $contract.' · ').$last['label'] : $contract;
                continue;
            }
            if (!in_array($job['state'],['complete','rolled_back','failed'],true)) continue;
            [$result,$needsAction]=self::operationResult($job,$upd);
            $attention=$attention || $needsAction;
            if (!$single) $events[]=['type'=>'note','label'=>$contract,'result'=>$result,
                'failed'=>$job['state']==='failed','attention'=>$needsAction];
        }
        $failed=$counts['failed']>0 || (!$busy && ($counts['done']!==$counts['total'] || ($batch['state'] ?? '')==='paused'));
        $message=$busy
            ? ($current===null ? 'Ожидаем начала обработки…' : 'Текущий шаг — '.$current)
            : ($batch['notice'] ?? ($single && $result!==null ? $result : match (true) {
                $failed=>'Есть ошибки или незавершённые договоры. Смотрите результаты по строкам.',
                $attention=>'Проверьте договоры, по которым требуется ручное действие.',
                $rollback=>'Откат завершён.',
                default=>'Выпуск завершён.',
            }));
        $elapsed=$busy ? (int)(microtime(true)*1000)-$started
            : (isset($batch['finished_ms']) ? $batch['finished_ms']-$started : $lastEvent);
        return ['batch'=>$batch['key'],'title'=>$title,'events'=>$events,'summary'=>self::progressSummary($counts,$busy),
            'elapsedMs'=>max(0,$elapsed),'running'=>$busy,'message'=>$message,'failed'=>$failed,
            'attention'=>$attention];
    }

    private static function operationResult(array $job,bool $upd): array
    {
        if ($job['state']==='failed') return [$job['error'] ?? 'Результат не подтверждён.',false];
        if ($job['state']==='rolled_back') return [$upd ? 'УПД откачен. Счёт на оплату сохранён в реестре.' : 'Откат счёта завершён.',false];
        if ($upd) return ['УПД № '.$job['number'].' проведён в 1С. '
            .($job['edo_reason'] ?? 'Черновик сохранён в Диадоке.'),isset($job['edo_reason'])];
        [$delivery,$needsAction]=match ($job['edo'] ?? '') {
            'draft'=>['PDF сохранён в черновиках Диадока.',false],
            'manual_pdf'=>[self::MANUAL_PDF,true],
            default=>['Для черновика нет активного обмена в Диадоке.',true],
        };
        return ['Счёт № '.($job['invoice']['number'] ?? '—').' проведён в 1С. '.$delivery,$needsAction];
    }

    private static function showProgress(array $batch,bool $busy): bool
    {
        $requested=$_GET['progress'] ?? null;
        return !empty($batch['targets']) && ($requested===null ? $busy : $requested===$batch['key']);
    }

    private function issueQueue(string $month,string $flag,array $groups,array $batch,array $jobs,array $ready,
        bool $enabled,bool $busy,?int $trialContract,bool $updBusy=false): array
    {
        $rows=[];
        $parties=[];
        foreach ($groups as $id=>$group) {
            $contract=$group['contract'];
            $party=(int)$contract['party_id'];
            $job=$jobs[$id] ?? [];
            if ($this->scope===VariableExpenseScope::Second && ($job['state'] ?? '')==='rolled_back') $job=[];
            $recorded=$group['saved']['invoice_number'] ?? null;
            $amount=$job['amount'] ?? VariableExpenses::confirmedAmount($group);
            $rounding=VariableExpenses::rounding($group);
            $name=View::e($contract['tenant']);
            if (isset($ready[$id]) && !isset($parties[$party])) {
                $parties[$party]=true;
                $name='<label class="radio-item"><input form="expense-issue-one" type="radio" name="party" value="'.$party
                    .'" required'.($trialContract!==null ? ' checked' : '').($busy ? ' disabled' : '').'>'
                    .'<span class="radio-mark" aria-hidden="true"></span><span>'.$name.'</span></label>';
            }
            $status=match (true) {
                $job && $job['state']!=='rolled_back'=>self::issueStatus($job,
                    !empty($batch['rollback']) && in_array($id,$batch['targets'] ?? [],true),$busy),
                isset($ready[$id])=>'<span class="registry-ui-success">Готов к выпуску</span>'
                    .(!empty($group['manual_pdf']) ? '<div class="registry-ui-reason">'.self::MANUAL_PDF.'</div>' : ''),
                $recorded!==null=>'<span class="registry-ui-success">Счёт в 1С № '.View::e($recorded).'</span>',
                !$group['ready']=>$this->scope===VariableExpenseScope::Second
                    ? View::e(implode(' ',array_map(self::reviewLabel(...),$group['needs'] ?? [])) ?: 'Уточните договор и даты аренды.')
                    : 'Нужно сверить данные',
                ($rounding['allowed'] ?? true)===false && $amount!=='0.00'=>View::e(self::roundingProblem($rounding)),
                !empty($group['invoice_format_problem']) && $amount!=='0.00'=>VariableExpensePartTwo::TARIFF_HOLD,
                !empty($group['rule_review'])=>'Нужно подтвердить расчёт',
                VariableExpenses::pricingUnavailable($group) && $amount!=='0.00'=>'Нужно сверить строки квитанций и услуги в 1С',
                $amount===null=>'Сумма счёта пока недоступна',
                $amount==='0.00'=>'Счёт не требуется',
                $trialContract!==null=>'В текущую пробу не входит',
                !empty($group['invoice_profile_missing'])=>'Нужна сверка реквизитов 1С',
                default=>'Выпуск по договору пока недоступен',
            };
            $rooms=implode(', ',array_column($group['rooms'],'name'));
            $rows[]=[$name,View::e($contract['number']),View::e($rooms ?: '—'),
                $amount===null ? '—' : Controller::money($amount),$status];
        }
        $notice=$batch['notice'] ?? ($busy ? ''
            : (!$enabled ? 'Выпуск через 1С и Диадок пока не подключён.'
                : ($trialContract!==null ? 'На рабочем подключении открыт выпуск только по одному договору.'
                    : (!$parties ? 'Пока нет счетов, готовых к выпуску.' : 'Для одиночного выпуска выберите контрагента.'))));
        $table=Controller::table(['Контрагент','Договор','Помещения','Сумма с НДС','Статус выпуска'],$rows,
            ['flex','code','text','money','long'],inferRowLinks:false,profile:'rental-upd-closing',horizontalScroll:true);
        $actions='';
        if ($enabled) {
            $actions=$this->issueForm($month,$flag,$batch,VariableExpenseIssue::START,'Пробный выпуск на одного','one',$busy || $updBusy || !$parties)
                .$this->issueForm($month,$flag,$batch,VariableExpenseIssue::START,'Пробный выпуск на 5 контрагентов','five',
                    $busy || $updBusy || $trialContract!==null || !VariableExpenseIssue::selection($ready,$jobs,'five'))
                .$this->issueForm($month,$flag,$batch,VariableExpenseIssue::START,'Выпустить все готовые счета','mass',
                    $busy || $updBusy || $trialContract!==null || !$ready);
            $failed=array_filter($jobs,static fn(array $job): bool=>!in_array($job['state'],['complete','rolled_back'],true));
            if (!$busy && !$updBusy && $failed) $actions .= $this->issueForm($month,$flag,$batch,VariableExpenseIssue::RESUME,'Продолжить очередь');
            if (!$busy && !$updBusy && array_filter($jobs,static fn(array $job): bool=>$job['state']!=='rolled_back')) {
                $url=View::e(self::route($month,$flag,$this->scope).'&rollback_review=1');
                $label=$this->scope===VariableExpenseScope::Second?'Откатить счета':'Откатить весь выпуск';
                $actions .= '<a class="btn btn-danger" data-rental-open="'.$url.'" href="'.$url.'">'.$label.'</a>';
            }
        }
        return ['body'=>($notice!=='' ? '<p class="registry-ui-modal-help" role="status">'.View::e($notice).'</p>' : '').$table,
            'actions'=>$actions,'footer'=>self::batchStatus($batch,$busy),
            'version'=>hash('sha256',serialize([$notice,$rows,$batch['key'] ?? null,self::batchStatus($batch,$busy),$enabled,$trialContract,$updBusy]))];
    }

    private function issueForm(string $month,string $flag,array $batch,string $action,string $label,string $mode='',bool $disabled=false): string
    {
        $fields=['_csrf'=>Http::csrf(),'command_key'=>bin2hex(random_bytes(16)),'action'=>$action,
            'month'=>$month,'type'=>$this->scope->value,'flag'=>$flag,'batch'=>$batch['key'] ?? '','mode'=>$mode,'issue_dialog'=>'1'];
        $form=match (true) {
            $action===VariableExpenseUpd::ROLLBACK=>'expense-upd-rollback',
            $action===VariableExpenseIssue::ROLLBACK && $this->scope===VariableExpenseScope::Second=>'expense-invoice-rollback',
            $mode==='one'=>$action===VariableExpenseUpd::START ? 'expense-upd-one' : 'expense-issue-one',
            default=>null,
        };
        $html='<form method="post" action="/rental/action"'.($form ? ' id="'.$form.'"' : '').'>';
        foreach ($fields as $name=>$value) $html .= '<input type="hidden" name="'.$name.'" value="'.View::e((string)$value).'">';
        $style=in_array($action,[VariableExpenseIssue::ROLLBACK,VariableExpenseUpd::ROLLBACK],true) ? 'btn-danger' : 'btn-success-solid';
        return $html.'<button type="submit" class="btn '.$style.'"'.($disabled ? ' disabled' : '').'>'.View::e($label).'</button></form>';
    }

    private function updRollbackReview(string $month,string $flag,array $batch,array $groups): string
    {
        $options=VariableExpenseUpd::rollbackOptions($batch);
        if (!$options) throw new RuntimeException('Нет УПД, доступных для отката.',409);
        $rows='';
        foreach ($options as $key=>$job) {
            $tenant=$groups[$job['expense_contract']]['contract']['tenant'] ?? '';
            $label=($tenant!=='' ? $tenant.' · договор' : 'Договор').' № '.$job['contract_number'];
            if (!empty($job['number'])) $label.=' · УПД № '.$job['number'];
            $rows.='<div><label class="registry-ui-checkbox"><input type="checkbox" name="upd_targets[]" form="expense-upd-rollback" value="'
                .View::e($key).'"'.(count($options)===1 ? ' checked' : '').'> '.View::e($label).'</label></div>';
        }
        return RentalUI::reviewModal('Откат УПД за ноябрь',
            '<p>Выберите документы. ERP удалит их черновики Диадока и отменит оформление связанных УПД и реализаций в 1С. Счета на оплату сохранятся.</p>'
            .$rows.'<p>Для отправленных или изменённых документов потребуется сверка. Если передали УПД вручную, согласуйте отмену с бухгалтером.</p>',
            $this->issueForm($month,$flag,$batch,VariableExpenseUpd::ROLLBACK,'Откатить выбранные УПД'),
            DocumentSchedulePage::MENU_KEY,closeLabel:'Отмена',returnUrl:self::route($month,$flag,$this->scope).'&upd=1');
    }

    private function updQueue(string $month,string $flag,array $groups,array $invoices,array $batch,
        bool $busy,bool $invoiceBusy,bool $enabled): array
    {
        $jobs=$batch['jobs'] ?? [];
        $ready=VariableExpenseUpd::selection($invoices,$jobs,'mass');
        $rows=$choices=[];
        $blocked=$busy || $invoiceBusy || !$enabled;
        foreach (array_keys($groups+$invoices) as $id) {
            $invoice=$invoices[$id] ?? [];
            $contract=$groups[$id]['contract'] ?? ['tenant'=>$invoice['payer']['name'] ?? 'Договор № '.$invoice['number'],
                'party_id'=>$invoice['party'],'number'=>$invoice['number']];
            $job=$jobs[$invoice['key'] ?? ''] ?? [];
            $name=View::e($contract['tenant']);
            $party=(int)$contract['party_id'];
            $eligible=VariableExpenseUpd::eligible($invoice);
            if (isset($ready[$id]) && !isset($choices[$party])) {
                $choices[$party]=true;
                $name='<label class="radio-item"><input form="expense-upd-one" type="radio" name="party" value="'.$party
                    .'" required'.($blocked ? ' disabled' : '').'><span class="radio-mark" aria-hidden="true"></span><span>'.$name.'</span></label>';
            }
            $running=$busy && in_array($invoice['key'] ?? '',$batch['targets'] ?? [],true);
            $status=match (true) {
                VariableExpenseUpd::individualContract((string)$contract['number'])=> 'Физлицу УПД не оформляется',
                !$eligible=>'Нужен выставленный счёт в 1С',
                $job && ($job['state']!=='rolled_back' || $running)=>self::updRowStatus($invoice,$batch,$busy),
                default=>'<span class="registry-ui-success">Готов к выпуску</span>'
                    .($job ? '<div>Предыдущий УПД откачен.</div>' : '')
                    .((string)$contract['number']==='164' ? '<div>PDF из 1С передать вручную.</div>' : ''),
            };
            $issued=($invoice['state'] ?? '')!=='rolled_back' && isset($invoice['invoice']);
            $rooms=isset($groups[$id]) ? array_column($groups[$id]['rooms'],'name') : array_keys($invoice['room_days'] ?? []);
            $rows[]=[$name,View::e($contract['number']),View::e(implode(', ',$rooms)),
                $issued ? View::e($invoice['invoice']['number']) : '—',
                $issued ? Controller::money($invoice['amount']) : '—',$status];
        }
        $notice=$batch['notice'] ?? ($invoiceBusy ? 'Дождитесь завершения выпуска или отката счетов.'
            : ($busy ? '' : ($ready ? 'Для одиночного выпуска выберите контрагента.' : 'Нет новых УПД, готовых к выпуску.')));
        $table=Controller::table(['Контрагент','Договор','Помещения','Счёт в 1С','Сумма с НДС','Статус УПД'],$rows,
            ['flex','code','text','code','money','long'],inferRowLinks:false,horizontalScroll:true);
        $actions=$this->issueForm($month,$flag,$batch,VariableExpenseUpd::START,'Пробный выпуск на одного','one',$blocked || !$choices)
            .$this->issueForm($month,$flag,$batch,VariableExpenseUpd::START,'Пробный выпуск на 5 контрагентов','five',
                $blocked || !VariableExpenseUpd::selection($invoices,$jobs,'five'))
            .$this->issueForm($month,$flag,$batch,VariableExpenseUpd::START,'Выпустить все готовые УПД','mass',$blocked || !$ready);
        if (!$blocked && VariableExpenseUpd::resumeTargets($invoices,$jobs)) {
            $actions.=$this->issueForm($month,$flag,$batch,VariableExpenseUpd::RESUME,'Продолжить очередь');
        }
        if (VariableExpenseUpd::rollbackOptions($batch)) {
            $url=View::e(self::route($month,$flag,$this->scope).'&upd_rollback_review=1');
            $actions.=$blocked ? '<button type="button" class="btn btn-danger" disabled>Откатить УПД</button>'
                : '<a class="btn btn-danger" data-rental-open="'.$url.'" href="'.$url.'">Откатить УПД</a>';
        }
        return ['body'=>($notice!=='' ? '<p class="registry-ui-modal-help" role="status">'.View::e($notice).'</p>' : '').$table,
            'actions'=>$actions,'footer'=>self::batchStatus($batch,$busy,true),
            'version'=>hash('sha256',serialize([$notice,$rows,$batch['key'] ?? null,self::batchStatus($batch,$busy,true),$blocked]))];
    }

    private static function updRowStatus(array $invoice,array $batch,bool $busy): string
    {
        $key=$invoice['key'] ?? '';
        $job=$batch['jobs'][$key] ?? [];
        if (!$job || !VariableExpenseUpd::eligible($invoice)) return '';
        if ($busy && in_array($key,$batch['targets'],true) && ($job['progress']['batch'] ?? null)!==$batch['key']) {
            $job['state']='queued';
        }
        return self::updReleaseStatus($job,$busy);
    }

    private static function updReleaseStatus(array $job,bool $busy): string
    {
        return match ($job['state']) {
            'complete'=>'<div class="registry-ui-success">УПД № '.View::e($job['number']).' от '.self::dateText($job['date'])
                .'. '.View::e($job['edo_reason'] ?? 'Сохранён в черновиках Диадока.').'</div>',
            'failed'=>'<div class="registry-ui-danger">'.View::e($job['error']).'</div>',
            'rolled_back'=>'<div class="registry-ui-success">УПД откачен.</div>',
            default=>'<div class="'.($busy ? 'registry-ui-status registry-ui-info' : 'registry-ui-info').'">'
                .View::e(!empty($job['rollback']) ? match (true) {
                    !$busy=>'Откат УПД ожидает продолжения.',
                    $job['state']==='queued'=>'УПД в очереди на откат',
                    default=>'Откат УПД · '.($job['stage'] ?? 'сверка документов'),
                } : (!$busy ? 'Выпуск УПД ожидает продолжения.'
                    : ($job['state']==='queued' ? 'УПД в очереди' : 'Оформляется УПД · '.($job['stage'] ?? 'сверка счёта')))).'</div>',
        };
    }

    private static function issueStatus(array $job,bool $rollback=false,bool $busy=true): string
    {
        $invoice=$job['invoice'] ?? null;
        $html=$invoice ? '<div class="registry-ui-success">Счёт 1С № '.View::e($invoice['number']).' от '
            .View::e(self::dateText($invoice['date'])).'</div>' : '';
        $state=$job['state'];
        if (!$busy && in_array($state,['queued','running'],true)) {
            return $html.'<span class="registry-ui-error">'.($rollback ? 'Откат остановлен' : 'Выпуск остановлен')
                .'. Очередь можно продолжить.</span>';
        }
        return $html.match($state) {
            'queued'=>'<span class="registry-ui-status registry-ui-info">В очереди'.($rollback ? ' на откат' : '').'</span>',
            'running'=>'<span class="registry-ui-status registry-ui-info">'.match (true) {
                $rollback=>'Выполняется откат',
                !$invoice=>'Выполняется · подготовка и проведение счёта в 1С',
                !empty($job['manual_pdf'])=>'Выполняется · проверка счёта в 1С',
                default=>'Выполняется · сохранение PDF в Диадоке',
            }.'</span>',
            'failed'=>'<span class="registry-ui-error">'.View::e($job['error']).'</span>',
            'complete'=>match ($job['edo'] ?? '') {
                'draft'=>'<span class="registry-ui-success">Сохранён в черновиках Диадока</span>',
                'manual_pdf'=>'<span class="registry-ui-reason">'.self::MANUAL_PDF.'</span>',
                default=>'<span class="registry-ui-error">В ЭДО не сохранён. Нет активного обмена с контрагентом.</span>',
            },
            default=>'',
        };
    }

    private function form(?string $id,string $action,array $group,string $month,string $flag,string $fields): string
    {
        $html = '<form method="post" action="/rental/action"'
            .($id===null ? '' : ' id="'.$id.'" class="registry-ui-modal-grid"').'>';
        foreach (['_csrf'=>Http::csrf(),'command_key'=>bin2hex(random_bytes(16)),'action'=>$action,
            'id'=>$group['contract']['id'],'version'=>$group['saved']['version'] ?? 0,'basis'=>$group['basis'],'month'=>$month,'type'=>$this->scope->value,'flag'=>$flag] as $key=>$value) {
            $html .= '<input type="hidden" name="'.$key.'" value="'.View::e($value).'">';
        }
        return $html.$fields.'</form>';
    }

    private static function submit(string $form,string $label): string
    {
        return '<button class="btn btn-success-solid" type="submit" form="'.$form.'">'.View::e($label).'</button>';
    }
}
