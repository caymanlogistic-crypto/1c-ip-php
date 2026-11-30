<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\{Auth,Http,View};
use Modules\Rental\InvoiceDocument;

final class YakovlevTestPage
{
    private const URL = '/connections/onec-yakovlev?tab=testing';
    private const ENVIRONMENTS = ['test'=>'Тестовая база','production'=>'Боевая база'];

    public static function handle(array $tabs, bool $canEditOnec, ?YakovlevDiadocApi $localApi=null): string
    {
        $environment = $_GET['environment'] ?? 'test';
        if (!is_string($environment) || !isset(self::ENVIRONMENTS[$environment])) {
            throw new \RuntimeException('Неизвестная база для проверки.',400);
        }
        $local = $environment === 'test' && self::isLocal();
        $actor = (int)Auth::user()['id'];
        $canEditEdo = $canEditOnec && PageView::canEdit('diadoc','integrations.write');
        $localEdo = $local && $canEditEdo && Auth::user()['role']==='admin';
        $production = $environment==='production';
        $sandbox = $production ? YakovlevSandbox::configuredProduction() : YakovlevSandbox::configured();
        $live = $sandbox && $canEditOnec && $actor===$sandbox->actor && Auth::user()['role']==='admin';
        $liveRun = $live ? new YakovlevSandboxRun($sandbox,$actor) : null;
        $diadoc = match (true) {
            $localEdo => $localApi??YakovlevDiadocApi::local(),
            $live && $canEditEdo => YakovlevDiadocApi::workingSite($sandbox,$actor),
            default => null,
        };
        $run = $local ? ($_SESSION['yakovlev_testing'][$actor] ??= YakovlevTestRun::start()) : $liveRun?->read();
        $url = self::URL.'&environment='.$environment;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Http::checkCsrf();
            if ((!$local && !$live) || !$canEditOnec || ($_POST['environment'] ?? null) !== $environment) {
                throw new \RuntimeException('Прогон доступен назначенному администратору выбранной базы.',403);
            }
            $action = $_POST['test_action'] ?? null;
            $runId = $_POST['run'] ?? null;
            $revision = filter_var($_POST['revision'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if (!is_string($runId) || !is_int($revision) || !is_string($action)) {
                throw new \RuntimeException('Недействительная форма прогона.',400);
            }
            if (str_starts_with($action,'diadoc:')) {
                if (!$diadoc) throw new \RuntimeException('Рабочий Диадок доступен назначенному администратору с профилем API.',403);
                $command = static fn(?YakovlevTestProgress $progress): array=>self::diadocCommand(
                    $diadoc,$actor,substr($action,7),$progress,$liveRun,$runId,$revision);
            } else {
                $command = static function (?YakovlevTestProgress $progress) use ($liveRun,$sandbox,$actor,$run,$canEditEdo,$local,$action,$runId,$revision): array {
                    if ($local && preg_match('/\A(?:add|undo):(?:invitation|draft)\z/D',$action)) {
                        throw new \RuntimeException('Для Диадока используйте действия рабочего подключения.',403);
                    }
                    if ($progress && $liveRun) $sandbox->reportProgress($progress);
                    return self::command($liveRun,$actor,$run,$canEditEdo,$action,$runId,$revision,$progress);
                };
            }
            if ($production) {
                $execute = $command;
                $command = static fn(?YakovlevTestProgress $progress): array=>self::productionCommand($action,$execute,$progress);
            }
            if (($_SERVER['HTTP_ACCEPT']??'')===YakovlevTestProgress::CONTENT_TYPE) YakovlevTestProgress::stream($command);
            $command(null);
            Http::redirect($url);
        }
        if (isset($_GET['pdf']) || isset($_GET['xml'])) {
            $pdf = isset($_GET['pdf']);
            $slot = $pdf?'invoice':'upd';
            $record = $run['records'][$slot]??null;
            $reference = $live && isset($run['reference']) && !isset($run['pending']);
            if (!$canEditOnec || !$record || $_GET[$pdf?'pdf':'xml']!==$record['id']
                || ($pdf ? !$reference : (!$reference && !isset($record['xml'])))
                || (!$pdf && isset($run['reference']['rent']) && !YakovlevSandboxRun::hasRentalUpd($run))) {
                throw new \RuntimeException('Учебный документ не найден.',404);
            }
            if ($pdf) {
                $bytes = YakovlevReferenceDocuments::pdf($run);
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="sandbox-invoice.pdf"');
            } else {
                $render = $reference
                    ? $liveRun->referenceUpd($run['id'],$run['revision'],$record['id'])
                    : ['name'=>$record['filename'],'xml'=>$record['xml']];
                $bytes = $render['xml'];
                header('Content-Type: application/xml; charset=windows-1251');
                header('Content-Disposition: attachment; filename="'.$render['name'].'"');
            }
            header('Cache-Control: private, no-store');
            echo $bytes;
            exit;
        }

        $notice = $run ? ($_SESSION['yakovlev_test_notice'][$actor] ?? null) : null;
        if ($run) unset($_SESSION['yakovlev_test_notice'][$actor]);
        $cleanupNotice = $run ? ($_SESSION['yakovlev_cleanup_notice'][$actor]??null) : null;
        if ($run) unset($_SESSION['yakovlev_cleanup_notice'][$actor]);
        $feedback = $cleanupNotice ?? ($notice!==null && !isset(YakovlevTestRun::GROUPS[$notice]) ? $notice : null);
        $diadocReceipts = $production && $live ? YakovlevDiadocApi::productionReceipts() : ($diadoc?->receipts()??[]);
        $draft = $diadocReceipts['drafts'][$diadocReceipts['last_draft']??'']??[];
        $productionDraftOpen = $production && self::draftOpen($draft);
        $canClean = !$productionDraftOpen && $run && $canEditOnec && !isset($run['pending']) && $run['records'];
        if ($local && !$canEditEdo && (isset($run['records']['invitation']) || isset($run['records']['draft']))) {
            $canClean = false;
        }
        $saleCanDelete = $run && $canEditOnec && !empty($run['records']['sale']['owned'])
            && !isset($run['pending']) && !isset($run['records']['upd']) && !isset($run['upd_intent']);
        if ($local && isset($run['records']['sale']) && !isset($run['pending']) && !isset($run['records']['upd'])) {
            $saleCanDelete = $canEditOnec;
        }
        $party = YakovlevTestRun::PARTY;
        $body = '<section class="demo-stack" role="tabpanel" aria-label="Тестирование" data-yakovlev-testing>'
            .'<div data-yakovlev-feedback hidden><div class="form-alert alert-info">'
            .'<span class="alert-mark" aria-hidden="true">i</span><div class="alert-body"><div class="alert-body-title" role="status"></div>'
            .'<span hidden><button class="btn btn-secondary" type="button" data-yakovlev-refresh>Обновить данные</button></span></div></div></div>'
            .'<div class="demo-stack" data-yakovlev-content>'
            .'<section class="table-card registry-ui-card panel-section demo-stack">'
            .self::environmentPicker($environment)
            .'<div><p class="registry-ui-primary">'.Support::e($party['name']).'</p>'
            .'<p class="registry-ui-secondary">'.Support::e('ИНН '.$party['inn'].' · КПП '.$party['kpp']).'</p></div>'
            .'<p class="registry-ui-secondary">'.match (true) {
                $production && $live => 'Боевая 1С /yakovlev. Учебный прогон ПЛАНЭКС. '
                    .Support::e(YakovlevRentalExample::rentTerms($run['reference']['rent'])),
                $production => 'Боевой учебный прогон недоступен для этой учётной записи.',
                $local => 'Локальная проверка в ERP.',
                $live && isset($run['reference']['rent']) => 'Демобаза 1С /yakovlev_odata. ИП Яковлев → ООО «ПЛАНЭКС». '
                    .Support::e(YakovlevRentalExample::rentTerms($run['reference']['rent'])),
                $live && isset($run['reference']) => 'Запись в демобазу 1С /yakovlev_odata. Сценарий аренды по архивному образцу.',
                $live => 'Запись в демобазу 1С /yakovlev_odata.',
                $sandbox!==null => 'Прогон доступен назначенному администратору.',
                default => 'Подключение к демобазе недоступно.',
            }.'</p></section>';
        if ($feedback!==null) {
            $body .= '<div class="form-alert alert-info" role="status"><span class="alert-mark" aria-hidden="true">i</span>'
                .'<div class="alert-body"><div class="alert-body-title">'.Support::e($feedback).'</div></div></div>';
        }
        $body .= '<form method="post" action="'.Support::e($url).'" class="demo-stack" data-yakovlev-actions>'
            .'<input type="hidden" name="_csrf" value="'.Support::e(Http::csrf()).'">'
            .'<input type="hidden" name="environment" value="'.$environment.'">'
            .'<input type="hidden" name="run" value="'.Support::e($run['id'] ?? '').'">'
            .'<input type="hidden" name="revision" value="'.($run['revision'] ?? 0).'">';
        $body .= '<section class="table-card registry-ui-card">'
            .'<div class="table-toolbar registry-ui-toolbar"><h2 id="yakovlev-test-results" class="section-title" tabindex="-1">Результаты тестирования</h2>'
            .($canClean?'<div class="toolbar-right"><button type="button" class="btn btn-secondary" data-dialog="yakovlev-cleanup">Очистить прогон</button></div>':'').'</div>'
            .'<div class="table-scroll" role="region" tabindex="0" aria-labelledby="yakovlev-test-results">'
            .'<table class="table registry-ui-table registry-ui-data" aria-labelledby="yakovlev-test-results">'
            .'<thead><tr><th scope="col">Этап</th><th scope="col">Результат</th><th scope="col">Детали результата</th><th scope="col">Действия</th></tr></thead><tbody>';
        $draftSource = $live && YakovlevSandboxRun::hasRentalUpd($run) ? $run['records']['upd'] : null;
        foreach (YakovlevTestRun::GROUPS as $slot=>$group) {
            if ($production && $slot==='invitation') continue;
            $edo = in_array($slot,['invitation','draft'],true);
            if ($edo && ($local || ($live && $canEditEdo))) {
                $body .= self::diadocRow($slot,$group[0],$diadocReceipts,$diadoc!==null,$localEdo||$live,$draftSource!==null,$production);
                continue;
            }
            $available = $local || ($sandbox!==null && in_array($slot,YakovlevSandboxRun::GROUPS,true)
                && (!in_array($slot,['sale','upd'],true) || $sandbox->saleSample!==null));
            $body .= self::operation($run,$slot,$group,$edo?$canEditEdo:$canEditOnec,$live,$available,$notice===$slot,
                $slot==='sale' && $saleCanDelete,$production,$productionDraftOpen
                    && ($slot==='upd' || ($run['pending']['operation']??null)==='delete'));
        }
        $body .= '</tbody></table></div></section>';
        if ($liveRun && YakovlevSandboxRun::canRetryUpd($run)) {
            $body .= self::pendingUpdDialogs($run,$production,$productionDraftOpen);
        }
        if ($liveRun && !$productionDraftOpen && YakovlevSandboxRun::canRetryDeletion($run)) {
            $title = YakovlevTestRun::GROUPS[$run['pending']['kind']][0];
            $body .= self::confirm('yakovlev-retry-deletion','Повторить удаление','retry:delete',
                Support::e('ERP ещё раз проверит запись на шаге «'.$title.'» и повторит удаление, если эта запись осталась в 1С.'));
        }
        if ($canClean) {
            $body .= self::confirm('yakovlev-cleanup','Очистить прогон','cleanup',
                'Учебные записи будут удалены из выбранной базы в порядке зависимостей.');
        }
        if ($saleCanDelete) {
            $body .= self::confirm('yakovlev-delete-sale','Удалить реализацию','delete:sale',
                'Проведение будет снято, затем учебная реализация будет удалена.');
        }
        if ($diadoc) {
            if (!$production) {
                $body .= self::confirm('yakovlev-diadoc-invite','Отправить приглашение','diadoc:invite',
                    'Приглашение уйдёт из рабочего ящика ИП Яковлева в Диадок ООО «ПЛАНЭКС».');
            }
            if ($draftSource!==null && (!$production || !isset($draft['message']) || !empty($draft['removed']))) {
                $body .= self::diadocDraftDialog($draftSource);
            }
            $invitation = $diadocReceipts['invitation']??[];
            if (!$production && !empty($invitation['can_revoke'])) {
                $body .= self::confirm('yakovlev-diadoc-revoke','Отозвать приглашение','diadoc:revoke:'.$invitation['task'],
                    'Отозвать исходящее приглашение ООО «ПЛАНЭКС», которое ещё ожидает ответа?');
            }
            if (isset($draft['message']) && empty($draft['removed'])) {
                $body .= self::confirm('yakovlev-diadoc-remove-draft','Удалить черновик УПД','diadoc:remove-draft:'.$draft['message'],
                    Support::e('Удалить из Диадока черновик УПД № '.$draft['number'].' от '.$draft['date'].'? Восстановить его будет нельзя.'));
            }
        }
        $body .= '</form></div>'.self::progressDialog().'</section>';
        header('Vary: X-Requested-With',false);
        if (($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='ERP-Fetch') {
            header('Cache-Control: no-store');
            return $body;
        }
        return View::page(YakovlevImport::TITLE,
            PageView::header(YakovlevImport::TITLE,'Тестирование интеграции','').PageView::tabs($tabs,'testing').$body,
            'connection-onec-yakovlev',['yakovlev-testing-progress.js']);
    }

    private static function draftOpen(array $draft): bool
    {
        return empty($draft['removed']) && (isset($draft['message']) || isset($draft['sha256']));
    }

    private static function pendingActions(array $run,bool $draftOpen): string
    {
        $pending = $run['pending'];
        $checkKey = implode('/',[$run['id'],$pending['kind'],$pending['operation'],$pending['id']]);
        $html = '<div class="demo-row" data-yakovlev-pending="'.Support::e($checkKey).'">'
            .self::button('reconcile','Проверить статус','secondary');
        if (YakovlevSandboxRun::canRetryUpd($run)) {
            $html .= '<button type="button" class="btn btn-primary" data-dialog="yakovlev-upd-retry">Повторить создание УПД</button>';
        }
        if (!$draftOpen && YakovlevSandboxRun::canCancelUpd($run)) {
            $html .= '<button type="button" class="btn btn-secondary" data-dialog="yakovlev-upd-cancel">Отменить попытку</button>';
        }
        if (!$draftOpen && YakovlevSandboxRun::canRetryDeletion($run)) {
            $html .= '<button type="button" class="btn btn-secondary" data-dialog="yakovlev-retry-deletion">Повторить удаление</button>';
        }
        return $html.'</div>';
    }

    private static function pendingUpdDialogs(array $run,bool $production,bool $draftOpen): string
    {
        $base = $production ? 'в боевой 1С' : 'в демобазе 1С';
        $number = $run['records']['sale']['number']??'';
        $sale = $number!=='' ? ' по реализации № '.$number : '';
        $html = self::confirm('yakovlev-upd-retry','Повторить создание УПД','retry:upd',
            Support::e('ERP проверит УПД для ООО «ПЛАНЭКС»'.$sale.' '.$base
                .'. Если документа нет, ERP создаст его с тем же ID. Если УПД ещё не проведён, ERP попробует его провести.'),
            'primary');
        if (!$draftOpen && YakovlevSandboxRun::canCancelUpd($run)) {
            $html .= self::confirm('yakovlev-upd-cancel','Отменить попытку создания УПД','undo:upd',
                Support::e('ERP проверит УПД ещё раз. Если его нет, ERP снимет признак УПД с реализации '.$base
                    .'. После этого можно будет откатить предыдущие шаги.'),
                'primary');
        }
        return $html;
    }

    private static function productionCommand(
        string $action,callable $execute,?YakovlevTestProgress $progress
    ): array {
        $lock = fopen(APP_ROOT.'/private/integrations/yakovlev-production-planex.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
            throw new \RuntimeException('Другая операция учебного прогона ещё выполняется.',409);
        }
        try {
            if (in_array($action,['cleanup','undo:upd','retry:delete'],true)) {
                $receipts = YakovlevDiadocApi::productionReceipts();
                if (self::draftOpen($receipts['drafts'][$receipts['last_draft']??'']??[])) {
                    throw new \RuntimeException('Сначала завершите операцию с черновиком Диадока и удалите черновик.',409);
                }
            }
            [$message,$failed] = $execute($progress);
            return [str_replace('в демобазе','в боевой 1С',str_replace('из демобазы','из боевой 1С',$message)),$failed];
        } finally {
            fclose($lock);
        }
    }

    private static function diadocCommand(
        YakovlevDiadocApi $api,int $actor,string $action,?YakovlevTestProgress $progress,
        ?YakovlevSandboxRun $liveRun,string $runId,int $revision
    ): array {
        [$action,$selection] = array_pad(explode(':',$action,2),2,null);
        if (!in_array($action,['invite','status','draft','revoke','remove-draft'],true)) throw new \RuntimeException('Неизвестная операция Диадока.',400);
        try {
            $xml = null;
            if ($action==='draft') {
                if (!$liveRun) throw new \RuntimeException('Сначала оформите УПД аренды в демобазе 1С.',409);
                $xml = $liveRun->draftUpd($runId,$revision)['xml'];
            }
            $api->reportProgress($progress);
            $receipt = $api->apply($action,$xml,$selection);
            $message = $receipt['status'];
            $failed = str_contains($message,'не подтвердил');
        } catch (\RuntimeException $error) {
            $message = $error->getCode()===409 && !($error instanceof YakovlevDiadocHttpError)
                ? $error->getMessage() : YakovlevDiadocApi::describe($error);
            $failed = true;
        }
        if ($failed && !$progress) $_SESSION['yakovlev_test_notice'][$actor] = $message;
        return [$message,$failed];
    }

    private static function diadocRow(string $slot,string $title,array $receipts,bool $enabled,bool $admin,bool $hasSource,bool $production=false): string
    {
        $draft = $slot==='draft';
        $receipt = $draft ? ($receipts['drafts'][$receipts['last_draft']??'']??[]) : ($receipts['invitation']??[]);
        $status = $receipt['status']??($enabled?'Не запущен':($admin?'Профиль API не настроен':'Доступно администратору'));
        $id = ($draft ? ($receipt['message']??null) : ($receipt['task']??$receipt['revoked_task']??null))??'—';
        $details = Support::e($id);
        if (isset($receipt['number'])) $details = Support::e('УПД № '.$receipt['number'].' от '.$receipt['date']).'<br>'.$details;
        if (isset($receipt['http_status'])) {
            $details .= '<br>'.Support::e('HTTP '.$receipt['http_status']
                .(isset($receipt['provider_code'])?' · '.$receipt['provider_code']:''));
        }
        if (isset($receipt['provider_detail'])) {
            $details .= '<br>'.Support::e($receipt['provider_detail']);
        }
        $actions = '—';
        if ($enabled) {
            $actions = $draft
                ? ($hasSource ? '<button class="btn btn-primary" type="button" data-dialog="yakovlev-diadoc-draft">Сохранить УПД в черновиках</button>'
                    : 'Для черновика нужен оформленный УПД аренды.')
                : self::button('diadoc:status','Проверить обмен','secondary')
                    .(empty($receipt['attempted']) ? '<button class="btn btn-primary" type="button" data-dialog="yakovlev-diadoc-invite">Отправить приглашение</button>' : '');
            if ($draft && isset($receipt['message']) && empty($receipt['removed'])) {
                $remove = '<button class="btn btn-secondary" type="button" data-dialog="yakovlev-diadoc-remove-draft">Удалить черновик УПД</button>';
                $actions = $production ? $remove : $actions.$remove;
            }
            if (!$draft && !empty($receipt['can_revoke'])) {
                $actions .= '<button class="btn btn-secondary" type="button" data-dialog="yakovlev-diadoc-revoke">Отозвать приглашение</button>';
            }
        }
        return '<tr><th scope="row">'.Support::e($title).'</th><td>'.Support::e($status).'</td>'
            .'<td class="registry-ui-reason">'.$details.'</td><td><div class="demo-row">'.$actions.'</div></td></tr>';
    }

    private static function diadocDraftDialog(array $record): string
    {
        $number = InvoiceDocument::number($record['number']);
        $date = (new \DateTimeImmutable($record['date']))->format('d.m.Y');
        $description = 'Сохранить УПД № '.$number.' от '.$date
            .' из текущего прогона в черновиках Диадока ИП Яковлева для ООО «ПЛАНЭКС»?';
        return '<dialog id="yakovlev-diadoc-draft" class="modal registry-ui-modal registry-ui-modal--confirmation" aria-labelledby="yakovlev-diadoc-draft-title">'
            .'<div class="modal-head"><h2 id="yakovlev-diadoc-draft-title" class="modal-title">Сохранить УПД в черновиках</h2></div>'
            .'<div class="modal-body"><p class="registry-ui-modal-text">'.Support::e($description).'</p></div>'
            .'<div class="modal-foot"><div class="modal-foot-actions"><button class="btn btn-secondary" type="button" data-dialog-close>Отмена</button>'
            .self::button('diadoc:draft','Сохранить черновик','primary').'</div></div></dialog>';
    }

    private static function command(
        ?YakovlevSandboxRun $liveRun,int $actor,?array $run,bool $canEditEdo,string $action,
        string $runId,int $revision,?YakovlevTestProgress $progress
    ): array {
        if ($liveRun && $action==='reconcile') {
            $slot = $liveRun->reconcile($runId,$revision);
            $_SESSION['yakovlev_test_notice'][$actor] = $slot;
            if (!$progress) return ['',false];
            $current = $liveRun->read();
            return [self::explain($current['results'][$slot]['status']),
                isset($current['pending']) && !YakovlevSandboxRun::canCancelUpd($current)
                    && !YakovlevSandboxRun::canRetryDeletion($current)];
        }
        if ($liveRun && $action==='retry:delete') {
            $message = $liveRun->retryDeletion($runId,$revision);
            $_SESSION['yakovlev_cleanup_notice'][$actor] = $message;
            return [$message,str_starts_with($message,'Очистка приостановлена')];
        }
        if ($liveRun && $action==='retry:upd') {
            $current=$liveRun->apply('upd',true,$runId,$revision,retry:true);
            $_SESSION['yakovlev_test_notice'][$actor]='upd';
            $status=$current['results']['upd']['status'];
            return [self::explain($status),isset($current['pending']) || str_contains($status,' · ONEC_')];
        }
        if ($action==='cleanup' || $action==='delete:sale') {
            $saleOnly = $action==='delete:sale';
            if ($liveRun) {
                $message = $liveRun->clean($runId,$revision,$saleOnly);
            } else {
                if (!$saleOnly && !$canEditEdo && (isset($run['records']['invitation']) || isset($run['records']['draft']))) {
                    throw new \RuntimeException('Недостаточно прав для очистки этапов Диадока.',403);
                }
                $_SESSION['yakovlev_testing'][$actor] = YakovlevTestRun::clean($run,$runId,$revision,$saleOnly,$progress);
                $message = $saleOnly?'Реализация удалена.':'Прогон очищен. Можно начать заново.';
            }
            $_SESSION['yakovlev_cleanup_notice'][$actor] = $message;
            return [$message,str_starts_with($message,'Очистка приостановлена')];
        }
        if (!preg_match('/\A(add|undo):([a-z]+)\z/D',$action,$parts) || !isset(YakovlevTestRun::GROUPS[$parts[2]])) {
            throw new \RuntimeException('Неизвестная операция.',400);
        }
        [, $direction, $slot] = $parts;
        if (in_array($slot,['invitation','draft'],true) && !$canEditEdo) {
            throw new \RuntimeException('Недостаточно прав для действий с Диадоком.',403);
        }
        if ($liveRun) {
            $current = $liveRun->apply($slot,$direction==='add',$runId,$revision);
        } else {
            $apply = static fn(): array=>YakovlevTestRun::apply($run,$slot,$direction==='add',$runId,$revision);
            $label = YakovlevTestRun::GROUPS[$slot][$direction==='add'?1:2];
            $current = $progress ? $progress->measure($label,$apply) : $apply();
            $_SESSION['yakovlev_testing'][$actor] = $current;
        }
        $_SESSION['yakovlev_test_notice'][$actor] = $slot;
        $status = $current['results'][$slot]['status'];
        return [self::explain($status),isset($current['pending']) || str_contains($status,' · ONEC_')];
    }

    private static function progressDialog(): string
    {
        return '<dialog id="yakovlev-progress" class="modal registry-ui-modal registry-ui-modal--probe" aria-labelledby="yakovlev-progress-title">'
            .'<div class="modal-head"><h2 id="yakovlev-progress-title" class="modal-title">Ход операции</h2></div>'
            .'<div class="modal-body demo-stack"><p data-progress-state role="status"></p>'
            .'<p>Общее время <strong data-progress-total>0,0 с</strong></p>'
            .'<div class="table-scroll registry-ui-compact-table-scroll"><table class="table registry-ui-compact-table" data-column-profile="connection-steps" aria-label="Шаги операции">'
            .'<thead><tr><th scope="col">Шаг</th><th scope="col">Состояние</th><th scope="col">Время</th></tr></thead><tbody></tbody></table></div></div>'
            .'<div class="modal-foot"><div class="modal-foot-actions"><button class="btn btn-primary" type="button" data-dialog-close disabled>Закрыть</button></div></div></dialog>';
    }

    private static function isLocal(): bool
    {
        return PHP_SAPI === 'cli-server' && !getenv('APP_STAND')
            && in_array($_SERVER['REMOTE_ADDR'] ?? '',['127.0.0.1','::1'],true);
    }

    private static function environmentPicker(string $environment): string
    {
        $html = '<form method="get" data-yakovlev-environment><input type="hidden" name="tab" value="testing"><div class="field">'
            .'<label class="field-label" for="yakovlev-test-environment">База для тестирования</label>'
            .'<div class="demo-row"><div><select id="yakovlev-test-environment" name="environment" class="field-select">';
        foreach (self::ENVIRONMENTS as $key=>$label) {
            $html .= '<option value="'.$key.'"'.($key===$environment?' selected':'').'>'.$label.'</option>';
        }
        return $html.'</select></div><button class="btn btn-secondary" type="submit">Выбрать базу</button></div></div></form>';
    }

    private static function operation(
        ?array $run,string $slot,array $group,bool $canEdit,bool $live,bool $available,bool $announce,bool $saleCanDelete,bool $production,bool $draftOpen
    ): string {
        [$title,$add,$undo] = $group;
        $result = $run['results'][$slot] ?? null;
        $status = $result ? self::resultTitle(explode(' · ONEC_',$result['status'],2)[0])
            : ($run ? ($available?'Не запущен':'Не подключён') : '—');
        if ($production) $status = str_replace(['в демобазе','из демобазы'],['в боевой 1С','из боевой 1С'],$status);
        $tone = match (true) {
            str_starts_with($status,'Ошибка') => ' registry-ui-error',
            $result && ($run['records'][$slot]['status']??null)===$result['status'] => ' registry-ui-success',
            !$result => ' registry-ui-missing',
            default => '',
        };
        $html = '<tr><th scope="row">'.Support::e($title).'</th><td><div class="registry-ui-value"'
            .($announce?' role="status"':'').'><span class="registry-ui-status'.$tone.'">'.Support::e($status).'</span>';
        if ($result) $html .= self::summary($result);
        $html .= '</div></td><td>';
        $html .= $result ? self::evidence($run,$slot,$result,$canEdit,$production) : '<span class="registry-ui-missing">—</span>';
        $html .= '</td><td>';
        if (!$run || !$available || !$canEdit) {
            return $html.'<span class="registry-ui-missing">—</span></td></tr>';
        }
        if (isset($run['pending'])) {
            $waitingFor = $run['pending']['kind'];
            if ($waitingFor===$slot) return $html.self::pendingActions($run,$draftOpen).'</td></tr>';
            if (($run['pending']['operation']??null)==='delete' && in_array($slot,YakovlevSandboxRun::cleanupOrder($run),true)) {
                $hint = 'Сначала завершите удаление на шаге «'.YakovlevTestRun::GROUPS[$waitingFor][0].'».';
                return $html.'<span class="registry-ui-secondary">'.Support::e($hint).'</span></td></tr>';
            }
            return $html.'<span class="registry-ui-missing">—</span></td></tr>';
        }
        $problem = $live ? YakovlevSandboxRun::problem(...) : YakovlevTestRun::problem(...);
        $addProblem = $problem($run,$slot,true);
        $undoProblem = $draftOpen ? 'Сначала удалите черновик Диадока.' : $problem($run,$slot,false);
        $html .= '<div class="demo-row">';
        if ($addProblem===null) {
            if ($slot==='sale') $add = isset($run['records']['sale'])?'Провести реализацию':'Создать и провести';
            if ($live && $slot==='party' && isset($run['reference']['rent'])) $add = 'Создать учебную карточку ПЛАНЭКС';
            if ($slot==='invoice' && isset($run['reference'])) {
                $add = isset($run['records']['invoice'])?'Провести счёт':'Создать и провести счёт';
            }
            $html .= self::button('add:'.$slot,$add,'primary');
        }
        if ($undoProblem===null && !($slot==='invoice' && $addProblem===null)) {
            if ($live && $slot==='party' && YakovlevSandboxRun::hasBorrowedParty($run)) $undo = 'Убрать карточку из прогона';
            $html .= self::button('undo:'.$slot,$undo,'secondary');
        }
        if ($saleCanDelete) {
            $html .= '<button type="button" class="btn btn-secondary" data-dialog="yakovlev-delete-sale">Удалить реализацию</button>';
        }
        if ($addProblem!==null && $undoProblem!==null && !$saleCanDelete) {
            $hint = isset($run['records'][$slot]) ? $undoProblem : $addProblem;
            $html .= '<span class="registry-ui-secondary">'.Support::e($hint).'</span>';
        }
        return $html.'</div></td></tr>';
    }

    private static function button(string $action,string $label,string $style): string
    {
        return '<button class="btn btn-'.$style.'" type="submit" name="test_action" value="'.$action.'">'
            .Support::e($label).'</button>';
    }

    private static function confirm(string $id,string $title,string $action,string $description,string $style='danger'): string
    {
        return '<dialog id="'.$id.'" class="modal registry-ui-modal registry-ui-modal--confirmation" aria-labelledby="'.$id.'-title">'
            .'<div class="modal-head"><h2 id="'.$id.'-title" class="modal-title">'.$title.'</h2></div>'
            .'<div class="modal-body"><p class="registry-ui-modal-text">'.$description.'</p></div>'
            .'<div class="modal-foot"><div class="modal-foot-actions">'
            .'<button type="button" class="btn btn-secondary" data-dialog-close>Отмена</button>'
            .self::button($action,$title,$style).'</div></div></dialog>';
    }

    private static function summary(array $result): string
    {
        $e = Support::e(...);
        $date = date('d.m.Y',strtotime($result['date']));
        $caption = isset($result['number']) ? '№ '.$result['number'].' · '.$date : $date;
        $html = '<p class="registry-ui-secondary">'.$e($caption).'</p>';
        if (isset($result['gross'])) {
            $html .= '<p class="registry-ui-secondary">'.$e(RegistryView::money($result['gross']).' ₽ · НДС '
                .RegistryView::money($result['vat']).' ₽').'</p>';
        }
        if (isset($result['basis_number'])) {
            $html .= '<p class="registry-ui-secondary">'.$e('По документу № '.$result['basis_number']).'</p>';
        }
        if (isset($result['recipient'])) $html .= '<p class="registry-ui-secondary">'.$e($result['recipient']).'</p>';
        return $html;
    }

    private static function evidence(array $run,string $slot,array $result,bool $canEdit,bool $production): string
    {
        $e = Support::e(...);
        $html = '';
        $record = $run['records'][$slot]??null;
        $reference = isset($run['reference']) && !isset($run['pending']);
        $downloadUrl = self::URL.($production?'&amp;environment=production':'');
        if ($slot==='upd' && $canEdit && $record && ($reference || isset($record['xml']))
            && (!isset($run['reference']['rent']) || YakovlevSandboxRun::hasRentalUpd($run))) {
            $html .= '<p><a href="'.$downloadUrl.'&amp;xml='.$e($record['id']).'" download>Скачать учебный XML</a></p>';
        }
        if ($slot==='invoice' && $canEdit && $reference && $record) {
            $html .= '<p><a href="'.$downloadUrl.'&amp;pdf='.$e($record['id']).'" download>Скачать PDF для сверки</a></p>';
        }
        if ($slot==='contract' && !empty($result['description'])) {
            $html .= '<p class="registry-ui-secondary">'.$e($result['description']).'</p>';
            if (!empty($result['terms'])) $html .= '<p class="registry-ui-secondary">'.$e($result['terms']).'</p>';
        }
        if ($record && isset($run['reference']['rent']) && in_array($slot,['invoice','sale','upd'],true)) {
            $html .= '<p class="registry-ui-secondary">'.$e($run['records']['invoice']['lines'][0]['description']).'</p>';
        }
        $wrap = static fn(string $value): string=>str_replace('-','-<wbr>',Support::e($value));
        $html .= '<p class="registry-ui-secondary registry-ui-reason">ID '.$wrap($result['id']).'</p>';
        if (isset($result['basis'])) $html .= '<p class="registry-ui-secondary registry-ui-reason">Основание '.$wrap($result['basis']).'</p>';
        if (str_contains($result['status'],' · ONEC_')) {
            $html .= '<p class="registry-ui-secondary">'.$e(self::explain($result['status'])).'</p>';
        }
        if ($slot==='draft') {
            foreach (array_keys($result['files']) as $name) {
                $html .= '<p class="registry-ui-secondary">'.str_replace('_','_<wbr>',$e($name)).'</p>';
            }
        }
        return $html;
    }

    private static function explain(string $status): string
    {
        [$summary,$code] = array_pad(explode(' · ',$status,2),2,null);
        $summary = self::resultTitle($summary);
        if ($code===YakovlevSandbox::NETWORK_TIMEOUT) {
            return rtrim($summary,'.').'. '.YakovlevSandbox::TIMEOUT_MESSAGE.' ('.$code.')';
        }
        if ($code==='ONEC_YAKOVLEV_PRODUCTION_PARTY_EXISTS') {
            return 'В рабочей 1С уже есть контрагент с этим ИНН. Учебный дубль не создан.';
        }
        if ($code==='ONEC_SANDBOX_FOREIGN_DEPENDENCY') {
            return 'Запись осталась в 1С, потому что с ней связан другой документ.';
        }
        if ($code==='ONEC_SANDBOX_UPD_ALREADY_LINKED') {
            return 'С реализацией связан другой УПД. Проверьте его в 1С.';
        }
        if ($code!==null && preg_match('/\AONEC_SANDBOX_CREATE_HTTP_([45]\d\d)\z/D',$code,$http)) {
            return $summary.' 1С вернула HTTP '.$http[1].' при создании документа.';
        }
        if ($code!==null && preg_match('/\AONEC_SANDBOX_DELETE_HTTP_([45]\d\d)\z/D',$code,$http)) {
            return $summary.' 1С вернула HTTP '.$http[1].' при удалении.';
        }
        $accessFailure = $code!==null ? YakovlevSandbox::accessFailure($code) : null;
        if ($accessFailure!==null) return $accessFailure;
        return $code===null ? $summary : $summary.' · '.$code;
    }

    private static function resultTitle(string $status): string
    {
        return str_starts_with($status,'Исход требует сверки') ? YakovlevSandboxRun::UNCONFIRMED : $status;
    }
}
