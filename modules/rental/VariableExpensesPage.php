<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth, DB, Http, PagePolicy, View};
use Modules\Integrations\{Support,YakovlevSandbox,YakovlevTestProgress};
use RuntimeException;

final class VariableExpensesPage
{
    private const TITLE = 'Переменные расходы · часть 1';
    private const TABS = ['all'=>'Все','rented'=>'Компенсируемые','vacant'=>'Некомпенсируемые','check'=>'Нужно проверить'];
    private const PROVIDERS = ['pik'=>'ПИК Комфорт','mosvodokanal'=>'Мосводоканал'];

    public static function route(string $month,string $flag = 'all'): string
    {
        $route = DocumentSchedulePage::route($month,'variable-1');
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
            .($summary['needs_amount'] ? '<div>Квитанции и даты сверены, нужно подтвердить суммы по договорам <strong>'.$summary['needs_amount'].'</strong></div>' : '')
            .($summary['approved'] ? '<div>Рассчитано счетов <strong>'.$summary['approved'].'</strong></div>' : '')
            .($summary['onec'] ? '<div>Оформлено в 1С <strong>'.$summary['onec'].'</strong> · черновики Диадока <strong>'
                .$summary['drafts'].'</strong> · отправлено в ЭДО <strong>'.$summary['sent'].'</strong></div>' : '');
    }

    public static function page(string $month): string
    {
        $registry = VariableExpenses::registry(DB::pdo(),$month);
        $batch=$month===VariableExpenses::MONTH ? VariableExpenseIssue::current(DB::pdo()) : [];
        $busy=$batch && VariableExpenseIssue::busy(DB::pdo(),$batch);
        $jobs=$batch['jobs'] ?? [];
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
        $settings=$month===VariableExpenses::MONTH ? YakovlevSandbox::expenseSettings() : [];
        $previewSettings=$month===VariableExpenses::MONTH ? YakovlevSandbox::expensePreviewSettings() : [];
        $issueEnabled=(bool)$settings;
        $trialContract=$settings['trial_contract'] ?? null;
        $canManage=self::canIssue();
        $canUseIssueProfile=static fn(int $id): bool => isset($settings['billing'][$id]) && ($trialContract===null || $trialContract===$id);
        $ready=$issueEnabled ? VariableExpenseIssue::selection(
            array_intersect_key($registry['groups'],$settings['billing']),$jobs,'mass') : [];
        $controlJobs=$trialContract===null ? $displayJobs : array_intersect_key($displayJobs,[$trialContract=>true]);
        $flag = $_GET['flag'] ?? 'all';
        if (!is_string($flag) || !isset(self::TABS[$flag])) $flag = 'all';
        if (($_GET['issue_status'] ?? null)==='1') {
            if (!$canManage) throw new RuntimeException('Действие недоступно для этой роли.',403);
            header('Cache-Control: no-store');
            $statuses=$customerCharges=$rowActions=[];
            foreach ($registry['groups'] as $id=>$group) {
                $job = $jobs[$id] ?? [];
                $rowActions[$id]=self::rowAction($month,$flag,$group,$job,$previewSettings,$canManage,$canUseIssueProfile($id));
                foreach ($group['rooms'] as $room) {
                    $name = $room['name'];
                    $statuses[$id][$name]=self::status($room,$group,$displayJobs[$id] ?? [],isset($rollingBack[$id]),$busy);
                    $customerCharges[$id][$name]=self::customerCharges($registry['accountShares'][$id][$name] ?? [],$group,$job,$room);
                }
            }
            $queue=self::issueQueue($month,$flag,$registry['groups'],$batch,$controlJobs,$ready,$issueEnabled,$busy,$trialContract);
            Http::json(['busy'=>$busy,'statuses'=>$statuses,'customerCharges'=>$customerCharges,'rowActions'=>$rowActions,
                'toolbar'=>self::issueToolbar($month,$flag,$issueEnabled,$busy,$batch),'queue'=>$queue,
                'progress'=>self::singleProgress($batch,$busy)]);
        }
        if (($_GET['issue'] ?? null)==='1') {
            if (!$canManage) throw new RuntimeException('Действие недоступно для этой роли.',403);
            $queue=self::issueQueue($month,$flag,$registry['groups'],$batch,$controlJobs,$ready,$issueEnabled,$busy,$trialContract);
            $showProgress=count($batch['targets'] ?? [])===1 && ($busy || ($_GET['progress'] ?? '')==='1');
            return RentalUI::reviewModal('Выпуск счетов за ноябрь',
                '<p class="registry-ui-modal-help">ERP создаст счета в 1С и сохранит PDF в черновиках Диадока.</p>'
                .'<div data-expense-queue="'.View::e(self::route($month,$flag).'&issue_status=1').'" data-version="'.$queue['version'].'"'
                .($showProgress ? ' data-expense-open-progress="'.View::e($batch['key']).'"' : '').'>'.$queue['body'].'</div>'
                .YakovlevTestProgress::dialog('variable-expense-progress'),
                '<div class="inline-actions" data-expense-queue-controls>'.$queue['actions'].'</div>',DocumentSchedulePage::MENU_KEY,
                returnUrl:self::route($month,$flag),fullWidth:true,pageScripts:['variable-expense-issue.js'],
                leadingActions:'<div data-expense-queue-footer>'.$queue['footer'].'</div>');
        }
        if (($_GET['rollback_review'] ?? null)==='1' && self::canIssue() && $issueEnabled && !$busy) {
            $actions=self::issueForm($month,$flag,$batch,VariableExpenseIssue::ROLLBACK,'Подтвердить полный откат');
            return RentalUI::reviewModal('Откат выпуска за ноябрь',
                '<p>ERP удалит черновики Диадока и отменит проведение и создание счетов, которые выпустила через этот реестр.</p>'
                .'<p>Изменённые и отправленные черновики потребуют ручной сверки.</p>',$actions,DocumentSchedulePage::MENU_KEY,
                closeLabel:'Отмена',returnUrl:self::route($month,$flag).'&issue=1');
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
            return self::contract($month,$flag,$group,$job,$canPreview);
        }

        $summary = $registry['summary'];
        $back = '<a class="btn btn-secondary" href="'.View::e(DocumentSchedulePage::route($month)).'">Вернуться к графику</a>';
        $label = 'Офисы за '.mb_strtolower(MonthlyRentReconciliationPage::monthLabel($month));
        $body = View::heading(self::TITLE,$label,actions:$back).RentalUI::notice();
        if (!$summary['expected']) {
            $body .= RentalUI::alert('Расчёт за этот месяц ещё не настроен.',
                'Сверка доступна за ноябрь 2026 года.');
            return View::page(self::TITLE,$body,DocumentSchedulePage::MENU_KEY);
        }
        $items = [];
        foreach (self::TABS as $key=>$name) $items[$key] = [$name,$key==='all' ? count($registry['rooms']) : $summary[$key]];
        $body .= Controller::tabs($items,$flag,context:['month'=>$month,'type'=>'variable-1']);
        if ($canManage) {
            $body .= '<div data-expense-issue-status="'.View::e(self::route($month,$flag).'&issue_status=1').'"'
                .' data-watch="'.($busy ? '1' : '0').'">'.self::issueToolbar($month,$flag,$issueEnabled,$busy,$batch).'</div>';
        }
        $body .= '<section class="table-card registry-ui-card registry-ui-card--full-width">'
            .'<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'
            .'<span>'.self::receiptCount($summary).'</span>'
            .'<span>Рассчитано к перевыставлению <strong>'.$summary['approved'].'</strong> счетов на <strong>'
                .Controller::money($summary['approved_total']).'</strong></span>'
            .($summary['needs_sources'] ? '<span>Договоров с неполными данными <strong>'.$summary['needs_sources'].'</strong></span>' : '')
            .($summary['needs_pricing'] ? '<span>Договоров на сверке строк счёта <strong>'.$summary['needs_pricing'].'</strong></span>' : '')
            .($summary['needs_amount'] ? '<span>Договоров к подтверждению суммы <strong>'.$summary['needs_amount'].'</strong></span>' : '')
            .'<span>Расходы за дни без аренды <strong>'.Controller::money($summary['noncompensated_total']).'</strong></span>'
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
                self::receipt($room['sources']['pik'],$receiptAccess['pik']),
                self::receipt($room['sources']['mosvodokanal'],$receiptAccess['mosvodokanal']),
                $contract ? '<div data-expense-charge-contract="'.(int)$contract['id'].'" data-expense-office="'.View::e($room['name']).'">'
                    .self::customerCharges($accounts,$group,$job,$room).'</div>' : '—',
                $contract ? '<div data-expense-contract="'.(int)$contract['id'].'" data-expense-office="'.View::e($room['name']).'">'
                    .self::status($room,$group,$displayJobs[(int)$contract['id']] ?? [],isset($rollingBack[(int)$contract['id']]),$busy)
                    .'</div>' : self::status($room,null,[]),
                $group ? '<div data-expense-row-action="'.(int)$contract['id'].'">'
                    .self::rowAction($month,$flag,$group,$job,$previewSettings,$canManage,$canUseIssueProfile((int)$contract['id'])).'</div>' : '',
            ];
        }
        $body .= Controller::table(['Помещение','Арендатор','Дни аренды','ПИК Комфорт','Мосводоканал','Выставлено клиенту','Состояние','Действия'],
            $rows,['text','text','text','text','text','text','text','text'],
            columnWidths:['code','text','code','text','text','long','long','account'],inferRowLinks:false,horizontalScroll:true);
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
            if ($group['basis']!=='' || !$group['saved']) continue;
            $body .= RentalUI::alert('Счёт № '.$group['saved']['invoice_number'].' · '.$group['contract']['tenant'],
                'После оформления изменились данные по аренде. Откройте расчёт и проверьте, нужно ли исправление.','warning')
                .self::detailsLink($month,$flag,$id);
        }
        return View::page(self::TITLE,$body,DocumentSchedulePage::MENU_KEY,['variable-expense-issue.js']);
    }

    private static function detailsLink(string $month,string $flag,int $id): string
    {
        $url = View::e(self::route($month,$flag).'&contract='.$id);
        return '<a class="btn btn-secondary" href="'.$url.'" data-rental-open="'.$url.'">Расчёт</a>';
    }

    private static function rowAction(string $month,string $flag,array $group,array $job,array $previewSettings,
        bool $canManage,bool $canUseIssueProfile): string
    {
        $id=(int)$group['contract']['id'];
        if ($canManage && VariableExpenses::canWithdraw($group,$job)) {
            return self::form(null,VariableExpenses::WITHDRAW,$group,$month,$flag,
                '<button class="btn btn-danger" type="submit">Снять подтверждение</button>');
        }
        $previewKind=self::previewKind($group,$previewSettings,$canUseIssueProfile);
        if ($canManage && $previewKind!==null && self::canPreview($group,$job,$previewKind)
            && (!$group['requires_review'] || VariableExpenses::confirmedAmount($group)!==null)) {
            return self::previewLink($month,$flag,$id);
        }
        if ($canManage && VariableExpenses::confirmedAmount($group)==='0.00' && !$group['requires_review']
            && !isset($group['saved']['invoice_number']) && (!$job || $job['state']==='rolled_back')) return '';
        return self::detailsLink($month,$flag,$id);
    }

    private static function previewLink(string $month,string $flag,int $id): string
    {
        $url=View::e(self::route($month,$flag).'&contract='.$id.'&invoice_preview=1');
        return '<a class="btn btn-secondary" href="'.$url.'" target="_blank" rel="noopener">Предпросмотр счёта</a>';
    }

    private static function receiptCount(array $summary): string
    {
        return ($summary['received']===$summary['expected'] ? 'Все квитанции получены' : 'Квитанции получены')
            .' <strong>'.$summary['received'].' из '.$summary['expected'].'</strong>';
    }

    private static function rentedDays(array $days): string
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
        foreach (['pik','mosvodokanal'] as $provider) {
            $access[$provider] = $canRead && (empty($actor['grants_configured'])
                || PagePolicy::level('connections.'.$provider,$actor)>=1);
        }
        return $access;
    }

    private static function receipt(array $source,bool $canRead): string
    {
        $pdf = $source['pdf'];
        if (!$pdf) return '<span class="registry-ui-error">'.View::e($source['note']).'</span>';
        $payable = $source['payable'] ?? null;
        $label = $payable===null ? 'К оплате · см. квитанцию' : 'К оплате '.Controller::money($payable);
        $url = '/integrations/file?'.http_build_query(['id'=>$pdf,'provider'=>$source['provider'],'preview'=>1]);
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
        if (!$issued && VariableExpenses::confirmedAmount($group)==='0.00') return 'Счёт не требуется';
        foreach ($accounts as $provider=>$entry) {
            $html .= '<div>'.self::PROVIDERS[$provider].' · ЛС '.View::e($entry['account']).' · '
                .'<strong class="nowrap">'.Controller::money($entry['amount']).'</strong></div>';
        }
        if (count($room['days'])<30) {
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
            .View::e($room['reason']).'</span>';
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
        if (!$group['ready']) return '<span class="registry-ui-error">'
            .($group['conflicts'] ? 'Уточните, к какому договору относится помещение.' : 'Проверьте квитанции по договору.').'</span>';
        $amount = VariableExpenses::confirmedAmount($group);
        if ($amount==='0.00') return 'Счёт по договору не требуется.';
        $rounding=VariableExpenses::rounding($group);
        if (($rounding['allowed'] ?? true)===false) {
            return '<span class="registry-ui-error">'.View::e(self::roundingProblem($rounding)).'</span>';
        }
        if (VariableExpenses::pricingUnavailable($group)) {
            return '<span class="registry-ui-error">'.(isset($group['preview_total']) ? 'Предпросмотр готов. ' : '')
                .'Выпуск пока недоступен. Системе не удалось сверить строки квитанции.</span>';
        }
        if ($amount!==null) {
            $label = $group['requires_review'] ? 'Сумма подтверждена.' : 'Сумма рассчитана автоматически.';
            return '<strong class="registry-ui-success">'.$label.'</strong>'
                .(!empty($group['invoice_profile_stale']) || !empty($group['preview_calculation_failed'])
                    ? '<div>Счёт пока недоступен. Требуется сверка строк для 1С.</div>' : '');
        }
        if (isset($saved['amount'])) return '<span class="registry-ui-error">Данные расчёта изменились. Подтвердите сумму ещё раз.</span>';
        if ($room['contract']['status']==='reconciling') return 'Договор на финальной сверке. Нужно подтвердить сумму счёта.';
        return 'Доля за дни аренды рассчитана. Подтвердите сумму счёта.';
    }

    private static function dateText(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('d.m.Y');
    }

    private static function contract(string $month,string $flag,array $group,array $job,bool $canPreview): string
    {
        $contract = $group['contract'];
        $saved = $group['saved'];
        $recorded = isset($saved['invoice_number']);
        $confirmedAmount = VariableExpenses::confirmedAmount($group);
        $body = '<p><strong>'.View::e($contract['tenant']).' · договор № '.View::e($contract['number']).'</strong></p>';
        $rows = [];
        $receiptAccess = self::receiptAccess();
        foreach ($group['rooms'] as $room) {
            $rows[] = [View::e($room['name']),self::rentedDays($room['days']),self::receipt($room['sources']['pik'],$receiptAccess['pik']),
                self::receipt($room['sources']['mosvodokanal'],$receiptAccess['mosvodokanal'])];
        }
        $body .= Controller::table(['Помещение','Дни аренды','ПИК Комфорт','Мосводоканал'],$rows,
            ['text','text','text','text'],inferRowLinks:false,horizontalScroll:true);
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
        } elseif (!$group['ready']) {
            $body .= RentalUI::alert($group['conflicts'] ? 'Уточните договор и даты аренды.'
                : 'Для расчёта нужны квитанции по всем помещениям этого договора.','По этому договору сумма пока не подтверждается.','warning');
        } else {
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
            $body .= RentalUI::pairs($pairs).'<p>В сумму клиента входят начисления и положительные корректировки за дни аренды.</p>';
            if (($rounding['allowed'] ?? true)===false) {
                $body .= RentalUI::alert(self::roundingProblem($rounding),'Выпуск станет доступен после сверки количества и суммы.','warning');
            }
        }

        $actions = '';
        if ($job && $job['state']!=='rolled_back') {
            $body .= self::issueStatus($job);
        } elseif (self::canIssue()) {
            if ($canPreview) {
                $actions .= self::previewLink($month,$flag,(int)$contract['id']);
            } elseif (!$recorded && $group['ready'] && $confirmedAmount!=='0.00' && bccomp($group['compensation_total'],'0',2)>0) {
                $body .= RentalUI::alert(self::previewProblem($group),'','warning');
            }
            if (!$recorded && $group['ready'] && $group['requires_review'] && !VariableExpenses::pricingUnavailable($group)) {
                $amount = $confirmedAmount ?? $group['invoice_total'] ?? $group['preview_total'] ?? $group['compensation_total'];
                $body .= self::form('variable-review',VariableExpenses::REVIEW,$group,$month,$flag,
                    Controller::input('amount','Сумма счёта, ₽ · 0, если счёт не нужен',$amount));
                $actions .= self::submit('variable-review',$confirmedAmount!==null ? 'Обновить сумму' : 'Подтвердить сумму');
            }
            if ($recorded && ($saved['edo'] ?? '')!=='sent') {
                $fields = DirectoryUi::select('edo','Отправка счёта',[
                    ''=>'Ожидает отправки','sent'=>'Отправлен в Диадоке','no_exchange'=>'Нет активного обмена',
                ],$saved['edo'] ?? '').Controller::input('edo_reference','Номер отправки в Диадоке, если отправлен',$saved['edo_reference'] ?? '',required:false);
                $body .= self::form('variable-record',VariableExpenses::RECORD,$group,$month,$flag,$fields);
                $actions .= self::submit('variable-record','Сохранить отметку об ЭДО');
            }
            if (!$recorded && bccomp($confirmedAmount ?? '0','0',2)>0) {
                if (!isset($group['preview_total']) || $group['requires_review']) {
                    $body .= '<p>'.($group['requires_review'] ? 'Подтверждено ' : 'Рассчитано автоматически ')
                        .Controller::money($confirmedAmount).'.</p>';
                }
            }
        }
        return RentalUI::reviewModal('Расчёт счёта',$body,$actions,DocumentSchedulePage::MENU_KEY,
            closeLabel:'Закрыть',returnUrl:self::route($month,$flag));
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

    private static function issueToolbar(string $month,string $flag,bool $enabled,bool $busy,array $batch): string
    {
        $url=View::e(self::route($month,$flag).'&issue=1');
        $action=$enabled ? '<a class="btn btn-success-solid" href="'.$url.'" data-rental-open="'.$url.'">Выпуск счетов</a>'
            : '<span role="status">Выпуск через 1С и Диадок пока не подключён.</span>';
        return '<div class="table-toolbar registry-ui-toolbar"><div class="inline-actions">'.$action
            .self::batchStatus($batch,$busy).'</div></div>';
    }

    private static function batchStatus(array $batch,bool $busy): string
    {
        $targets=$batch['targets'] ?? [];
        if (!$busy || count($targets)<2) return '';
        $jobs=array_filter(array_intersect_key($batch['jobs'],array_fill_keys($targets,true)),
            static fn(array $job): bool=>($job['progress']['batch'] ?? null)===$batch['key']);
        $working=array_filter($jobs,static fn(array $job): bool=>$job['state']==='running');
        $done=count(array_filter($jobs,static fn(array $job): bool=>in_array($job['state'],['complete','rolled_back','failed'],true)));
        $waiting=count($targets)-$done-count($working);
        $status=($batch['rollback'] ? 'Откат' : 'Выпуск счетов').' · обработано '.$done.' из '.count($targets).' · в очереди '.$waiting;
        if ($working) $status.=' · в работе договор № '.reset($working)['number'];
        return RentalUI::alert($status,'Окно и страницу можно закрыть. ERP продолжит работу.',filled:true);
    }

    private static function singleProgress(array $batch,bool $busy): ?array
    {
        $targets=$batch['targets'] ?? [];
        if (count($targets)!==1 || !isset($batch['jobs'][$targets[0]])) return null;
        $job=$batch['jobs'][$targets[0]];
        $progress=($job['progress']['batch'] ?? null)===$batch['key'] ? $job['progress'] : [];
        $events=$progress['events'] ?? [];
        $started=$progress['started_at'] ?? (1000*$batch['requested']);
        $elapsed=$busy ? max(0,(int)(microtime(true)*1000)-$started) : (end($events)['elapsedMs'] ?? 0);
        $message=$busy && !$progress ? 'Ожидаем начала операции…' : match ($job['state']) {
            'complete'=>($job['edo'] ?? '')==='draft' ? 'Счёт проведён в 1С. PDF сохранён в черновиках Диадока.'
                : 'Счёт проведён в 1С. Для черновика нет активного обмена в Диадоке.',
            'failed'=>$job['error'],
            'rolled_back'=>'Откат завершён.',
            default=>$busy ? 'Ожидаем начала операции…' : ($batch['notice'] ?? 'Очередь остановилась. Выпуск можно продолжить.'),
        };
        return ['batch'=>$batch['key'],'title'=>($batch['rollback'] ? 'Откат счёта' : 'Выпуск счёта').' · договор № '.$job['number'],
            'events'=>$events,'elapsedMs'=>$elapsed,'running'=>$busy,'message'=>$message,
            'failed'=>!$busy && in_array($job['state'],['failed','queued','running'],true)];
    }

    private static function issueQueue(string $month,string $flag,array $groups,array $batch,array $jobs,array $ready,
        bool $enabled,bool $busy,?int $trialContract): array
    {
        $rows=[];
        $parties=[];
        foreach ($groups as $id=>$group) {
            $contract=$group['contract'];
            $party=(int)$contract['party_id'];
            $job=$jobs[$id] ?? [];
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
                isset($ready[$id])=>'<span class="registry-ui-success">Готов к выпуску</span>',
                $recorded!==null=>'<span class="registry-ui-success">Счёт в 1С № '.View::e($recorded).'</span>',
                !$group['ready']=>'Нужно сверить данные',
                ($rounding['allowed'] ?? true)===false && $amount!=='0.00'=>View::e(self::roundingProblem($rounding)),
                VariableExpenses::pricingUnavailable($group) && $amount!=='0.00'=>'Нужно сверить строки квитанций и услуги в 1С',
                $amount===null=>'Нужно подтвердить сумму',
                $amount==='0.00'=>'Счёт не требуется',
                $trialContract!==null=>'В текущую пробу не входит',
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
            $actions=self::issueForm($month,$flag,$batch,VariableExpenseIssue::START,'Пробный выпуск на одного','one',$busy || !$parties)
                .self::issueForm($month,$flag,$batch,VariableExpenseIssue::START,'Пробный выпуск на 5 контрагентов','five',
                    $busy || $trialContract!==null || !VariableExpenseIssue::selection($ready,$jobs,'five'))
                .self::issueForm($month,$flag,$batch,VariableExpenseIssue::START,'Выпустить все готовые счета','mass',
                    $busy || $trialContract!==null || !$ready);
            $failed=array_filter($jobs,static fn(array $job): bool=>!in_array($job['state'],['complete','rolled_back'],true));
            if (!$busy && $failed) $actions .= self::issueForm($month,$flag,$batch,VariableExpenseIssue::RESUME,'Продолжить очередь');
            if (!$busy && array_filter($jobs,static fn(array $job): bool=>$job['state']!=='rolled_back')) {
                $url=View::e(self::route($month,$flag).'&rollback_review=1');
                $actions .= '<a class="btn btn-danger" data-rental-open="'.$url.'" href="'.$url.'">Откатить весь выпуск</a>';
            }
        }
        return ['body'=>($notice!=='' ? '<p class="registry-ui-modal-help" role="status">'.View::e($notice).'</p>' : '').$table,
            'actions'=>$actions,'footer'=>self::batchStatus($batch,$busy),
            'version'=>hash('sha256',serialize([$notice,$rows,$batch,$busy,$enabled,$trialContract]))];
    }

    private static function issueForm(string $month,string $flag,array $batch,string $action,string $label,string $mode='',bool $disabled=false): string
    {
        $fields=['_csrf'=>Http::csrf(),'command_key'=>bin2hex(random_bytes(16)),'action'=>$action,
            'month'=>$month,'flag'=>$flag,'batch'=>$batch['key'] ?? '','mode'=>$mode,'issue_dialog'=>'1'];
        $html='<form method="post" action="/rental/action"'.($mode==='one' ? ' id="expense-issue-one"' : '').'>';
        foreach ($fields as $name=>$value) $html .= '<input type="hidden" name="'.$name.'" value="'.View::e((string)$value).'">';
        $style=$action===VariableExpenseIssue::ROLLBACK ? 'btn-danger' : 'btn-success-solid';
        return $html.'<button type="submit" class="btn '.$style.'"'.($disabled ? ' disabled' : '').'>'.View::e($label).'</button></form>';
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
            'running'=>'<span class="registry-ui-status registry-ui-info">'.($rollback ? 'Выполняется откат' : ($invoice
                ? 'Выполняется · сохранение PDF в Диадоке' : 'Выполняется · подготовка и проведение счёта в 1С')).'</span>',
            'failed'=>'<span class="registry-ui-error">'.View::e($job['error']).'</span>',
            'complete'=>($job['edo'] ?? '')==='draft' ? '<span class="registry-ui-success">Сохранён в черновиках Диадока</span>'
                : '<span class="registry-ui-error">В ЭДО не сохранён. Нет активного обмена с контрагентом.</span>',
            default=>'',
        };
    }

    private static function form(?string $id,string $action,array $group,string $month,string $flag,string $fields): string
    {
        $html = '<form method="post" action="/rental/action"'
            .($id===null ? '' : ' id="'.$id.'" class="registry-ui-modal-grid"').'>';
        foreach (['_csrf'=>Http::csrf(),'command_key'=>bin2hex(random_bytes(16)),'action'=>$action,
            'id'=>$group['contract']['id'],'version'=>$group['saved']['version'] ?? 0,'basis'=>$group['basis'],'month'=>$month,'flag'=>$flag] as $key=>$value) {
            $html .= '<input type="hidden" name="'.$key.'" value="'.View::e($value).'">';
        }
        return $html.$fields.'</form>';
    }

    private static function submit(string $form,string $label): string
    {
        return '<button class="btn btn-success-solid" type="submit" form="'.$form.'">'.View::e($label).'</button>';
    }
}
