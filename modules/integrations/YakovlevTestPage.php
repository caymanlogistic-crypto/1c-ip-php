<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\{Auth,Http,View};

final class YakovlevTestPage
{
    private const URL = '/connections/onec-yakovlev?tab=testing';
    private const ENVIRONMENTS = ['test'=>'Тестовая база','production'=>'Боевая база'];

    public static function handle(array $tabs, bool $canEditOnec): string
    {
        $environment = $_GET['environment'] ?? 'test';
        if (!is_string($environment) || !isset(self::ENVIRONMENTS[$environment])) {
            throw new \RuntimeException('Неизвестная база для проверки.',400);
        }
        $local = $environment === 'test' && self::isLocal();
        $actor = (int)Auth::user()['id'];
        $canEditEdo = $canEditOnec && PageView::canEdit('diadoc','integrations.write');
        $sandbox = $environment==='test' ? YakovlevSandbox::configured() : null;
        $live = $sandbox && $canEditOnec && $actor===$sandbox->actor && Auth::user()['role']==='admin';
        $liveRun = $live ? new YakovlevSandboxRun($sandbox,$actor) : null;
        $run = $local ? ($_SESSION['yakovlev_testing'][$actor] ??= YakovlevTestRun::start()) : $liveRun?->read();
        $url = self::URL.'&environment='.$environment;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Http::checkCsrf();
            if ((!$local && !$live) || !$canEditOnec || ($_POST['environment'] ?? null) !== 'test') {
                throw new \RuntimeException('Запуск доступен в демобазе назначенному администратору.',403);
            }
            $action = $_POST['test_action'] ?? null;
            $runId = $_POST['run'] ?? null;
            $revision = filter_var($_POST['revision'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if (!is_string($runId) || $revision === false) throw new \RuntimeException('Недействительная форма прогона.',400);
            if ($liveRun && $action==='reconcile') {
                $_SESSION['yakovlev_test_notice'][$actor] = $liveRun->reconcile($runId,$revision);
                Http::redirect($url);
            }
            if (!is_string($action) || !preg_match('/\A(add|undo):(party|invoice|sale|upd|invitation|draft)\z/D',$action,$parts)) {
                throw new \RuntimeException('Неизвестная операция.',400);
            }
            if (in_array($parts[2],['invitation','draft'],true) && !$canEditEdo) {
                throw new \RuntimeException('Недостаточно прав для действий с Диадоком.',403);
            }
            if ($liveRun) {
                $liveRun->apply($parts[2],$parts[1]==='add',$runId,$revision);
            } else {
                $_SESSION['yakovlev_testing'][$actor] = YakovlevTestRun::apply($run,$parts[2],$parts[1]==='add',$runId,$revision);
            }
            $_SESSION['yakovlev_test_notice'][$actor] = $parts[2];
            Http::redirect($url);
        }
        if (isset($_GET['xml'])) {
            $upd = $run['records']['upd'] ?? null;
            if (!$canEditOnec || !$upd || $_GET['xml'] !== $upd['id']) {
                throw new \RuntimeException('Учебный УПД не найден.',404);
            }
            header('Content-Type: application/xml; charset=windows-1251');
            header('Content-Disposition: attachment; filename="'.$upd['filename'].'"');
            header('Cache-Control: private, no-store');
            echo $upd['xml'];
            exit;
        }

        $notice = $run ? ($_SESSION['yakovlev_test_notice'][$actor] ?? null) : null;
        if ($run) unset($_SESSION['yakovlev_test_notice'][$actor]);
        $party = YakovlevTestRun::PARTY;
        $body = PageView::header(YakovlevImport::TITLE,'Проверка цепочки 1С и Диадока','').PageView::tabs($tabs,'testing');
        $body .= '<section class="demo-stack" role="tabpanel" aria-label="Тестирование">'
            .'<section class="table-card registry-ui-card panel-section">'
            .'<h2 class="section-title">Подключение для проверки</h2>'
            .self::environmentPicker($environment)
            .'<p class="registry-ui-primary">'.Support::e($party['name'].' · ИНН '.$party['inn'].' · КПП '.$party['kpp']).'</p>'
            .'<p class="registry-ui-secondary">1С · '.($sandbox?'демобаза /yakovlev_odata':($local?'локальная модель тестовой базы':self::ENVIRONMENTS[$environment]))
            .' · Диадок · '.($local?'подставной ящик':'действия недоступны').'</p>'
            .'<div class="form-alert alert-info" role="status"><span class="alert-mark" aria-hidden="true">i</span>'
            .'<div class="alert-body"><div class="alert-body-title">'.($local
                ? 'Тестовые операции выполняются в этой сессии ERP. Внешние запросы отключены.'
                : ($live ? 'Действия записываются в демобазу 1С. Диадок отключён.' : 'Операции записи для выбранной базы недоступны.')).'</div></div></div></section>';
        if ($notice !== null && isset($run['results'][$notice])) {
            $body .= '<div class="form-alert alert-info" role="status"><span class="alert-mark" aria-hidden="true">i</span>'
                .'<div class="alert-body"><div class="alert-body-title">'.Support::e(
                    YakovlevTestRun::GROUPS[$notice][0].' · '.$run['results'][$notice]['status']
                ).'</div></div></div>';
        }
        $body .= '<form method="post" action="'.Support::e($url).'" class="demo-stack">'
            .'<input type="hidden" name="_csrf" value="'.Support::e(Http::csrf()).'">'
            .'<input type="hidden" name="environment" value="'.$environment.'">'
            .'<input type="hidden" name="run" value="'.Support::e($run['id'] ?? '').'">'
            .'<input type="hidden" name="revision" value="'.($run['revision'] ?? 0).'">';
        if ($liveRun && isset($run['pending'])) {
            $body .= '<section class="table-card registry-ui-card panel-section">'
                .'<h2 class="section-title">Сверка результата</h2>'
                .'<p class="registry-ui-secondary">'.Support::e('ID в 1С '.$run['pending']['id']).'</p>'
                .'<button type="submit" name="test_action" value="reconcile" class="btn btn-secondary">Сверить в 1С</button>'
                .'</section>';
        }
        foreach (YakovlevTestRun::GROUPS as $slot=>$group) {
            $canEdit = in_array($slot,['invitation','draft'],true) ? $canEditEdo : $canEditOnec;
            $body .= self::operation($run,$slot,$group,$canEdit,$live);
        }
        $body .= '</form></section>';
        return View::page(YakovlevImport::TITLE,$body,'connection-onec-yakovlev');
    }

    private static function isLocal(): bool
    {
        return PHP_SAPI === 'cli-server' && !getenv('APP_STAND')
            && in_array($_SERVER['REMOTE_ADDR'] ?? '',['127.0.0.1','::1'],true);
    }

    private static function environmentPicker(string $environment): string
    {
        $html = '<form method="get" class="form-grid-2"><input type="hidden" name="tab" value="testing">'
            .'<label class="field"><span class="field-label">База для тестирования</span>'
            .'<select name="environment" class="field-select">';
        foreach (self::ENVIRONMENTS as $key=>$label) {
            $html .= '<option value="'.$key.'"'.($key===$environment?' selected':'').'>'.$label.'</option>';
        }
        return $html.'</select></label><div class="inline-actions">'
            .'<button class="btn btn-secondary" type="submit">Выбрать базу</button></div></form>';
    }

    private static function operation(?array $run,string $slot,array $group,bool $canEdit,bool $live): string
    {
        [$title,$add,$undo] = $group;
        $e = Support::e(...);
        $result = $run['results'][$slot] ?? null;
        $html = '<section class="table-card registry-ui-card panel-section">'
            .'<h2 class="section-title">'.$e($title).'</h2>';
        if ($result) {
            $details = [$result['status']];
            if (isset($result['number'])) $details[] = '№ '.$result['number'];
            $details[] = date('d.m.Y',strtotime($result['date']));
            if (isset($result['gross'])) {
                $details[] = RegistryView::money($result['gross']).' ₽, НДС 22% · '.RegistryView::money($result['vat']).' ₽';
            }
            if (isset($result['recipient'])) $details[] = $result['recipient'];
            $html .= '<p class="registry-ui-primary">'.$e(implode(' · ',$details)).'</p>'
                .'<p class="registry-ui-secondary">'.$e('ID '.$result['id'].(isset($result['basis'])?' · основание '.$result['basis']:'')).'</p>';
            if ($slot==='draft') {
                $files = array_map(static fn(string $name): string=>str_replace('_','_<wbr>',Support::e($name)),array_keys($result['files']));
                $html .= '<p class="registry-ui-secondary">Файлов в комплекте: '.count($files).' · '.implode(', ',$files).'</p>';
            }
            if ($slot==='upd' && $canEdit && isset($run['records']['upd'])) {
                $html .= '<p><a href="'.self::URL.'&amp;xml='.$e($result['id']).'">Скачать учебный XML</a></p>';
            }
        }
        $html .= '<div class="inline-actions">';
        foreach (['add'=>$add,'undo'=>$undo] as $operation=>$label) {
            $problem = !$run?'Подключение для записи недоступно.':(!$canEdit?'Нет права редактирования.':
                ($live ? YakovlevSandboxRun::problem($run,$slot,$operation==='add') : YakovlevTestRun::problem($run,$slot,$operation==='add')));
            $hintId = 'test-'.$slot.'-'.$operation;
            $html .= '<div class="field"><button type="submit" class="btn btn-secondary" name="test_action" value="'.$operation.':'.$slot.'"'
                .($problem!==null?' disabled aria-describedby="'.$hintId.'"':'').'>'.$e($label).'</button>';
            if ($problem!==null) $html .= '<span class="field-msg" id="'.$hintId.'">'.$e($problem).'</span>';
            $html .= '</div>';
        }
        return $html.'</div></section>';
    }
}
