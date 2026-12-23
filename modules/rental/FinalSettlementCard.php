<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB,PagePolicy,View};
use RuntimeException;

final class FinalSettlementCard
{
    public const TITLES=[
        FinalReview::RETURN_FINANCE=>'Вернуть на доработку',FinalReview::RETURN_LEGAL=>'Вернуть на доработку',
        FinalReview::RESUBMIT=>'Передать на повторную проверку',FinalSettlement::TERMS=>'Причина и сроки завершения',
        FinalSettlement::CONTINUATION=>'Продолжение аренды',
        FinalSettlement::FINANCE=>'Итоговые расчёты',FinalSettlement::AGREEMENT=>'Юридическое основание завершения',
        FinalSettlement::APPROVE_FINANCE=>'Взаиморасчёты согласованы',
        FinalSettlement::SUBMIT_AGREEMENT=>'Передать проект юристу',
        FinalSettlement::REVIEW_AGREEMENT=>'Согласовать проект соглашения',
        FinalSettlement::RETURN_AGREEMENT=>'Вернуть проект менеджеру',
        FinalSettlement::ACCOUNTANT_RETURN_AGREEMENT=>'Вернуть на доработку',
        ReturnAct::RECORD_ONE=>'Односторонний акт возврата',
    ];

    public static function section(array $contract,array $act): string
    {
        $db=DB::pdo();
        $id=(int)$contract['id'];
        $data=FinalSettlement::read($db,$id);
        $timeline=$data['timeline'] ?? [];
        $finance=$data['finance'] ?? [];
        $notice=$timeline['notice_date'] ?? null;
        $due=$timeline['notice_due'] ?? null;
        $fields=[
            ['Причина завершения',$contract['finish_reason'] ?? 'Нет сведений'],
            ['Дата прекращения',Documents::dateText($contract['finish_date'])],
            ['Дата предупреждения',Documents::dateText($notice)],
            ['Последний день для предупреждения',Documents::dateText($due)],
            ['Согласованное условие предупреждения',($timeline['notice_rule'] ?? '') ?: 'Не подтверждено'],
            ['Соблюдение срока',$notice && $due ? ($notice<=$due?'Срок соблюдён':'Срок не соблюдён') : 'Не подтверждено'],
            ['Последний оплачиваемый день',Documents::dateText($timeline['last_payable_day'] ?? null)],
        ];
        $title=FinalSettlement::scheduled($contract)?'Подготовка расторжения':'Финальная сверка';
        $body='<h3 class="registry-ui-modal-summary">'.View::e($title).'</h3>'.RentalUI::pairs($fields);
        $reviews=FinalReview::approvals($db,$id);
        $signature=Evidence::signature($db,$id);
        $rows=[];
        foreach (FinalReview::LABELS as $kind=>$label) {
            $marker=FinalReview::marker($db,$id,$kind);
            $review=$reviews[$kind] ?? null;
            $confirmed=FinalReview::current($db,$contract,$kind,$review,$signature) || ($contract['status']==='closed' && $review);
            $view=match($marker['state'] ?? '') {
                'returned'=>'Менеджеру на доработку',
                'reassigned'=>'Повторная проверка · '.($marker['reviewer'] ?? $label),
                default=>$confirmed?'Подтверждено':'Ожидается подтверждение',
            };
            $rows[]=[View::e($label),View::e($view),View::e($confirmed?($review['actor_name'] ?? '—'):($marker['reviewer'] ?? '—'))];
            if (($marker['state'] ?? '')==='returned') {
                $task=($marker['comment'] ?? '') ?: ($kind==='finance'?'Сверьте финансовые основания и итоговые счета.':'Сверьте итоговое соглашение и условия завершения.');
                $body.=RentalUI::alert('На доработке у менеджера',($marker['reviewer'] ?? $label).' · '.$task,'warning');
            }
        }
        $rows[]=['Менеджер',View::e(!empty($act['not_applicable'])?$act['message']:
            ($act['confirmed']?'Фактический возврат подтверждён':
                ($contract['status']==='ended'?'Ожидается подтверждение возврата или продолжения аренды':'Ожидается двусторонний акт'))),'—'];
        $continuation=$data['continuation'] ?? [];
        $body.=Controller::table(['Участник','Состояние','Сотрудник'],$rows)
            .(empty($act['not_applicable']) && !empty($continuation['number'])
                ? RentalUI::pairs([['Продолжение аренды','Ожидает подтверждения по подписанному договору № '.$continuation['number']]])
                : ReturnAct::summary($act))
            .ReturnAct::history($db,$id);
        $agreement=$data['agreement'] ?? null;
        $mode=$agreement['state'] ?? 'unresolved';
        $files=$mode==='signed'?FinalSettlement::files($db,$id):FinalSettlement::legalBasisFiles($db,$id);
        $file=$files[$agreement['id'] ?? ''] ?? null;
        $body.='<h3 class="registry-ui-modal-summary" id="termination-agreement">Соглашение о расторжении</h3>'
            .self::agreementReview($contract)
            .RentalUI::pairs([['Итоговое соглашение',FinalSettlement::AGREEMENT_STATES[$mode]],
                ['Основание решения',($agreement['reason'] ?? '') ?: '—']])
            .ClosingWord::links($contract,false);
        if ($file) {
            if ($mode==='signed') $body.=RentalUI::pairs([['Подписано',Documents::dateText($agreement['signed_on'])]]);
            $body.='<div class="demo-row">'.Controller::link('/rental/download?id='.$file['id'],$file['filename']).'</div>';
        }
        $body.=self::financeSummary($db,$id,$finance);
        $user=Auth::user();
        $financeMarker=FinalReview::marker($db,$id,'finance');
        if (FinalReview::ready($contract) && PagePolicy::level('rental.reconciliation',$user)>=2
            && in_array($user['role'],['accountant','admin'],true) && Auth::can('finance.write')
            && !FinalReview::current($db,$contract,'finance',$reviews['finance'] ?? null,$signature)
            && ($financeMarker['state'] ?? '')!=='returned'
            && (($financeMarker['state'] ?? '')!=='reassigned' || $user['role']==='admin' || (int)$user['id']===$financeMarker['reviewer_id'])
            && FinalSettlement::noDebtQuestion($db,$id,$finance)===null) {
            $body.='<div class="demo-row">'.RentalUI::button('Долгов нет','/rental/action-form?'.http_build_query([
                'id'=>$id,'action'=>FinalSettlement::APPROVE_FINANCE,'finance_method'=>FinalSettlement::NO_DEBT,
            ])).'</div>';
        }
        $history=FinalReview::history($db,$id);
        if ($history) {
            $rows=[];
            foreach ($history as $event) {
                $state=$event['state'];
                $time=$state==='reassigned'?$event['resubmitted_at']:$event['when'];
                $rows[]=[View::e(FinalReview::LABELS[$event['kind']]),
                    View::e(match($state){'returned'=>'Возврат','reassigned'=>'Передано на повторную проверку',default=>'Подтверждение'}),
                    View::e($state==='reassigned'?$event['resubmitted_by']:$event['reviewer']),
                    View::e((new \DateTimeImmutable($time))->format('d.m.Y H:i')),
                    View::e($event['previous_state'] ?? '—'),View::e(($state==='reassigned'?$event['response']:($event['comment'] ?? '')) ?: '—')];
            }
            $body.='<h3 class="registry-ui-modal-summary">История проверок</h3>'
                .Controller::table(['Проверка','Действие','Кто','Дата','Прежнее решение','Комментарий'],$rows);
        }
        return $body;
    }

    public static function agreementCard(array $contract): string
    {
        $body=RentalUI::notice().RentalUI::pairs([
            ['Контрагент',$contract['party_name']],
            ['Дата прекращения',Documents::dateText($contract['finish_date'])],
        ]).ClosingWord::links($contract,false).self::agreementReview($contract);
        $user=Auth::user();
        if (FinalReview::ready($contract) && PagePolicy::level('rental.reconciliation',$user)>=2
            && in_array($user['role'],['lawyer','admin'],true) && Auth::can('rental.approve.legal')) {
            $body.='<div class="demo-row">'.self::link((int)$contract['id'],FinalSettlement::AGREEMENT,label:'Подтвердить подписанное соглашение').'</div>';
        }
        $footer=RentalUI::button('Открыть договор','/rental/contract?id='.(int)$contract['id']);
        return RentalUI::modal('Соглашение о расторжении · договор №'.$contract['number'],$body,$footer,'approvals');
    }

    private static function agreementReview(array $contract): string
    {
        $db=DB::pdo();
        $progress=FinalSettlement::agreementProgress($db,$contract);
        if (!$progress) return '';
        $draft=FinalSettlement::draftFile($db,$contract);
        $body=RentalUI::pairs([['Стадия',$progress['stage']],
            ['Ответственный',$progress['owner']?\App\People::workflowName($progress['owner']):'—']]);
        if (!empty($progress['review']['comment'])) {
            $body.=RentalUI::alert('Комментарий к проекту',$progress['review']['comment']);
        }
        if ($draft) $body.='<div class="demo-row">'.Controller::link('/rental/download?id='.$draft['id'],$draft['filename']).'</div>';
        $user=Auth::user();
        if (!empty($progress['archive_id']) && Auth::can('integrations.read')
            && PagePolicy::level('connections.diadoc',$user)>0) {
            $body.='<div class="demo-row">'.Controller::link('/connections/diadoc?document='.$progress['archive_id'],'Исходящее в Диадоке').'</div>';
        }
        if ($file=$progress['signed_file'] ?? null) {
            $body.='<div class="demo-row">'.Controller::link('/rental/download?id='.$file['id'],$file['filename']).'</div>';
        }
        if (PagePolicy::level('rental.approvals',$user)<2) return $body;
        if (FinalSettlement::canAttachEdoSigned($user,$progress) && Auth::can('rental.write')) {
            $body.=AuxController::uploadForm($contract,FinalSettlement::AGREEMENT_FILE,
                'Подписанное соглашение из Диадока',edoSignedAttachment:true);
        }
        $id=(int)$contract['id'];
        if (in_array($user['role'],['manager','admin'],true) && Auth::can('rental.write')
            && in_array($progress['state'],['draft','returned'],true)) {
            $body.=AuxController::uploadForm($contract,FinalSettlement::DRAFT_FILE,'Проект соглашения для проверки');
            if ($draft) $body.='<div class="demo-row">'.self::link($id,FinalSettlement::SUBMIT_AGREEMENT).'</div>';
        }
        if (in_array($user['role'],['lawyer','admin'],true) && Auth::can('rental.approve.legal') && $progress['state']==='legal') {
            $body.=AuxController::uploadForm($contract,FinalSettlement::REPLACE_DRAFT,'Заменить проект соглашения')
                .'<div class="demo-row">'.self::link($id,FinalSettlement::REVIEW_AGREEMENT)
                .self::link($id,FinalSettlement::RETURN_AGREEMENT).'</div>';
        }
        if ($user['role']==='accountant' && Auth::can('finance.write')) {
            if ($draft && FinalSettlement::agreementActionAllowed(FinalSettlement::ACCOUNTANT_RETURN_AGREEMENT,$progress)) {
                $body.='<div class="demo-row">'.self::link($id,FinalSettlement::ACCOUNTANT_RETURN_AGREEMENT).'</div>';
            }
            if (!empty($progress['draft'])) {
                $body.=Controller::form(TerminationAgreementEdo::DRAFT,$id,(int)$contract['version'],
                    self::confirm('Проверил черновики и исходящие Диадока. Этого соглашения там нет.'),
                    'Создать черновик в Диадоке');
            }
            if (!empty($progress['check'])) {
                $body.=Controller::form(TerminationAgreementEdo::CHECK,$id,(int)$contract['version'],
                    '','Проверить отправку в ЭДО');
            }
            if ($progress['state']==='ready_to_send' && empty($progress['draft'])) {
                $body.='<p class="registry-ui-modal-help">В карточке контрагента выбрана электронная почта. '
                    .'Скачайте согласованный файл для отправки.</p>';
            }
        }
        return $body;
    }

    private static function financeSummary(\PDO $db,int $id,array $data): string
    {
        if (!empty($data['no_debt']) && !isset($data['variable'])) {
            return '<h3 class="registry-ui-modal-summary">Итоговые расчёты</h3>'.RentalUI::pairs([
                ['Итоговый остаток','0,00 ₽'],
                ['Основание','Бухгалтер подтвердил отсутствие задолженности'],
            ]);
        }
        if (isset($data['offset'])) {
            $offset=$data['offset'];
            return '<h3 class="registry-ui-modal-summary">Итоговые расчёты</h3>'.RentalUI::pairs([
                ['Основание','Ранее проведённый зачёт оплаты'],
                ['Куда зачли','Договор №'.$offset['target_number'].' · ИНН '.$offset['target_inn']],
                ['Сумма зачёта',Controller::money($offset['amount'])],
                ['Итоговый остаток',Controller::money($offset['remaining'])],
                ['Документ о зачёте',$offset['reference']],
            ]);
        }
        $items=[['Долг по подтверждённому основанию',Controller::money($data['debt'] ?? null)],
            ['Неустойка',Controller::money($data['penalty'] ?? null)],
            ['Переменные расходы',FinalSettlement::VARIABLES[$data['variable'] ?? 'open']],
            ['Источник переменных расходов',($data['variable_source'] ?? '') ?: 'Данные поставщика не подтверждены'],
            ['Сумма переменных расходов',Controller::money($data['variable_amount'] ?? null)],
            ['Основание итоговых сумм',($data['finance_source'] ?? '') ?: '—']];
        if (!empty($data['no_debt'])) $items[]=['Итоговый остаток','0,00 ₽ · подтверждено бухгалтером'];
        $balance=FinalSettlement::balance($db,$id,$data);
        if (isset($balance['remaining'])) {
            $items[]=['Оплачено по окончательным счетам',Controller::money($balance['paid'])];
            $items[]=['Остаток по окончательным счетам',Controller::money($balance['remaining'])];
        }
        $body='<h3 class="registry-ui-modal-summary">Итоговые расчёты</h3>'.RentalUI::pairs($items);
        if (isset($balance['question'])) $body.=RentalUI::alert('Требуется финансовая сверка',$balance['question'],'warning');
        elseif (FinalSettlement::scoped($db,$id) && ($omitted=FinalSettlement::omittedInvoiceQuestion($db,$id,$data)))
            $body.=RentalUI::alert('Проверьте действующие счета',$omitted,'warning');
        $all=FinalSettlement::invoices($db,$id);
        foreach ($data['invoice_ids'] ?? [] as $invoice) {
            if (isset($all[$invoice])) $body.='<div class="demo-row">'.RentalUI::button('Окончательный счёт № '.$all[$invoice]['number'],'/rental/invoice?id='.$invoice).'</div>';
            else $body.='<p class="registry-ui-secondary">Ранее выбранный окончательный счёт № '.(int)$invoice.' требует сверки.</p>';
        }
        return $body;
    }

    public static function actions(array $contract): string
    {
        if (!FinalReview::ready($contract)) return '';
        $user=Auth::user();
        if (PagePolicy::level('rental.reconciliation',$user)<2) return '';
        $id=(int)$contract['id'];
        $buttons=[];
        $manager=in_array($user['role'],['manager','admin'],true) && Auth::can('rental.write');
        $legal=in_array($user['role'],['lawyer','admin'],true) && Auth::can('rental.approve.legal');
        $accounting=in_array($user['role'],['accountant','admin'],true) && Auth::can('finance.write');
        if ($manager) {
            $buttons[]=self::link($id,FinalSettlement::TERMS);
            if ($contract['status']==='ended' && $contract['finish_date'] && !$contract['return_confirmed']) {
                $buttons[]=self::link($id,FinalSettlement::CONTINUATION);
            }
            if ($contract['status']==='reconciling' && !ReturnAct::alternative(DB::pdo(),$contract)) {
                $buttons[]=self::link($id,ReturnAct::RECORD_ONE);
            }
        }
        if ($legal) $buttons[]=self::link($id,FinalSettlement::AGREEMENT);
        if ($accounting) {
            $buttons[]=self::link($id,FinalSettlement::FINANCE);
            if (empty($contract['finance_review']) && FinalSettlement::scoped(DB::pdo(),$id) && self::visibleOffsetTargets($id)) {
                $buttons[]=RentalUI::button('Учесть проведённый зачёт','/rental/action-form?'.http_build_query([
                    'id'=>$id,'action'=>FinalSettlement::APPROVE_FINANCE,'finance_method'=>FinalSettlement::OFFSET,
                ]));
            }
        }
        foreach (FinalReview::LABELS as $kind=>$label) {
            $state=FinalReview::marker(DB::pdo(),$id,$kind)['state'] ?? '';
            if ($manager && $state==='returned') {
                $buttons[]=self::link($id,FinalReview::RESUBMIT,$kind,'Передать на повторную проверку · '.$label);
            }
            if ($state!=='returned' && ($kind==='finance'?$accounting:$legal)) {
                $action=$kind==='finance'?FinalReview::RETURN_FINANCE:FinalReview::RETURN_LEGAL;
                $buttons[]=self::link($id,$action);
            }
        }
        return $buttons?'<div class="demo-row">'.implode('',$buttons).'</div>':'';
    }

    private static function link(int $id,string $action,string $kind='',?string $label=null): string
    {
        return RentalUI::button($label ?? self::TITLES[$action],'/rental/action-form?'.http_build_query(array_filter([
            'id'=>$id,'action'=>$action,'review_kind'=>$kind,
        ])));
    }

    public static function timelineFields(array $v=[]): string
    {
        return Controller::input('notice_date','Фактическая дата предупреждения',$v['notice_date'] ?? '','date',false)
            .Controller::input('notice_due','Последний день для предупреждения',$v['notice_due'] ?? '','date',false)
            .Controller::input('notice_rule','Согласованное условие предупреждения',$v['notice_rule'] ?? '','text',false)
            .Controller::input('last_payable_day','Последний оплачиваемый день',$v['last_payable_day'] ?? '','date',false);
    }

    public static function action(array $contract,string $action): string
    {
        $id=(int)$contract['id'];
        Access::contract($id,2);
        PagePolicy::requireCommand($action);
        $role=in_array($action,FinalSettlement::AGREEMENT_ACTIONS,true)?FinalSettlement::agreementActionRole($action):match($action) {
            FinalReview::RETURN_FINANCE,FinalSettlement::FINANCE,FinalSettlement::APPROVE_FINANCE=>'accountant',
            FinalReview::RETURN_LEGAL,FinalSettlement::AGREEMENT=>'lawyer',
            default=>'manager',
        };
        Service::roles([$role]);
        Auth::requirePermission(match($role){'accountant'=>'finance.write','lawyer'=>'rental.approve.legal',default=>'rental.write'});
        FinalSettlement::stage($contract);
        $data=FinalSettlement::read(DB::pdo(),$id);
        $extra='';
        $label=match($action){FinalReview::RETURN_FINANCE,FinalReview::RETURN_LEGAL=>'Вернуть на доработку',
            FinalSettlement::APPROVE_FINANCE=>'Подтвердить расчёты',
            FinalReview::RESUBMIT=>'Передать на проверку',default=>'Сохранить'};
        if (in_array($action,FinalSettlement::AGREEMENT_ACTIONS,true)) {
            $draft=FinalSettlement::draftFile(DB::pdo(),$contract) ?? throw new RuntimeException('Приложите проект соглашения.',409);
            $progress=FinalSettlement::agreementProgress(DB::pdo(),$contract);
            if (!FinalSettlement::agreementActionAllowed($action,$progress)) {
                throw new RuntimeException('Этап соглашения изменился. Откройте карточку заново.',409);
            }
            $fields='<div class="demo-row">'.Controller::link('/rental/download?id='.$draft['id'],$draft['filename']).'</div>'
                .PremisesActsCard::hidden('file_id',$draft['id'])
                .($action===FinalSettlement::ACCOUNTANT_RETURN_AGREEMENT
                    ? '<label class="field"><span class="field-label">Что нужно исправить</span>'
                        .'<textarea class="field-input" name="comment" rows="4" maxlength="1500" required></textarea></label>'
                    : Controller::input('comment','Комментарий к проекту','', 'text',$action===FinalSettlement::RETURN_AGREEMENT));
            $label=self::TITLES[$action];
        } elseif (in_array($action,FinalReview::ACTIONS,true)) {
            $fields='<label class="field"><span class="field-label">Комментарий необязателен</span>'
                .'<textarea class="field-input" name="comment" maxlength="1500"></textarea></label>';
            if ($action===FinalReview::RESUBMIT) {
                $kind=(string)($_GET['review_kind'] ?? '');
                FinalReview::reviewer($kind);
                $marker=FinalReview::marker(DB::pdo(),$id,$kind);
                if (($marker['state'] ?? '')!=='returned') throw new RuntimeException('Нет задачи на доработке.',409);
                $fields=RentalUI::pairs([['Кому будет передано',$marker['reviewer']]])
                    .PremisesActsCard::hidden('review_kind',$kind).$fields.self::confirm('Исправления внесены');
            }
        } elseif ($action===FinalSettlement::TERMS) {
            $fields=($contract['status']==='ended'
                    ? Controller::input('finish_date','Дата прекращения договора',$contract['finish_date'] ?? $contract['end_date'] ?? '','date',true)
                    : '')
                .Controller::input('reason','Причина завершения',$contract['finish_reason'] ?? '')
                .self::timelineFields($data['timeline'] ?? []);
        } elseif ($action===FinalSettlement::CONTINUATION) {
            return self::archiveContinuation($contract,$data['continuation'] ?? []);
        } elseif ($action===FinalSettlement::APPROVE_FINANCE) {
            if (($_GET['finance_method'] ?? '')===FinalSettlement::OFFSET) {
                return self::offsetForm($contract);
            }
            if (($_GET['finance_method'] ?? '')===FinalSettlement::NO_DEBT) {
                if ($question=FinalSettlement::noDebtQuestion(DB::pdo(),$id,$data['finance'] ?? []))
                    throw new RuntimeException($question,409);
                $fields=RentalUI::pairs([['Договор',$contract['number']],['Контрагент',$contract['party_name']]])
                    .PremisesActsCard::hidden('finance_method',FinalSettlement::NO_DEBT)
                    .self::confirm('Остаток по договору сверён и равен нулю, включая переменные расходы и неустойку');
                $body=RentalUI::notice().Controller::form($action,$id,(int)$contract['version'],$fields,'Подтвердить');
                return RentalUI::modal('Долгов нет',$body,'','reconciliation');
            }
            $fields=RentalUI::pairs([['Договор',$contract['number']],['Контрагент',$contract['party_name']]])
                .PremisesActsCard::hidden('with_financial_basis','1')
                .self::financeFields($id,$data['finance'] ?? [],true);
        } elseif ($action===FinalSettlement::FINANCE) {
            $fields=self::financeFields($id,$data['finance'] ?? []);
        } elseif ($action===FinalSettlement::AGREEMENT) {
            $decision=$data['agreement'] ?? [];
            $mode=$decision['state'] ?? 'unresolved';
            $agreements=array_column(FinalSettlement::files(DB::pdo(),$id),'filename','id');
            $bases=array_column(FinalSettlement::legalBasisFiles(DB::pdo(),$id),'filename','id');
            $uploaded=$_GET['uploaded']??'';
            $uploaded=is_string($uploaded) && array_key_exists($uploaded,$agreements)?$uploaded:'';
            if ($uploaded!=='') $mode='signed';
            $extra=RentalUI::alert('Выберите один вариант завершения',
                'Если соглашение подписано, выберите его файл и укажите дату подписания. Договор или ДС нужен при завершении без отдельного соглашения.')
                .AuxController::uploadForm($contract,FinalSettlement::AGREEMENT_FILE,'Файл подписанного итогового соглашения');
            if ($contract['status']==='ended' && !$bases) {
                $extra.=AuxController::uploadForm($contract,'signed-contract','Подписанный договор для юридической сверки',archiveLegalBasis:true);
            }
            $pending=FinalSettlement::agreementProgress(DB::pdo(),$contract)['signed_file']['id'] ?? '';
            if ($pending!=='' && $mode==='unresolved') $mode='signed';
            $selected=$uploaded!==''?$uploaded:($mode==='signed'?($decision['id'] ?? $pending):'');
            $fields=DirectoryUi::select('agreement_state','Применимость отдельного соглашения',FinalSettlement::AGREEMENT_STATES,$mode,true)
                .DirectoryUi::select('file_id','Подписанное итоговое соглашение',[''=>$agreements?'Выберите загруженный файл':'Сначала загрузите соглашение']+$agreements,$selected)
                .Controller::input('signed_on','Дата подписания итогового соглашения',$decision['signed_on'] ?? '','date',false)
                .DirectoryUi::select('basis_file_id','Подписанный договор или ДС для решения без соглашения',
                    [''=>$bases?'Выберите основание':'Нет сохранённых подписанных договоров или ДС']+$bases,$mode==='not_required'?($decision['id'] ?? ''):'')
                .Controller::input('legal_basis','Пункт или условие подписанных документов',$decision['reason'] ?? '','text',false)
                .self::confirm('Сверил юридическое основание с подписанным документом',false);
        } else {
            if ($contract['status']!=='reconciling') throw new RuntimeException('Договор не на сверке.',409);
            $files=array_filter(ReturnAct::files(DB::pdo(),$id,ReturnAct::ONE_FILE),
                static fn(array $f)=>(int)$f['version']===(int)$contract['version'] && !ReturnAct::receipt(DB::pdo(),$f['id']));
            $extra=AuxController::uploadForm($contract,ReturnAct::ONE_FILE,'Файл одностороннего акта');
            $choices=array_column($files,'filename','id');
            $fields=$choices ? DirectoryUi::select('file_id','Сохранённый файл',[''=>'Выберите файл']+$choices,'',true)
                .Controller::input('signed_on','Дата подписания','','date',true)
                .Controller::input('signer','Кем подписан односторонний акт') : '';
            $extra.=ReturnAct::history(DB::pdo(),$id);
        }
        $body=RentalUI::notice().$extra.($fields!==''?Controller::form($action,$id,(int)$contract['version'],$fields,$label):'');
        $page=in_array($action,FinalSettlement::AGREEMENT_ACTIONS,true)?'approvals':'reconciliation';
        return RentalUI::modal(self::TITLES[$action],$body,'',$page);
    }

    private static function archiveContinuation(array $contract,array $saved): string
    {
        if ($contract['status']!=='ended' || !$contract['finish_date']) {
            throw new RuntimeException('Сохраните дату прекращения архивного договора.',409);
        }
        $db=DB::pdo();
        $id=(int)$contract['id'];
        $options=ContinuousLease::archiveOptions($db,$contract);
        $options=array_intersect_key($options,Access::readableContractIds(array_keys($options)));
        $labels=[''=>'Выберите договор'];
        foreach ($options as $key=>$option) {
            $labels[$key]='№ '.$option['number'].' · с '.Documents::dateText($option['start_date']);
        }
        if ($saved) $labels['none']='Снять связь';
        $body=RentalUI::notice();
        if (!$options && !$saved) {
            $body.=RentalUI::alert('Подходящего договора нет',
                'Следующий договор должен быть на того же арендатора, те же помещения и начинаться на следующий день.');
        } else {
            $next=$options[$saved['contract_id'] ?? 0] ?? null;
            $file=$next?Evidence::findLatest($db,'contract',(int)$next['id'],'signed-contract'):null;
            if ($next && !$file) {
                $body.=AuxController::uploadForm($next,'signed-contract','Подписанный договор № '.$next['number'],archivePredecessor:$id);
            }
            $fields=DirectoryUi::select('successor_id','Следующий договор',$labels,(string)($next['id'] ?? ''),true);
            if ($file) {
                $fields.=Controller::link('/rental/download?id='.$file['id'],'Открыть подписанный договор № '.$next['number']);
            }
            $fields.=self::confirm('Арендатор остался в тех же помещениях',false);
            $body.=Controller::form(FinalSettlement::CONTINUATION,$id,(int)$contract['version'],$fields,'Сохранить связь');
        }
        return RentalUI::modal(self::TITLES[FinalSettlement::CONTINUATION],$body,'','reconciliation');
    }

    private static function financeFields(int $id,array $data,bool $approval=false): string
    {
        $body=Controller::input('debt','Подтверждённый долг, включая переменные расходы, ₽',$data['debt'] ?? '','text',false)
            .Controller::input('penalty','Подтверждённая неустойка, ₽',$data['penalty'] ?? '','text',false)
            .Controller::input('finance_source','Основание сумм',$data['finance_source'] ?? '','text',false)
            .DirectoryUi::select('variable','Переменные расходы',FinalSettlement::VARIABLES,$data['variable'] ?? 'open',true)
            .Controller::input('variable_amount','Переменные расходы, ₽',$data['variable_amount'] ?? '','text',false)
            .Controller::input('variable_source','Исходные данные или причина ожидания',$data['variable_source'] ?? '','text',false);
        $rows=[];
        foreach (FinalSettlement::invoices(DB::pdo(),$id) as $invoice) {
            $i=(int)$invoice['id'];
            $rows[]=['<label class="registry-ui-checkbox"><input type="checkbox" name="invoice_ids[]" value="'.$i.'"'
                .' aria-label="'.View::e('Учесть окончательный счёт № '.$invoice['number']).'"'
                .(in_array($i,$data['invoice_ids'] ?? [],true)?' checked':'').'><span>Учесть</span></label>',
                View::e($invoice['number']),View::e(Controller::money($invoice['amount'])),View::e(Controller::money($invoice['paid']))];
        }
        if ($rows) $body.=Controller::table(['Связь','Счёт','Сумма','Оплачено'],$rows,compact:true);
        return $body.self::confirm('Суммы сверены с основанием',$approval);
    }

    private static function offsetForm(array $contract): string
    {
        $id=(int)$contract['id'];
        $targets=self::visibleOffsetTargets($id);
        if (!$targets) throw new RuntimeException('Нет нового договора с другим ИНН по тому же помещению.',409);
        $options=[''=>'Выберите договор'];
        foreach ($targets as $target) {
            $options[$target['id']]='№'.$target['number'].' · '.$target['name'].' · ИНН '.$target['inn'];
        }
        $fields=RentalUI::pairs([['Договор',$contract['number']],['Контрагент',$contract['party_name']]])
            .PremisesActsCard::hidden('finance_method',FinalSettlement::OFFSET)
            .DirectoryUi::select('offset_target','Договор, на который зачли оплату',$options,'',true)
            .Controller::input('offset_amount','Сумма проведённого зачёта, ₽')
            .Controller::input('offset_reference','Номер и дата документа о зачёте')
            .Controller::input('offset_remaining','Остаток по старому договору после зачёта, ₽')
            .self::confirm('Остаток сверён с учётом переменных расходов и неустойки');
        $body=RentalUI::notice().Controller::form(FinalSettlement::APPROVE_FINANCE,$id,(int)$contract['version'],$fields,'Подтвердить расчёты');
        return RentalUI::modal('Учесть проведённый зачёт',$body,'','reconciliation');
    }

    private static function visibleOffsetTargets(int $id): array
    {
        $targets=FinalSettlement::offsetTargets(DB::pdo(),$id);
        return array_intersect_key($targets,Access::readableContractIds(array_keys($targets)));
    }

    private static function confirm(string $text,bool $required=true): string
    {
        return '<label class="registry-ui-checkbox"><input type="checkbox" name="confirmed" value="1"'
            .($required?' required':'').'><span>'.View::e($text).'</span></label>';
    }
}
