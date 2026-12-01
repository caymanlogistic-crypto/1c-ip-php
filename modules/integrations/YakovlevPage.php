<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\{Auth,DB,Http,View};

final class YakovlevPage
{
    private const URL = '/connections/onec-yakovlev';

    public static function handle(): string
    {
        Auth::requirePermission('integrations.read');
        $tabs = YakovlevImport::TABS + ['history'=>'Журнал загрузок','testing'=>'Тестирование'];
        $tab = (string)($_GET['tab']??'parties');
        if (!isset($tabs[$tab])) throw new \RuntimeException('Вкладка не найдена',404);
        $canImport = PageView::canEdit(YakovlevImport::PROVIDER,'integrations.write');
        if ($tab === 'testing') return YakovlevTestPage::handle($tabs,$canImport);
        $db = DB::pdo();
        if (($_SERVER['REQUEST_METHOD']??'GET') === 'POST') {
            if (!$canImport) throw new \RuntimeException('Нет права на импорт',403);
            Http::checkCsrf();
            $actor = (int)Auth::user()['id'];
            $from = (string)($_POST['from']??'');
            $to = (string)($_POST['to']??'');
            try {
                $result = (new YakovlevImport($db,Config::store()))->import($tab,$from,$to,$actor,(string)($_POST['request_key']??''));
                $_SESSION['yakovlev_notice'] = match($result['status']) {
                    'success' => 'Сохранено записей: '.$result['coverage']['records_imported'].'.',
                    'pending' => 'Этот запуск уже зарегистрирован. Проверьте журнал загрузок.',
                    default => 'Этот запуск завершился ошибкой. Подробности в журнале загрузок.',
                };
                if ($result['status']==='success' && isset($result['coverage']['party_requisites'])) {
                    $_SESSION['yakovlev_notice'] .= ' '.self::partySummary($result['coverage']['party_requisites']).'.';
                }
            } catch (\Throwable $error) {
                $_SESSION['yakovlev_notice'] = match($error->getMessage()) {
                    'IMPORT_BUSY' => 'Загрузка уже выполняется.',
                    'INVALID_IMPORT_PERIOD' => 'Проверьте даты. Выберите период продолжительностью до года.',
                    'AUTH_REQUIRED' => '1С отклонила доступ.',
                    'YAKOVLEV_READ_NOT_ENABLED' => 'Чтение на этом сервере пока не настроено.',
                    'NETWORK_OR_TLS_FAILED','TIME_LIMIT','REQUEST_BUDGET','YAKOVLEV_IMPORT_LIMIT','RESPONSE_TOO_LARGE'
                        => 'Не удалось получить всю выборку. Для документов попробуйте меньший период.',
                    default => 'Импорт не выполнен. Проверьте доступность 1С и данные источника.',
                };
                error_log('Yakovlev import: '.(preg_match('/^[A-Z_]+$/D',$error->getMessage())?$error->getMessage():get_class($error)));
            }
            Http::redirect(self::URL.'?tab='.$tab);
        }
        $e = Support::e(...);
        $action = $canImport && $tab !== 'history'
            ? '<button class="btn btn-primary" type="button" data-dialog="yakovlev-import">Загрузить из 1С</button>'
            : '';
        $body = PageView::header(YakovlevImport::TITLE,'Чтение из 1С и сохранение данных в системе',$action);
        $notice = $_SESSION['yakovlev_notice']??null;
        unset($_SESSION['yakovlev_notice']);
        if ($notice !== null) $body .= '<div role="status" class="form-alert alert-info"><span class="alert-mark" aria-hidden="true">!</span><div class="alert-body"><div class="alert-body-title">'.$e($notice).'</div></div></div>';
        $body .= PageView::tabs($tabs,$tab);
        $body .= self::registry($db,$tab);
        if ($action !== '') $body .= self::importForm($tab);
        if (isset($_GET['document'])) $body .= RegistryView::detail(YakovlevImport::PROVIDER,(string)$_GET['document']);
        $body .= '<script defer src="/design/system/palette-runtime.js"></script><script defer src="/design/system/registry-interactions.js"></script>';
        return View::page(YakovlevImport::TITLE,$body,'connection-onec-yakovlev',['connection-onec-ui.js']);
    }

    private static function importForm(string $tab): string
    {
        $today = new \DateTimeImmutable('today',new \DateTimeZone('Europe/Moscow'));
        $first = YakovlevImport::FIRST_DAY;
        $end = $today->format('Y-m-d');
        $from = max($first,min(YakovlevImport::DEFAULT_FROM,$end),$today->modify('-366 days')->format('Y-m-d'));
        $html = '<dialog id="yakovlev-import" aria-labelledby="yakovlev-import-title" class="modal registry-ui-modal registry-ui-modal--confirmation">'
            .'<form method="post" action="'.self::URL.'?tab='.$tab.'" class="registry-ui-modal-form">'
            .'<input type="hidden" name="_csrf" value="'.Support::e(Http::csrf()).'">'
            .'<input type="hidden" name="request_key" value="'.Support::uuid().'">'
            .'<div class="modal-head"><h2 class="modal-title" id="yakovlev-import-title">'.Support::e(YakovlevImport::TABS[$tab]).'</h2>'
            .'<button class="modal-close" type="button" data-dialog-close aria-label="Закрыть">×</button></div>'
            .'<div class="modal-body registry-ui-modal-grid">';
        if ($tab !== 'parties') {
            foreach (['from'=>['Начало периода',$from],'to'=>['Конец периода',$end]] as $key=>[$label,$value]) {
                $id = 'yakovlev-'.$key;
                $html .= '<div class="field"><label class="field-label" for="'.$id.'">'.$label.'</label><input class="field-input" id="'.$id.'" type="date" name="'.$key.'" min="'.$first.'" max="'.$end.'" value="'.$value.'" required></div>';
            }
        } else {
            $html .= '<p class="registry-ui-modal-text">ERP загрузит справочник 1С и дополнит пустые КПП и адреса в связанных карточках организаций. Расхождения будут отмечены в журнале загрузок.</p>';
        }
        return $html.'</div><div class="modal-foot"><div class="modal-foot-actions">'
            .'<button type="button" class="btn btn-secondary" data-dialog-close>Отмена</button>'
            .'<button type="submit" class="btn btn-primary">Загрузить из 1С</button></div></div></form></dialog>';
    }

    private static function registry(\PDO $db, string $tab): string
    {
        $e = Support::e(...);
        $history = $tab === 'history';
        $parties = $tab === 'parties';
        $search = mb_substr(trim((string)($_GET['q']??'')),0,200);
        $page = max(1,min(100000,(int)($_GET['page']??1)));
        $offset = ($page-1)*50;
        $args = [YakovlevImport::PROVIDER];
        $where = 'provider=?';
        if (!$history) {
            if ($tab === 'bank') $where .= " AND account_id IN ('bank_in','bank_out')";
            else { $where .= ' AND account_id=?'; $args[] = $tab; }
            if ($search !== '') {
                $where .= ' AND (number LIKE ? OR title LIKE ?';
                array_push($args,'%'.$search.'%','%'.$search.'%');
                if ($parties && preg_match('/^\d{9}$/D',$search)) {
                    $where .= ' OR EXISTS (SELECT 1 FROM external_document_details x WHERE x.document_id=external_documents.id AND x.search_text LIKE ?)';
                    $args[]='%→ КПП '.$search.'%';
                }
                $where .= ')';
            }
        }
        $table = $history?'integration_runs':'external_documents';
        $query = $db->prepare("SELECT COUNT(*) FROM $table WHERE $where");
        $query->execute($args);
        $count = (int)$query->fetchColumn();
        $order = $history?'created_at DESC,id':($parties?'title,id':'document_date DESC,number DESC,id');
        $columns = $history?'id,operation,status,result_code,created_at,finished_at,coverage_json':'id,number,title,document_date,amount,status';
        if ($parties) $columns .= ',raw_path,raw_sha256';
        $query = $db->prepare("SELECT $columns FROM $table WHERE $where ORDER BY $order LIMIT 50 OFFSET $offset");
        $query->execute($args);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        [$labels,$spec] = self::columns($tab);
        $next = $offset+50<$count?'?'.http_build_query(['tab'=>$tab,'page'=>$page+1,'q'=>$search]):'';
        $profile = 'yakovlev-'.$tab;
        $html = '<section role="tabpanel" data-registry-id="'.$profile.'" class="table-card registry-ui-card registry-ui-sticky-table registry-ui-sticky-table--wide-scroll registry-ui-scroll"><div class="table-toolbar registry-ui-toolbar">'
            .'<div class="found-label">Найдено: <b>'.$count.'</b> · показано: <b id="visible-count">'.count($rows).'</b></div>';
        if (!$history) $html .= '<form method="get" class="toolbar-right"><input type="hidden" name="tab" value="'.$tab.'">'.\Modules\Rental\DirectoryUi::search($search,true).'</form>';
        $html .= '</div><div class="table-scroll" role="region" tabindex="0" aria-label="Сохранённые данные">'
            .'<table class="table registry-ui-table registry-ui-data registry-ui-data--columns" data-column-profile="'.$profile.'" data-column-spec="'.$e(Support::json($spec)).'"><thead><tr>';
        foreach ($labels as $label) $html .= '<th scope="col">'.$e($label).'</th>';
        $html .= '</tr></thead><tbody id="records-body" data-onec-next="'.$e($next).'">';
        $store = $parties ? Config::store() : null;
        foreach ($rows as $row) {
            if ($history) {
                $values = self::journalValues($row);
            } else {
                $values = $parties?self::partyValues($store,$row)
                    :[date('d.m.Y',strtotime($row['document_date'])),$row['number'],$row['title'],RegistryView::money($row['amount']),$row['status']];
            }
            $url = '?tab='.$tab.'&document='.$row['id'];
            $attrs = $history?'':' tabindex="0" data-connection-document="'.$e($url).'" aria-label="'.$e('Открыть '.($parties?$row['title']:$row['number'])).'"';
            $html .= '<tr data-onec-row-key="'.$e($row['id']).'"'.$attrs.'>';
            foreach ($values as $index=>$value) {
                $html .= '<td><div class="registry-ui-value"><span class="'.($labels[$index]==='Сумма'?'registry-ui-money':'registry-ui-primary').'">'.$e($value).'</span></div></td>';
            }
            $html .= '</tr>';
        }
        if (!$rows) $html .= '<tr><td colspan="'.count($labels).'">Данных пока нет.</td></tr>';
        return $html.'</tbody></table></div></section><div id="onec-load-feedback" aria-live="polite"></div>';
    }

    private static function partyValues(PrivateStore $store,array $row): array
    {
        $record=[];
        try {
            $record=Support::decode($store->read($row['raw_path'],$row['raw_sha256']))['fields']['record'] ?? [];
        } catch (\RuntimeException $error) {
            if (!in_array($error->getMessage(),['PRIVATE_FILE_MISSING','PRIVATE_FILE_CORRUPT'],true)) throw $error;
        }
        return [trim((string)($record['НаименованиеПолное'] ?? '')) ?: $row['title'], $row['number'] ?: '—',
            trim((string)($record['КПП'] ?? '')) ?: '—', $row['status']];
    }

    private static function columns(string $tab): array
    {
        $definitions = match($tab) {
            'history' => [
                ['Запуск','text','long'],['Завершение','text','long'],['Раздел','text','long'],
                ['Период','text','long'],['Результат','text','long'],['Получено из 1С','text','long'],
                ['Изменения в архиве','text','flex'],['Карточки ERP','text','long'],
            ],
            'parties' => [['Контрагент','text','flex'],['ИНН','identifier','code'],['КПП из 1С','identifier','code'],['Статус','text','long']],
            default => [['Дата','date','short'],['Номер','identifier','code'],['Документ','text','flex'],
                ['Сумма','money','short'],['Статус','text','long']],
        };
        $spec = [];
        foreach ($definitions as $index=>[, $type, $size]) $spec[] = ['key'=>'column_'.$index,'type'=>$type,'size'=>$size];
        return [array_column($definitions,0),$spec];
    }

    private static function journalValues(array $row): array
    {
        $coverage = json_decode($row['coverage_json']??'{}',true);
        $scope = $coverage['scope']??[];
        $section = substr($scope['kind']??'',9);
        $start = $row['operation']==='yakovlev-load' ? date('d.m.Y H:i:s',strtotime($row['created_at'])) : 'Не записан';
        $finish = $row['finished_at'] ? date('d.m.Y H:i:s',strtotime($row['finished_at'])) : '—';
        $period = match(true) {
            isset($scope['from'],$scope['to']) => date('d.m.Y',strtotime($scope['from'])).' — '.date('d.m.Y',strtotime($scope['to'])),
            $section==='parties' => 'Весь справочник',
            default => '—',
        };
        $status = match($row['status']) {
            'success' => 'Сохранено',
            'pending' => time()-strtotime($row['created_at'])<300?'Выполняется':'Завершение не подтверждено',
            'failed' => match($row['result_code']) {
                'IMPORT_BUSY' => 'Пропущено: уже идёт загрузка',
                'AUTH_REQUIRED' => 'Ошибка доступа к 1С',
                'YAKOVLEV_READ_NOT_ENABLED' => 'Чтение не настроено',
                'NETWORK_OR_TLS_FAILED','TIME_LIMIT' => 'Ошибка связи с 1С',
                default => 'Ошибка загрузки',
            },
            default => 'Завершение не подтверждено',
        };
        $byKind = $coverage['evidence']['received_by_kind']??[];
        $downloaded = [];
        foreach (['parties'=>'Контрагентов','bank_in'=>'Поступлений','bank_out'=>'Списаний','invoices'=>'Счетов'] as $kind=>$label) {
            if (isset($byKind[$kind])) $downloaded[] = $label.' '.$byKind[$kind];
        }
        if (!$downloaded && $row['status']==='success') $downloaded[] = (string)($coverage['records_imported']??0);
        $stats = $coverage['changes']??null;
        $summary = $stats===null?'—':'Новых '.$stats['new'].' · Изменено '.$stats['changed'].' · Без изменений '.$stats['unchanged'];
        if (($stats['missing']??0)>0) $summary .= ' · Исчезло '.$stats['missing'];
        if (($stats['returned']??0)>0) $summary .= ' · Вернулось '.$stats['returned'];
        $requisites = isset($coverage['party_requisites']) ? self::partySummary($coverage['party_requisites']) : '—';
        $sectionLabel = YakovlevImport::TABS[$section]??'—';
        if (($scope['trigger']??null)==='hourly') $sectionLabel .= ' · По расписанию';
        return [$start,$finish,$sectionLabel,$period,$status,implode(' · ',$downloaded)?:'—',$summary,$requisites];
    }

    private static function partySummary(array $summary): string
    {
        return 'Дополнено '.$summary['updated'].' · Требуют сверки '.$summary['review'];
    }
}
