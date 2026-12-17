<?php
declare(strict_types = 1);
namespace Modules\Rental;
use App\{Auth, DB, Http, View};
use RuntimeException;
final class AddendumController {
    private static function record(int $id):array {
        Access::document($id);
        return Controller::query('SELECT d.*,c.number base_number,p.name party_name FROM rental_documents d JOIN contracts c ON c.id=d.contract_id JOIN parties p ON p.id=c.party_id WHERE d.id=?', [
            $id
        ])[0] ?? throw new RuntimeException('ДС не найдено.', 404);
    }
    public static function listing():string {
        Auth::requirePermission('rental.read');
        Access::pages([
            'contracts',
            'contracts-active',
            'approvals'
        ]);
        $id = (int)($_GET['contract_id'] ?? 0);
        $c = $id?Access::contract($id):null;
        $manualReview = ($_GET['review'] ?? '')==='manual';
        $rows=[];
        $recorded=[];
        $filter = $manualReview ? " AND d.status='draft' AND JSON_CONTAINS_PATH(d.source_json,'one','$.manual_review')" : '';
        foreach (Controller::query("SELECT d.*,c.number base_number,EXISTS(SELECT 1 FROM rental_files f
            WHERE f.entity_type='document' AND f.entity_id=d.id AND f.kind='signed-addendum') has_signed_file
            FROM rental_documents d JOIN contracts c ON c.id=d.contract_id WHERE (?=0 OR d.contract_id=?) AND "
            .WorkspaceReset::visibleSql('d').$filter.' ORDER BY d.id DESC', [
            $id,
            $id
        ]) as $d) {
            try {
                Access::document((int)$d['id']);
            }
            catch (RuntimeException $e) {
                if ($e->getCode() === 403)continue;
                throw $e;
            }
            $number=(string)($d['number'] ?? '');
            $label=LeaseCalculationAddenda::label($number);
            if ($label!=='') $recorded[$label]=true;
            $caption=$label!=='' ? 'ДС №'.substr($label,strlen('ДС')) : ($number!=='' ? 'ДС №'.$number : 'ДС');
            $title=Controller::link('/rental/document?id='.$d['id'],$caption.' от '.Documents::dateText($d['document_date']));
            if ($c && in_array($d['status'],['signed','applied'],true) && $d['has_signed_file']) {
                $file=null;
                if ($d['status']==='signed' && !$d['applied']) {
                    try {
                        $file=Evidence::findLatest(DB::pdo(),'document',(int)$d['id'],'signed-addendum',(int)$d['version']-1);
                    } catch (RuntimeException $error) {
                        if ($error instanceof \PDOException) throw $error;
                    }
                }
                $title.='<div>'.($file
                    ? Controller::link('/rental/download?id='.$file['id'],'Скачать подписанный файл')
                    : Controller::link('/rental/addendum-preview?id='.$d['id'],'Подписанные файлы')).'</div>';
            }
            $stage=$d['status']==='signed' ? 'Подписано' : ManualAddendum::stage($d);
            $row = [
                $title,
                View::e($stage.($d['applied']?' · условия применены':'')),
                View::e(Documents::dateText($d['effective_date']))
            ];
            if ($c) {
                $row[] = implode('<br>',array_map(View::e(...),AddendumChanges::describe(DB::pdo(),$d,$c)));
            }
            if ($manualReview) {
                if (!$c) $row[] = Controller::link('/rental/contract?id='.$d['contract_id'],'№'.$d['base_number']);
                $row[] = View::e(ManualAddendum::reason($d));
            }
            $rows[] = $row;
        }
        $actions = $c?RentalUI::button('Открыть договор', '/rental/contract?id='
        . $id):'';
        if ($c && $c['status'] === 'active' && in_array(Auth::user()['role'], [
            'admin',
            'manager'
        ], true))$actions.=RentalUI::button('Создать допсоглашение', '/rental/addendum-form?contract_id='
        . $id, true);
        $columns = ['Документ','Стадия','Вступает в силу'];
        if ($c) $columns[] = 'Что изменилось';
        if ($manualReview) {
            if (!$c) $columns[] = 'Договор';
            $columns[] = 'Причина сверки';
        }
        if (!$manualReview && in_array(Auth::user()['role'],['manager','admin'],true)) {
            $actions.=RentalUI::button('ДС на ручной сверке','/rental/documents?review=manual');
        }
        $sourceNote='';
        if ($c && !$manualReview) {
            $archived=ArchivedAddendumFile::all(DB::pdo(),$id);
            foreach ($archived as $label=>$file) {
                $rows[]=[
                    View::e('ДС №'.substr($label,strlen('ДС'))).'<div>'
                        .Controller::link('/rental/download?id='.$file['id'],'Скачать архивный PDF').'</div>',
                    'Подписанный файл из архива','—','—',
                ];
            }
            $referenced=ArchivedAddendumFile::references(DB::pdo(),$c,array_keys($recorded));
            if ($referenced) {
                $sourceNote=RentalUI::alert('ДС по действующим условиям: '.implode(', ',$referenced),
                    'Номер указан в исходном реестре.');
                $user=Auth::user();
                if (in_array($user['role'],['manager','admin'],true) && Auth::can('rental.write')
                    && (empty($user['grants_configured']) || $user['role']==='admin'
                        || (!empty($user['workflow_role']) && \App\PagePolicy::level('rental.contracts-active',$user)>=2))) {
                    foreach (array_diff($referenced,array_keys($archived)) as $label) {
                        $sourceNote.=ArchivedAddendumFile::form($c,$label);
                    }
                }
            }
        }
        return RentalUI::modal(($manualReview?'ДС на ручной сверке':($c?'История допсоглашений':'Допсоглашения'))
        . ($c?' · '
        . $c['number']:''), $sourceNote.Controller::table($columns,$rows,inferRowLinks:!$c), $actions, 'contracts-active',wide:(bool)$c);
    }
    public static function indexation(): never
    {
        Auth::requirePermission('rental.write');
        Service::roles(['manager']);
        \App\PagePolicy::requireCommand('document.create');
        $contract = Access::contract((int)($_GET['contract_id'] ?? 0));
        if ($contract['status'] !== 'active') throw new RuntimeException('Выберите действующий договор.',422);
        try {
            $percent = AddendumIndexation::percent($_GET['index_percent'] ?? '');
            header('Cache-Control: no-store');
            $quote = AddendumIndexation::quote(DB::pdo(),$contract,(string)($_GET['effective_date'] ?? ''),$percent);
            $quote['basis_label'] = Documents::dateText($quote['basis']);
            foreach ($quote['rates'] as &$rate) {
                $rate['display_base'] = Controller::money($rate['base']);
            }
            unset($rate);
            Http::json($quote);
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            Http::json(['message'=>$error->getMessage()],422);
        }
    }
    public static function editor():string {
        Auth::requirePermission('rental.read');
        Auth::requirePermission('rental.write');
        Service::roles([
            'manager'
        ]);
        $id = (int)($_GET['id'] ?? 0);
        $d = $id?self::record($id):null;
        $cid = (int)($d['contract_id'] ?? $_GET['contract_id'] ?? 0);
        $c = Access::contract($cid);
        $manual = ($_GET['manual'] ?? '')==='1' || ($d && ManualAddendum::isManual($d));
        if ($manual) \App\PagePolicy::requireCommand(ManualAddendum::SAVE);
        $continuation=ExpiryContinuation::editorContext($d,'addendum');
        if ($continuation && $continuation['contract_id']!==$cid) throw new RuntimeException('Уведомление относится к другому договору.',422);
        if ($c['status'] !== 'active' || ($d && ($d['applied'] || !in_array($d['status'], [
            'draft',
            'returned'
        ], true) || ($d['status'] === 'returned' && $d['return_to'] !== 'manager'))))throw new RuntimeException('Редактирование ДС не назначено менеджеру.', 403);
        if ($d && $d['base_hash'] !== Evidence::documentBase(DB::pdo(), $cid))throw new RuntimeException('Исходные условия договора изменились.', 409);
        if ($manual && (($d && $d['status']!=='draft') || $continuation)) {
            throw new RuntimeException('Выберите действующий договор или черновик без согласованного уведомления.',409);
        }
        if (!$manual && !$d && !$continuation && !isset($_GET['object_scope'])) return DocumentCreator::render($c);
        $selection = $manual ? ['scope'=>'change','percent'=>null] : AddendumIndexation::selection($continuation ? [] : $_GET,$d);
        $fixed = $selection['scope'] === 'same';
        $indexed = $selection['percent'] !== null;
        $effective = $d['effective_date'] ?? $continuation['offer']['new_start'] ?? date('Y-m-d');
        $indexError = '';
        $quote = null;
        if ($indexed) {
            try {
                $quote = AddendumIndexation::quote(DB::pdo(),$c,$effective,$selection['percent']);
            } catch (RuntimeException $error) {
                if ($error instanceof \PDOException) throw $error;
                $indexError = $error->getMessage();
            }
        }
        $q = $d?'SELECT t.*,o.name,o.type,o.area FROM document_terms t JOIN rental_objects o ON o.id=t.object_id WHERE t.document_id=? ORDER BY o.id':'SELECT o.id object_id,o.name,o.type,o.area,COALESCE(t.start_date,c.start_date) start_date,COALESCE(t.end_date,c.end_date) end_date,t.amount FROM contract_objects co JOIN contracts c ON c.id=co.contract_id JOIN rental_objects o ON o.id=co.object_id LEFT JOIN contract_terms t ON t.id=(SELECT MAX(t2.id) FROM contract_terms t2 WHERE t2.contract_id=co.contract_id AND t2.object_id=co.object_id) WHERE co.contract_id=? ORDER BY o.id';
        $terms = Controller::query($q, [
            $d['id'] ?? $cid
        ]);
        if ($continuation && !$d) $terms=array_map(static fn($row)=>$row+['object_id'=>$row['id']],ExpiryContinuation::rows($continuation,'addendum'));
        if ($indexed) {
            foreach ($terms as &$term) {
                $rate=$quote['rates'][$term['object_id']] ?? [];
                $term['indexation_base']=$rate['base'] ?? null;
                $term['amount']=$rate['amount'] ?? ($d ? $term['amount'] : null);
            }
            unset($term);
        }
        $start=$d['start_date'] ?? $c['start_date'] ?? '';
        $end=$d['end_date'] ?? $continuation['offer']['new_end'] ?? $c['end_date'] ?? '';
        $previewStart=$start ?: date('Y-m-d');$previewEnd=$end ?: $previewStart;
        if ($previewEnd<$previewStart)$previewEnd=$previewStart;
        $party=Controller::query('SELECT name FROM parties WHERE id=?',[$c['party_id']])[0]['name'];
        $number=$d['number'] ?? AddendumNumber::forNew(DB::pdo(),$c);
        $numberLabel=AddendumNumber::token($number);
        $baseLabel='к договору №'.$c['number'].($c['document_date']?' от '.Documents::dateText($c['document_date']):'');
        $title=($numberLabel!==''?'ДС №'.$numberLabel:'Допсоглашение').' '.$baseLabel;
        if ($manual) $title = 'Ручной ввод ДС '.$baseLabel;
        $form = 'rental-addendum-form';
        $body = '<form id="'.$form.'" class="registry-ui-modal-grid" data-rental-contract-form data-rental-addendum-form'
            .' data-rental-addendum-base="'.View::e($baseLabel).'"'
            .' data-rental-period-start="'.View::e($start).'" data-rental-period-end="'.View::e($end).'"'
            .(!$fixed?' data-rental-availability-url="/rental/availability?mode=contract&amp;contract_id='.$cid.'"':'')
            .($indexed?' data-rental-indexation-url="/rental/addendum-indexation?contract_id='.$cid.'" data-indexation-ready="'.($quote?'true':'false').'"':'')
            .' method="post" action="/rental/action"'.($manual?'':' enctype="multipart/form-data"').'>'
            .'<input type="hidden" name="_csrf" value="'.View::e(Http::csrf()).'">'
            .'<input type="hidden" name="command_key" value="'.bin2hex(random_bytes(16)).'">'
            .'<input type="hidden" name="action" value="'.($manual?ManualAddendum::SAVE:($d?'document.edit':'document.create')).'">'
            .'<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="version" value="'.($d['version'] ?? 0).'">'
            .'<input type="hidden" name="contract_id" value="'.$cid.'"><input type="hidden" name="base_version" value="'.$c['version'].'">'
            .'<input type="hidden" name="kind" value="renewal">'
            .($selection['scope']!==''?'<input type="hidden" name="object_scope" value="'.$selection['scope'].'">':'')
            .($indexed?'<input type="hidden" name="indexation" value="1">':'')
            .($continuation?ExpiryContinuation::fields($continuation).ExpiryContinuation::editorNote($continuation):'')
            .Controller::input('base_party','Контрагент',$party,'text',false);
        $body=str_replace('name="base_party"','name="base_party" readonly aria-readonly="true"',$body);
        $body.=RentalUI::pairs([['Текущий срок аренды',Documents::dateText($c['start_date']).' — '.Documents::dateText($c['end_date'])]]);
        $body.='<div class="registry-ui-modal-grid registry-ui-modal-grid--reading">'
            .Controller::input('number','Номер допсоглашения',$number,'text',true)
            .Controller::input('document_date','Дата допсоглашения',$d['document_date'] ?? date('Y-m-d'),'date',true)
            .Controller::input('start_date','Начало нового срока аренды',$start,'date',true)
            .Controller::input('end_date','Окончание нового срока аренды',$end,'date',true)
            .Controller::input('base_date','Дата базового договора',$d['base_date'] ?? $c['document_date'],'date',false)
            .Controller::input('effective_date','Новые условия действуют с',$effective,'date',true).'</div>';
        if ($indexed) {
            $body .= RentalUI::reviewSection('Индексация',DocumentCreator::percentField($selection['percent'])
                .'<p data-rental-indexation-status class="field-msg'.($indexError!==''?' is-error':'').'" role="status">'
                .View::e($quote?'Исходные ставки на '.Documents::dateText($quote['basis']).'.':$indexError).'</p>');
        }
        $vat=Controller::query('SELECT vat FROM organization WHERE id=1')[0]['vat'] ?? null;
        $body.='<span class="registry-ui-modal-help">НДС нашей организации: '.View::e($vat===null?'не задан':rtrim(rtrim($vat,'0'),'.').'%').'. Суммы включают НДС.</span>';
        $partTotal='0.00';
        foreach (\App\BillingParts::terms(DB::pdo(),$d?'document':'contract',(int)($d['id'] ?? $cid)) as $part) {
            if ($part['amount']!==null) $partTotal=bcadd($partTotal,$part['amount'],2);
        }
        $total=$partTotal;
        foreach ($terms as $term) if ($term['amount']!==null) $total=bcadd($total,$term['amount'],2);
        $options=$fixed?'':Availability::options(Availability::items($previewStart,$previewEnd,$cid,null,true));
        $body.=($fixed?'<input type="hidden" data-rental-fixed-extra-total value="'.View::e($partTotal).'">':'')
            .ContractObjectEditor::render($terms,$options,$total,[
                'start'=>$start,'end'=>$end,'object_dates'=>['Начало аренды по объекту','Окончание аренды по объекту'],
                'object_period_label'=>'Отдельные сроки по объектам',
            ],fixed:$fixed,indexed:$indexed)
            .'<span class="registry-ui-modal-help">Общий срок применяется ко всем объектам. Если у объекта свои даты, укажите их отдельно.'
            .($manual?'':' Новые условия вступают в силу после подписания.').'</span>'
            .($fixed?'':PartTerms::render(DB::pdo(),$d?'document':'contract',(int)($d['id'] ?? $cid),$start,$end))
            .($manual?'':AddendumReviewWord::fields($d))
            .($manual?'<label class="registry-ui-checkbox"><input type="checkbox" name="manual_confirmed" value="1" required>'
                .'<span>Я сверила даты, объекты и ставки. Если есть выставленные счета, запись останется на ручной сверке.</span></label>':'').'</form>';
        $actions = (!$d || $d['status'] === 'draft'?'<button class="btn btn-secondary" type="submit" form="'
        . $form
        . '" name="intent" value="draft">Сохранить в черновиках</button>':'')
        . '<button class="btn btn-primary" type="submit" form="'
        . $form
        . '" name="intent" value="submit">Отправить на согласование</button>';
        if ($manual) $actions = '<button class="btn btn-primary" type="submit" form="'.$form.'">Проверить и внести ДС</button>';
        return RentalUI::modal($title, $body, $actions, 'contracts-active', true);
    }
    public static function card():string {
        Auth::requirePermission('rental.read');
        $id = (int)($_GET['id'] ?? 0);
        $d = self::record($id);
        if (ManagerPacketReview::pending($d)) return ManagerPacketReviewCard::render('document',$d);
        $c = Controller::query('SELECT id,status,party_id FROM contracts WHERE id=?', [
            (int)$d['contract_id']
        ])[0] ?? throw new RuntimeException('Договор не найден.', 404);
        $role = Auth::user()['role'];
        $manual = ManualAddendum::isManual($d);
        $target = RegistryState::owner($d,(int)$c['party_id']) ?? 'manager';
        $personalHandoff=$d['status']==='approved' && $target==='manager';
        $body = '';
        $delivery=Delivery::presentation(\App\DB::pdo(),'document',$id);
        if ($delivery && $delivery['message']!=='') $body.=RentalUI::alert('Документы и доставка',$delivery['message'],$delivery['error']?'error':'info');
        $body.=PacketEdoDelivery::afterEmail(\App\DB::pdo(),'document',$d);
        $edo=AddendumEdoStatus::forDocument(DB::pdo(),$d);
        $correction=AddendumCorrection::eligible($d) || $d['status']==='cancelled' ? AddendumCorrection::read(DB::pdo(),$id) : null;
        $correcting=$correction !== null && AddendumCorrection::eligible($d);
        if (!$correcting && ($edo['status']??null)==='signed') {
            $next=$d['status']==='approved'
                ?'Сверьте подписанный файл с согласованной редакцией. Подтвердите отправку в окне «Отправить ДС и счета», затем приложите подписанный файл.'
                :'Сверьте подписанный файл с согласованной редакцией и приложите его перед применением условий.';
            $body.=RentalUI::alert($edo['label'],$next,'info');
        }
        $body.=RentalUI::notice();
        if ($personalHandoff) $body.=RentalUI::alert(PersonalDocumentHandoff::STAGE,PersonalDocumentHandoff::TASK.'.','info');
        if ($correction !== null) $body.=AddendumCorrectionCard::banner($d,$correction);
        if (!$correcting) {
            $body.=($manual && $d['status']!=='cancelled')
                ? RentalUI::alert(ManualAddendum::stage($d),ManualAddendum::reason($d) ?: 'Условия договора обновлены.', $d['applied']?'info':'warning')
                : RentalUI::alert($d['status'] === 'cancelled'?'Проект аннулирован':($d['status'] === 'returned'?'Возврат на доработку':($d['status'] === 'signed'?'Соглашение подписано':'Согласование допсоглашения')), $d['reason']?:($d['status'] === 'draft'?'Черновик допсоглашения. Согласование ещё не начато.':'Текущий исполнитель: '
            . $target), in_array($d['status'], [
                'returned',
                'cancelled'
            ], true)?'error':'info');
        }
        $body.=RentalUI::pairs([
            [
                'Номер ДС',
                $d['number']
            ],
            [
                'Дата ДС',
                Documents::dateText($d['document_date'])
            ],
            [
                'Стадия',
                $correcting ? AddendumCorrection::stage($correction) : ($edo['label']??ManualAddendum::stage($d))
            ],
            ...($correcting ? [['Исходная стадия в ERP', ManualAddendum::stage($d)]] : []),
            ...($correcting && $edo!==null ? [['Статус в Диадоке', $edo['label']]] : []),
            [
                'Начало новых условий',
                Documents::dateText($d['effective_date'])
            ],
            [
                'Полный срок до',
                Documents::dateText($d['end_date'])
            ],
            ...RenewalIndexation::facts(DB::pdo(),$d,'addendum'),
            [
                'Месячная аренда с НДС',
                Controller::money($d['amount'])
            ],
            [
                'Основной договор',
                $d['base_number']
                . ' · '
                . Controller::status($c['status'])
            ]
        ]);
        $rows = [
        ];
        foreach (Controller::query('SELECT t.*,o.name FROM document_terms t JOIN rental_objects o ON o.id=t.object_id WHERE document_id=? ORDER BY o.id', [
            $id
        ]) as $t)$rows[] = [
            View::e($t['name']),
            View::e(Documents::dateText($t['start_date'])),
            View::e(Documents::dateText($t['end_date'])),
            Controller::money($t['amount'])
        ];
        foreach (\App\BillingParts::terms(DB::pdo(), 'document', $id) as $part) $rows[] = [
            View::e(PartTerms::label($part)),
            View::e(Documents::dateText($part['start_date'])), View::e(Documents::dateText($part['end_date'])),
            Controller::money($part['amount']),
        ];
        $body.=Controller::table([
            'Объект',
            'Начало',
            'Окончание',
            'В месяц с НДС'
        ], $rows)
        . ($manual?'':'<span class="registry-ui-modal-help">ДС содержит полный новый состав условий. Обеспечение и первый арендный счёт выставляются только по добавленным помещениям и уходят вместе с ДС.</span>')
        . self::reviewFileLink(self::reviewFile($d))
        . AddendumReviewWord::presentation($d)
        . '<div class="demo-row">'
        . RentalUI::button(self::canPreviewDraft($d) ? 'Посмотреть проект' : 'Файлы допсоглашения', '/rental/addendum-preview?id='
        . $id)
        . (\App\PagePolicy::level('rental.invoice-list',Auth::user())>=1
            ? '<a class="btn btn-secondary" href="/rental/invoice-list?contract_id='.(int)$c['id'].'">Счета</a>' : '')
        . RentalUI::button('История', '/rental/history?contract_id='
        . $c['id'])
        . RentalUI::button('Основной договор', '/rental/contract?id='
        . $c['id'])
        . '</div>';
        $actions = '';
        $add = function(string $label, string $action, bool $primary = false, bool $danger = false)use(&$actions, $id) {
            $user=Auth::user();
            $grant=match($user['role']) {'lawyer'=>'rental.approve.legal','accountant'=>'finance.write','director'=>'rental.approve.executive',default=>'rental.write'};
            if (!Auth::can($grant) || \App\PagePolicy::level(\App\PagePolicy::commandPage($action),$user)<2) return;
            $actions.=RentalUI::button($label, '/rental/addendum-action?id='
            . $id
            . '&action='
            . $action, $primary, $danger);
        };
        if ($correction === null && ($role === $target || $role === 'admin') && !$d['applied'] && !in_array($d['status'], [
            'cancelled'
        ], true)) {
            if ($d['status'] === 'draft' || ($d['status'] === 'returned' && $target === 'manager')) {
                $actions.=RentalUI::button($manual?'Редактировать запись':'Редактировать черновик', '/rental/addendum-form?id='
                . $id);
                if (!$manual) {
                    if ($d['status']==='draft' && \App\PagePolicy::level(\App\PagePolicy::commandPage(ManualAddendum::SAVE),Auth::user())>=2) {
                        $actions.=RentalUI::button('Внести действующее ДС','/rental/addendum-form?id='.$id.'&manual=1');
                    }
                    $add('Отправить на согласование', 'document.submit', true);
                }
            }
            if (in_array($d['status'], [
                'legal',
                'accounting'
            ], true)) {
                $add('Вернуть на доработку','document.return',danger:in_array($role,['lawyer','accountant'],true));
                $add('Согласовано', $d['status'] === 'legal'?'document.legal':'document.packet', true);
            }
            if ($d['status'] === 'returned' && $target === 'lawyer') {
                if ($role === 'lawyer') {
                    $add('Проверить и исправить Word', 'document.legal', true);
                }
                $add('Передать менеджеру', 'document.forward', primary:$role !== 'lawyer', danger:$role === 'lawyer');
            }
            if ($personalHandoff) $add('Документы переданы клиенту', 'document.handed', true);
            elseif ($d['status']==='approved') $add('Отправить ДС и счета', 'document.send', true);
            if (!$personalHandoff && $delivery && $delivery['error'] && in_array($role,['admin','manager','accountant'],true)) $add('Документы переданы клиенту','document.handed');
            if ($d['status'] === 'sent')$add('Загрузить подписанное соглашение', 'document.sign', true);
        }
        foreach ([
            AddendumCorrection::REQUEST=>'Передать юристу на исправление',
            AddendumCorrection::CONFIRM=>'Подтвердить исправленную дату',
        ] as $action=>$label) {
            if (AddendumCorrection::available($action,$d,$correction) && AddendumCorrection::can($action,Auth::user())) {
                $add($label,$action,$action===AddendumCorrection::CONFIRM);
            }
        }
        if (in_array($role, [
            'admin',
            'manager',
            'director'
        ], true) && !$d['applied'] && $d['status'] !== 'cancelled')$add('Аннулировать', 'document.cancel');
        $holds = Controller::query('SELECT h.*,o.name FROM rental_object_holds h JOIN rental_objects o ON o.id=h.object_id WHERE '.\App\ContractOccupancy::physicalPredicate('h').' AND document_id=?', [
            $id
        ]);
        if ($holds) {
            $out = [
            ];
            foreach ($holds as $h)$out[] = [
                View::e($h['name']),
                $h['return_confirmed']?'Возврат подтверждён '
                . Documents::dateText($h['return_date']):'Ожидается подписанный акт возврата'
            ];
            $body.='<span class="registry-ui-modal-summary">Исключённые помещения</span>'
            . Controller::table([
                'Помещение',
                'Возврат'
            ], $out);
            if ($d['applied'] && in_array($role, [
                'admin',
                'manager'
            ], true) && array_filter($holds, fn($h) => !$h['return_confirmed']))$add('Акт возврата исключённых помещений', 'document.return-removed', true);
        }
        return RentalUI::modal('Допсоглашение №'
        . $d['number']
        . ' · '
        . $d['base_number'], $body, $actions, 'approvals');
    }
    public static function action(?array $previousPacket = null):string {
        Auth::requirePermission('rental.read');
        $id = (int)($_GET['id'] ?? 0);
        $d = self::record($id);
        $action = (string)($_GET['action'] ?? '');
        \App\PagePolicy::requireCommand($action);
        if (in_array($action,ManagerPacketReview::ACTIONS,true) && str_starts_with($action,'document.')) {
            if (!ManagerPacketReview::can(Auth::user())) throw new RuntimeException('Действие доступно менеджеру.',403);
            return ManagerPacketReviewCard::render('document',$d,$action==='document.manager-return');
        }
        if (in_array($action,AddendumCorrection::ACTIONS,true)) return AddendumCorrectionCard::action($d,$action);
        if (in_array($action,['document.return','document.forward'],true)) return ApprovalDecision::returnForRevision($d,$action);
        if ($action==='document.send' && $d['status']==='approved' && PacketForm::requiresConfirmation('document',$id)) $action='document.packet';
        if ($action==='document.send') return PacketSendCard::render('document',$d);
        $allowed = [
            'document.submit',
            'document.legal',
            'document.packet',
            'document.handed',
            'document.sign',
            'document.cancel',
            'document.return-removed'
        ];
        if (!in_array($action, $allowed, true))throw new RuntimeException('Действие не найдено.', 404);
        $fields = $action === 'document.packet' ? PacketForm::preview('document', $id, $previousPacket) : RentalUI::pairs([
            [
                'Документ',
                'ДС №'
                . $d['number']
                . ' к договору '
                . $d['base_number']
            ]
        ]);
        $extra = '';
        $legalReview=$action==='document.legal';
        $signing=$action==='document.sign';
        if ($signing) {
            Service::roles(['manager']);
            if ($d['status']!=='sent') throw new RuntimeException('Допсоглашение уже не ожидает подтверждения подписей.',409);
        }
        $reviewFile=$legalReview || $action==='document.packet'?self::reviewFile($d):null;
        $signedFile=$signing?Evidence::findLatest(DB::pdo(),'document',$id,'signed-addendum',(int)$d['version']):null;
        if ($action==='document.cancel')$fields.=Controller::input('reason','Причина','','text',true);
        if ($action === 'document.handed')$fields.='<label class="registry-ui-checkbox">'
        . '<input type="checkbox" name="confirmed" value="1" required>'
        . '<span>Документы переданы клиенту лично; это не подтверждение транспорта</span>'
        . '</label>';
        if (in_array($action, [
            'document.sign',
            'document.return-removed'
        ], true)) {
            $fields.='<label class="registry-ui-checkbox"><input type="checkbox" name="both_signed" value="1" required><span>Подписано обеими сторонами</span></label>';
            $extra = AuxController::uploadForm($d,$signing?'signed-addendum':'removed-return-act',
                $signing?'Подписанное допсоглашение':'Подписанный файл','document');
            if ($signedFile!==null) {
                Evidence::integrity($signedFile);
                $extra.='<div class="registry-ui-modal-text" role="status"><strong>Подписанный файл загружен</strong> · '
                    .'<a href="/rental/download?id='.View::e($signedFile['id']).'" download>'.View::e($signedFile['filename']).'</a></div>';
            }
            if ($action === 'document.return-removed')$fields.=Controller::input('return_date', 'Дата возврата', date('Y-m-d'), 'date', true);
        }
        if ($action === 'document.packet')foreach ([
            'counterparty_confirmed' => 'Контрагент проверен',
            'financial_confirmed' => 'Финансовые условия проверены',
            'document_confirmed' => 'Документ и пакет проверены'
        ] as $key => $label)$fields.='<label class="registry-ui-checkbox"><input type="checkbox" name="'
        . $key
        . '" value="1" required><span>'
        . $label
        . '</span></label>';
        if ($legalReview) {
            $fields.='<input type="hidden" name="approval_file_id" value="'.View::e($reviewFile['id'] ?? '').'">';
            if ($reviewFile!==null) $fields.=ManagerPacketReviewCard::option();
            $extra=AddendumReviewWord::presentation($d)
                .($reviewFile?self::reviewFileLink($reviewFile):RentalUI::alert('Редакция для согласования ещё не сохранена',
                    'Выберите исправленный Word или сформируйте его из условий ДС.'))
                .AuxController::uploadForm($d,'lawyer-file','Выбрать исправленный Word или PDF','document')
                .self::generateForm($d,$reviewFile!==null);
        } elseif ($action==='document.packet') {
            $extra=self::reviewFileLink($reviewFile);
        }
        $fid = 'rental-ds-action';
        $body = '<form id="'
        . $fid
        . '"'.($action==='document.packet'?' class="registry-ui-modal-grid"':'').' method="post" action="/rental/action"><input type="hidden" name="_csrf" value="'
        . View::e(Http::csrf())
        . '"><input type="hidden" name="id" value="'
        . $id
        . '"><input type="hidden" name="version" value="'
        . $d['version']
        . '"><input type="hidden" name="command_key" value="'
        . bin2hex(random_bytes(16))
        . '"><input type="hidden" name="action" value="'
        . $action
        . '">'
        . $fields
        . '</form>'
        . $extra;
        return RentalUI::modal('Проверка допсоглашения №'
        . $d['number'], $body, '<button class="btn btn-primary" type="submit" form="'
        . $fid
        . '"'.(($legalReview && $reviewFile===null) || ($signing && $signedFile===null)?' disabled':'').'>Подтвердить</button>', 'approvals');
    }

    private static function isLawyerReview(array $document): bool
    {
        return $document['status']==='legal' || ($document['status']==='returned' && $document['return_to']==='lawyer');
    }

    private static function reviewFile(array $document): ?array
    {
        $db=DB::pdo();
        $id=(int)$document['id'];
        return self::isLawyerReview($document)
            ? Evidence::findLatest($db,'document',$id,'lawyer-file',(int)$document['version'])
            : Evidence::addendumApprovalFile($db,$id);
    }

    private static function reviewFileLink(?array $file): string
    {
        if ($file===null) return '';
        return '<div class="registry-ui-modal-text"><strong>Редакция для согласования</strong> · '
            .'<a href="/rental/download?id='.View::e($file['id']).'" download>'.View::e($file['filename'])
            .'</a></div>';
    }

    private static function generateForm(array $d,bool $hasReviewFile):string {
        return '<form method="post" action="/rental/generate"><input type="hidden" name="_csrf" value="'
        . View::e(Http::csrf())
        . '"><input type="hidden" name="entity_type" value="document"><input type="hidden" name="id" value="'
        . $d['id']
        . '"><input type="hidden" name="version" value="'
        . $d['version']
        . '">'
        . '<input type="hidden" name="show_review" value="1">'
        . self::wordProject($d,'Скачать новый проект Word')
        . (!$hasReviewFile?'<button class="btn btn-secondary" type="submit" name="format" value="docx">Сформировать Word для согласования</button>':'')
        . '<button class="btn btn-secondary" type="submit" name="format" value="pdf">Сформировать PDF</button>'
        . '</form>';
    }
    private static function wordProject(array $document,string $label): string
    {
        $url='/rental/addendum-preview?'.http_build_query(['id'=>$document['id'],'word'=>1,'version'=>$document['version']]);
        return '<a class="btn btn-secondary" href="'.View::e($url).'" download>'.View::e($label).'</a>';
    }

    private static function canPreviewDraft(array $d): bool
    {
        return in_array(Auth::user()['role'],['manager','admin'],true)
            && ($d['status']==='draft' || ($d['status']==='returned' && $d['return_to']==='manager'));
    }

    public static function preview():string {
        Auth::requirePermission('rental.read');
        $d = self::record((int)($_GET['id'] ?? 0));
        if (isset($_GET['word'])) {
            $bytes = Documents::draftAddendum((int)$d['id'],(int)($_GET['version'] ?? 0),true);
            header('Content-Type: '.DocxTemplate::MIME);
            header('Content-Disposition: attachment; filename="addendum-draft.docx"; filename*=UTF-8\'\''.rawurlencode('Проект ДС №'.$d['number'].'.docx'));
            header('Cache-Control: no-store');
            echo $bytes;
            exit;
        }
        if (self::canPreviewDraft($d)) {
            $actions = RentalUI::button('Вернуться к карточке','/rental/document?id='.$d['id']);
            try {
                $blocks = Documents::draftAddendum((int)$d['id'],(int)$d['version']);
                $body = '';
                foreach ($blocks as $block) {
                    $body .= $block['heading']
                        ? '<h3 class="registry-ui-modal-summary">'.View::e($block['text']).'</h3>'
                        : '<p>'.View::e($block['text']).'</p>';
                }
                $actions .= self::wordProject($d,'Скачать проект Word');
            } catch (RuntimeException $error) {
                if ($error instanceof \PDOException) throw $error;
                $body = '<p class="field-msg is-error" role="alert">'.View::e($error->getMessage()).'</p>';
            }
            return RentalUI::modal('Проект ДС №'.$d['number'].' к договору №'.$d['base_number'],
                AddendumReviewWord::presentation($d).$body,$actions,'contracts');
        }
        $files=Controller::query("SELECT * FROM rental_files WHERE entity_type='document' AND entity_id=?
            ORDER BY upload_order DESC,created_at DESC,id DESC",[$d['id']]);
        $rows=[];
        $history=[];
        $currentWord=self::reviewFile($d);
        foreach ($files as $file) {
            $row=[
                Controller::link('/rental/download?id='.$file['id'],$file['filename']),
                View::e($file['version']),
                View::e((new \DateTimeImmutable($file['created_at']))->format('d.m.Y H:i')),
                View::e($file['sha256']),
            ];
            if ($file['kind']==='lawyer-file') {
                if ($file['id']!==($currentWord['id'] ?? null)) {
                    $history[]=$row;
                    continue;
                }
                $row[0].=' <span class="registry-ui-secondary">Редакция для согласования</span>';
            }
            $rows[]=$row;
        }
        $body = RentalUI::pairs([
            [
                'Документ',
                'ДС №'
                . $d['number']
            ],
            [
                'Основной договор',
                $d['base_number']
            ],
            [
                'Дата ДС',
                Documents::dateText($d['document_date'])
            ],
            [
                'Новые условия с',
                Documents::dateText($d['effective_date'])
            ]
        ])
        . ($currentWord===null && self::isLawyerReview($d)?RentalUI::alert('Редакция для согласования ещё не сохранена',
            'Загрузить исправленный файл можно в окне проверки ДС.'):'')
        . Controller::table(['Файл','Версия','Добавлен','SHA-256'],$rows);
        if ($history) {
            $body.='<details class="registry-ui-form-disclosure">'
                .'<summary class="btn btn-secondary">История версий</summary>'
                .'<div class="registry-ui-form-section">'.Controller::table(['Файл','Версия','Добавлен','SHA-256'],$history)
                .'</div></details>';
        }
        if (in_array(Auth::user()['role'],['admin','lawyer'],true)
            && self::isLawyerReview($d)) {
            $body.=self::generateForm($d,$currentWord!==null);
        } elseif (Documents::canPreviewAddendum($d)) {
            $body.='<div class="demo-row">'.self::wordProject($d,'Скачать новый проект Word').'</div>';
        }
        return RentalUI::modal('Допсоглашение · '
        . $d['base_number'], $body, RentalUI::button('Вернуться к карточке', '/rental/document?id='
        . $d['id']), 'approvals');
    }
}
