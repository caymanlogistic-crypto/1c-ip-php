<?php
declare(strict_types = 1);
namespace Modules\Rental;
use App\{Auth, Http, View};
use RuntimeException;
final class SourceCards {

    public static function party(): string {
        return PartyDirectory::card();
    }

    public static function draft(): string {
        return ContractForm::render();
    }

    private static function contract(int $id): array {
        Access::contract($id);
        return Controller::query('SELECT c.*,COALESCE(p.name,\'—\') party_name,p.inn party_inn,p.contact party_contact,
            p.email party_email,p.phone party_phone FROM contracts c LEFT JOIN parties p ON p.id=c.party_id WHERE c.id=?', [
            $id
        ])[0] ?? throw new RuntimeException('Договор не найден.', 404);
    }

    private static function date(?string $v): string {
        return $v?(new \DateTimeImmutable($v))->format('d.m.Y'):'—';
    }

    public static function show(): string {
        Auth::requirePermission('rental.read');
        $id = (int)($_GET['id'] ?? 0);
        $c = self::contract($id);
        $role = Auth::user()['role'];
        if (ManagerPacketReview::pending($c)) return ManagerPacketReviewCard::render('contract',$c);
        if ($role==='lawyer' && Auth::can('rental.approve.legal') && LegalReview::assigned($c)
            && RegistryState::managed($c) && \App\PagePolicy::level('rental.approvals',Auth::user())>=2) {
            return LegalHandoffCard::render($c);
        }
        if ($role==='accountant' && AccountantReviewCard::available($c)) return AccountantReviewCard::render($c);
        if(in_array($role,['admin','manager'],true) && Auth::can('rental.write') && \App\PagePolicy::level('rental.contracts',Auth::user())>=2 && empty(json_decode($c['source_json'],true)['imported']) && in_array($c['status'],['draft','returned'],true) && $c['return_to']!=='lawyer')return ContractForm::render();
        if (ContractApprovalPreview::available($c,$role)) return ContractApprovalPreview::render($c);
        if ($c['status']==='active') return ActiveLeaseCard::render($c);
        $managed = empty(json_decode($c['source_json'], true)['imported']);
        $cancelledDuplicate=RusSteelLeaseLink::cancelledDuplicate($c);
        $rows = Controller::query("SELECT o.*,p.id plan_id FROM rental_objects o JOIN contract_objects co ON co.object_id=o.id "
            ."LEFT JOIN rental_facts p ON p.namespace='directory_object_plan' AND p.source_key=CAST(o.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AND p.operative=1 "
            ."WHERE co.contract_id=? ORDER BY o.id", [
            $id
        ]);
        if (($draft=ContractDraft::input($c)) !== null) $rows=ContractDraft::objects(\App\DB::pdo(),$draft);
        $objects = implode(', ', array_column($rows, 'name'));
        foreach (\App\BillingParts::terms(\App\DB::pdo(), 'contract', $id) as $part) {
            $objects .= ($objects!==''?', ':'').PartTerms::label($part);
        }
        $owner=RegistryState::owner($c);
        $personalHandoff=$c['status']==='approved' && $owner==='manager';
        $responsible = $personalHandoff ? 'Менеджер' : match ($c['status']) {
            'legal' => 'Юрист', 'accounting', 'approved' => 'Бухгалтер', 'returned' => $c['return_to'] === 'lawyer'?'Юрист':'Менеджер', default => $managed?'Менеджер':'Не назначен'
        };
        $pairs = [
            [
                'Стадия',
                ($cancelledDuplicate || FinalSettlement::scheduled($c))?RegistryState::stage($c):Controller::status($c['status'])
            ],
            [
                'Ответственный',
                $responsible
            ],
            [
                'Контрагент',
                $c['party_name']
            ],
            [
                'Объекты',
                $objects
            ],
            [
                'Период аренды',
                self::date($c['start_date'])
                . ' — '
                . self::date($c['end_date'])
            ],
            [
                'Аренда с НДС',
                Controller::money($c['amount'])
                . ' / месяц'
            ],
            [
                'Подписание',
                $c['signed']?'Подписи обеих сторон подтверждены':($managed?'Ожидается подписанный экземпляр':'По исходному реестру')
            ]

        ];
        $body = ContractRevision::presentation($c);
        $signedLinks=Documents::signedContractLinks($id);
        if ($signedLinks) $body.='<div class="demo-row">'.implode(' ',$signedLinks).'</div>';
        foreach ($rows as $object) {
            if (empty($object['plan_id'])) continue;
            $body.='<p><a class="btn btn-secondary" href="/rental/object-plan?id='.(int)$object['id'].'&amp;contract_id='.$id
                .'" target="_blank" rel="noopener">План помещения '.View::e($object['name']).'</a></p>';
        }
        $delivery=Delivery::presentation(\App\DB::pdo(),'contract',$id);
        if ($cancelledDuplicate) {
            $body.=RentalUI::alert('Документы и доставка','Исходящий договор №184 аннулирован в Диадоке.')
                .'<div class="demo-row">'.RentalUI::button('Открыть договор №163','/rental/contract?id='.RusSteelLeaseLink::ID).'</div>';
        } elseif ($delivery && $delivery['message']!=='') {
            $body.=RentalUI::alert('Документы и доставка',$delivery['message'],$delivery['error']?'error':'info');
        }
        $body.=PacketEdoDelivery::afterEmail(\App\DB::pdo(),'contract',$c);
        $actions = '';
        $body.=RentalUI::notice();
        if ($c['status'] === 'returned')$body.=RentalUI::alert(Controller::status($c['status']), $c['reason'] ?? '', 'error');
        $actState = null;
        $reviewStates=[];
        if (in_array($c['status'], [
            'reconciling',
            'ended',
            'closed'
        ], true)) {
            $actState = ReturnAct::state(\App\DB::pdo(), $c);
            if (($_GET['tab'] ?? '')==='termination' && FinalReview::ready($c)) return FinalSettlementCard::agreementCard($c);
            $body.=FinalSettlementCard::section($c,$actState).FinalSettlementCard::actions($c);
            $reviews=FinalReview::approvals(\App\DB::pdo(),$id);
            foreach (FinalReview::LABELS as $kind=>$reviewLabel) {
                $reviewStates[$kind]=FinalReview::current(\App\DB::pdo(),$c,$kind,$reviews[$kind] ?? null)
                    || (FinalReview::marker(\App\DB::pdo(),$id,$kind)['state'] ?? '')==='returned';
            }
        }
        $body.=RentalUI::pairs($pairs);
        $body.=OccupiedBillingCard::summary($c,$rows);
        $body.=CustomerBookings::contractOrigin($c).PremisesActsCard::summary($c);
        $body.=SecurityDepositCard::section($c);
        $body.=InitialInvoiceCard::entry($c).InitialInvoiceCard::attachments($c);
        if (!in_array($c['status'],['draft','cancelled'],true)) $body.=LeasePaymentTermsCard::summary($c);
        $body.=ExpiryNoticeCard::entry($c);
        $body.='<div class="demo-row">'.RentalUI::button('Клининг и допуслуги','/rental/services?contract_id='.$id).'</div>';
        $body.=HandoverQuestionCard::section($c).ContractReviewFiles::presentation($c);
        if ($personalHandoff && in_array($role,['manager','admin'],true)) {
            $body.=RentalUI::alert(PersonalDocumentHandoff::STAGE,PersonalDocumentHandoff::TASK.'.','info')
                .LegalHandoffCard::accountantDocuments(PersonalDocumentHandoff::approvedContractFiles(\App\DB::pdo(),$c));
        }
        $add = function(string $label, string $action, bool $primary = false, bool $danger = false)use(&$actions, $id) {
            $user=Auth::user();
            $grant=match($user['role']) {'lawyer'=>'rental.approve.legal','accountant'=>'finance.write','director'=>'rental.approve.executive',default=>'rental.write'};
            if (!Auth::can($grant) || \App\PagePolicy::level(\App\PagePolicy::commandPage($action),$user)<2) return;
            $actions.=RentalUI::button($label, '/rental/action-form?id='
            . $id
            . '&action='
            . urlencode($action), $primary, $danger);
        };
        if (in_array($role, [
            'admin',
            'manager'
        ], true)) {
            if (ContractRevision::available($c)) $add('Пересогласовать договор',ContractRevision::ACTION);
            if(ContractDraft::deletable(\App\DB::pdo(),$c))$add('Удалить черновик','contract.delete');
            if ($managed && in_array($c['status'], [
                'draft',
                'returned'
            ], true) && $c['return_to'] !== 'lawyer') {
                $actions.=RentalUI::button('Редактировать проект', '/rental/edit-contract?id='
                . $id);
                $add('Отправить на согласование', 'contract.submit', true);
            }
            if ($personalHandoff) $add('Документы переданы клиенту','contract.handed',true);
            if ($managed && $c['status']==='sent' && !$c['signed'])$add('Загрузить подписанный договор', 'contract.sign', true);
            if ($c['status'] === 'reconciling' && !$actState['confirmed'] && empty($actState['not_applicable']))$add('Акт возврата', 'contract.return-act', true);
            if ($managed && in_array($c['status'], [
                'returned',
                'legal',
                'accounting',
                'approved',
                'sent'
            ], true))$add('Аннулировать', 'contract.cancel');
        }
        if (in_array($role, [
            'admin',
            'lawyer'
        ], true)) {
            if (LegalReview::assigned($c)) {
                if ($c['status'] === 'legal')$add('Вернуть на доработку','contract.return',danger:$role==='lawyer');
                $add('Проверить и согласовать', 'contract.legal', true);
            }
            if ($c['status'] === 'returned' && $c['return_to'] === 'lawyer')$add('Передать замечания менеджеру','contract.forward',danger:$role==='lawyer');
            if (in_array($c['status'], [
                'reconciling',
                'ended'
            ], true) && empty($reviewStates['legal']))$add('Претензий нет', 'reconcile.legal', true);
        }
        if (in_array($role, [
            'admin',
            'accountant'
        ], true)) {
            if ($c['status'] === 'accounting') {
                $add('Вернуть на доработку','contract.return',danger:$role==='accountant');
                $add('Согласовано', 'contract.packet', true);
            }
            if ($c['status']==='approved' && !$personalHandoff) $add('Пакет и отправка', 'contract.send', true);
            if (in_array($c['status'], [
                'reconciling',
                'ended'
            ], true) && empty($reviewStates['finance']))$add('Взаиморасчёты согласованы', FinalSettlement::APPROVE_FINANCE, true);
        }
        return RentalUI::modal('Договор '
        . $c['number'], $body, $actions, 'contracts-active');
    }

    public static function conditions(): string {
        Auth::requirePermission('rental.read');
        $id = (int)($_GET['id'] ?? 0);
        $c = self::contract($id);
        $out = [];
        $draft=ContractDraft::input($c);
        if ($draft !== null) {
            foreach (ContractDraft::objects(\App\DB::pdo(),$draft) as $object) {
                $price=trim((string)($object['amount'] ?? ''));
                $out[]=[View::e($object['name']),View::e($object['area']),View::e(self::date($c['start_date'])),View::e(self::date($c['end_date'])),View::e($price!==''?$price:'Не подтверждено'),'—'];
            }
            foreach (PartTerms::candidates(\App\DB::pdo(),'contract',$id) as $slot=>$candidate) {
                $price=trim((string)($draft['term_amount'][$slot] ?? ''));
                if ($price==='') continue;
                $part=$candidate['part']['part'];
                $out[]=[View::e('Часть '.$part['number'].' · юридический адрес'),'—',View::e($draft['part_terms'][$slot]['start_date'] ?? ''),View::e($draft['part_terms'][$slot]['end_date'] ?? ''),View::e($price),'—'];
            }
        } else foreach (Controller::query('SELECT o.name,o.area,t.start_date,t.end_date,t.amount,t.effective_date FROM contract_objects co JOIN rental_objects o ON o.id=co.object_id LEFT JOIN contract_terms t ON t.contract_id=co.contract_id AND t.object_id=o.id WHERE co.contract_id=? ORDER BY o.id,t.effective_date,t.id', [
            $id
        ]) as $t)$out[] = [
            View::e($t['name']),
            View::e($t['area']),
            View::e(self::date($t['start_date'] ?? $c['start_date'])),
            View::e(self::date($t['end_date'] ?? $c['end_date'])),
            Controller::money($t['amount']),
            View::e(self::date($t['effective_date']))
        ];
        foreach ($draft===null?\App\BillingParts::terms(\App\DB::pdo(), 'contract', $id):[] as $part) $out[] = [
            View::e(PartTerms::label($part)), View::e($part['area'] ?? '—'),
            View::e(self::date($part['start_date'])), View::e(self::date($part['end_date'])),
            Controller::money($part['amount']), View::e(self::date($part['effective_date'])),
        ];
        return RentalUI::modal('Условия договора '
        . $c['number'], Controller::table([
            'Объект',
            'Площадь для сдачи, м²',
            'Начало',
            'Конец',
            'В месяц с НДС, ₽',
            'ДС с даты'
        ], $out), '', 'contracts-active', tableOnly:true);
    }

    public static function history(): string {
        Auth::requirePermission('rental.read');
        $id = (int)($_GET['contract_id'] ?? 0);
        $c = self::contract($id);
        if (isset($_GET['version']))return ContractHistory::preview($id, (int)$_GET['version']);
        $out = [
        ];
        $archive=($_GET['archive'] ?? '')==='1';$floor=ZeroPoint::eventFloor(\App\DB::pdo());
        foreach (Controller::query("SELECT * FROM rental_events WHERE id ".($archive?'<=?':'>?')." AND (contract_id=? OR (action='party.block' AND JSON_UNQUOTE(JSON_EXTRACT(source_json,'$.kind')) IN ('party-block-projects','committed-rental-workflow-event') AND JSON_CONTAINS(JSON_EXTRACT(source_json,'$.extra.projects'),JSON_OBJECT('id',CAST(? AS UNSIGNED))))) ORDER BY id DESC", [
            $floor,$id,$id
        ]) as $r)$out[] = [
            View::e($r['created_at']),
            View::e($r['actor_name']?:$r['actor_role']),
            View::e(self::historyEventText($r,$id))
        ];
        return RentalUI::modal('История и сообщения · '
        . $c['number'], ($floor>0?'<div class="demo-row">'.RentalUI::button('Текущая работа','/rental/history?contract_id='.$id).RentalUI::button('История до восстановления','/rental/history?contract_id='.$id.'&archive=1').'</div>':'').Controller::table([
            'Время',
            'Участник',
            'Событие'
        ], $out)
        . ContractHistory::listing($id), RentalUI::button('Вернуться к договору', '/rental/contract?id='
        . $id));
    }

    public static function historyEventText(array $event,int $contractId):string {
        if(($event['action']??null)==='party.block'){
            $metadata=json_decode($event['source_json']??'null',true);
            if(in_array($metadata['kind']??null,['party-block-projects','committed-rental-workflow-event'],true))foreach($metadata['extra']['projects']??[] as $project){
                if(($project['id']??null)===$contractId)return 'Договор '.$project['number'].' аннулирован: контрагент заблокирован. '.$project['after']['reason'];
            }
        }
        return $event['description'];
    }

    public static function action(?array $previousPacket = null): string {
        Auth::requirePermission('rental.read');
        $id = (int)($_GET['id'] ?? 0);
        $c = self::contract($id);
        $action = (string)($_GET['action'] ?? '');
        \App\PagePolicy::requireCommand($action);
        if (in_array($action,ManagerPacketReview::ACTIONS,true) && str_starts_with($action,'contract.')) {
            if (!ManagerPacketReview::can(Auth::user())) throw new RuntimeException('Действие доступно менеджеру.',403);
            return ManagerPacketReviewCard::render('contract',$c,$action==='contract.manager-return');
        }
        if ($action==='contract.legal' && Auth::user()['role']==='lawyer' && RegistryState::managed($c)) {
            if (!LegalReview::assigned($c)) throw new RuntimeException('Договор не у юриста.',409);
            return LegalHandoffCard::render($c);
        }
        if (isset($_GET['legal_decision'])) return ApprovalDecision::lawyer($c,$action,(string)$_GET['legal_decision']);
        if (in_array($action,['contract.return','contract.forward'],true)) return ApprovalDecision::returnForRevision($c,$action);
        if ($action===RusSteelLeaseLink::ACTION) return RusSteelLeaseLink::form($c);
        if ($action===RusSteelD20::ACTION) return RusSteelD20::form($c);
        if ($action===ContractRevision::ACTION) return ContractRevision::form($c);
        if ($action==='contract.send' && $c['status']==='approved' && PacketForm::requiresConfirmation('contract',$id)) $action='contract.packet';
        if ($action==='contract.send') return PacketSendCard::render('contract',$c);
        if (Auth::user()['role']==='accountant' && AccountantReviewCard::available($c) && $action==='contract.packet') {
            return AccountantReviewCard::render($c,$previousPacket,$action);
        }
        $allowed = [
            'contract.submit' => 'Отправить на согласование',
            'contract.legal' => 'Проверка юристом',
            'contract.packet' => 'Проверка пакета бухгалтером',
            'contract.sign' => 'Загрузить подписанный договор',
            'contract.return-act' => 'Акт возврата помещения',
            'contract.reconcile' => ActiveLeaseCard::TERMINATE_LABEL,
            'contract.cancel' => 'Аннулировать проект',
            'contract.delete' => 'Удалить черновик',
            'contract.handed' => 'Документы переданы клиенту',
            'contract.close' => 'Завершить финальную сверку',
            'reconcile.legal' => 'Претензий нет',
            ...FinalSettlementCard::TITLES,
            ...SecurityDeposit::TITLES,
            ...HandoverQuestionCard::TITLES
        ];
        $title = $allowed[$action] ?? throw new RuntimeException('Действие не найдено.', 404);
        if ($action === 'contract.return-act') return ReturnAct::form($c);
        if (isset(SecurityDeposit::TITLES[$action])) return SecurityDepositCard::action($id,$action);
        if (isset(FinalSettlementCard::TITLES[$action])
            && ($action!==FinalSettlement::APPROVE_FINANCE || FinalSettlement::scoped(\App\DB::pdo(),$id)
                || ($_GET['finance_method'] ?? '')===FinalSettlement::NO_DEBT)) {
            return FinalSettlementCard::action($c,$action);
        }
        $legalFile=null;
        if ($action==='contract.legal') {
            Service::roles(['lawyer']);
            Auth::requirePermission('rental.approve.legal');
            if (!LegalReview::assigned($c))throw new RuntimeException('Договор не у юриста.',409);
            $legalFile=LegalReview::file($c);
        }
        $fields = $action === 'contract.packet' ? PacketForm::preview('contract', $id, $previousPacket) : RentalUI::pairs([
            [
                'Договор',
                $c['number']
            ],
            [
                'Контрагент',
                $c['party_name']
            ]
        ]);
        if (isset(HandoverQuestionCard::TITLES[$action])) $fields.=HandoverQuestionCard::fields($action, $c);
        if($action==='contract.delete'){
            Service::roles(['manager']);
            if(!ContractDraft::deletable(\App\DB::pdo(),$c))throw new RuntimeException('Этот договор нельзя удалить как черновик.',409);
            $fields.='<span class="registry-ui-modal-text">Удалить черновик? Он исчезнет из рабочих списков. История изменений сохранится.</span>';
        }
        $extra = '';
        if ($action==='contract.submit') {
            Service::roles(['manager']);
            Auth::requirePermission('rental.write');
            Access::contract($id,2);
            if (!in_array($c['status'],['draft','returned'],true) || $c['return_to']==='lawyer' || ManagerPacketReview::pending($c))
                throw new RuntimeException('Договор не готов к отправке юристу.',409);
            $fields.=ContractReviewFiles::fields($c);
        }
        if ($action==='contract.legal')$fields.=LegalReview::context($c).LegalReview::fileFields($legalFile);
        $formId = 'rental-action-'
        . bin2hex(random_bytes(6));
        if (in_array($action, [
            'contract.cancel',
            'contract.reconcile'
        ], true))$fields.=Controller::input('reason', 'Причина', '', 'text', true);
        if ($action==='contract.reconcile') {
            Service::roles(['manager']);
            Auth::requirePermission('rental.write');
            Access::contract($id,2);
            if ($c['status']!=='active') throw new RuntimeException('Договор не действует.',409);
            $fields.=Controller::input('finish_date','Дата прекращения договора',$c['end_date'],'date',true)
                .PremisesActsCard::hidden('closing_scope','1').FinalSettlementCard::timelineFields();
        }
        if (in_array($action, [
            'contract.legal',
            'contract.packet'
        ], true)) {
            $fields.='<label class="registry-ui-checkbox">'
            . '<input type="checkbox" name="counterparty_confirmed" value="1" required>'
            . '<span>Контрагент и реквизиты проверены</span>'
            . '</label>'
            . '<label class="registry-ui-checkbox">'
            . '<input type="checkbox" name="financial_confirmed" value="1" required>'
            . '<span>Финансовые условия проверены</span>'
            . '</label>';
            if ($action === 'contract.packet')$fields.='<label class="registry-ui-checkbox">'
            . '<input type="checkbox" name="document_confirmed" value="1" required>'
            . '<span>Документ и состав пакета проверены</span>'
            . '</label>';
            else {
                $extra = LegalReview::upload($c)
                . WordPack::action($c)
                . (TemplateAssets::contractKind(\App\DB::pdo(),$c)==='office'?RentalUI::button('Word: смена номера помещения','/rental/word-form?id='.$id.'&version='.$c['version'].'&mode=room-change'):'');
            }
        }
        if ($action === 'contract.sign') {
            $fields.='<label class="registry-ui-checkbox"><input type="checkbox" name="both_signed" value="1" required><span>Подписано обеими сторонами</span></label>';
            $fields.=Controller::input('actual_signature_date','Фактическая дата подписания','','date',false);
            $extra = AuxController::uploadForm($c, 'signed-contract', 'Подписанный файл');
        }
        if (in_array($action, [
            FinalSettlement::APPROVE_FINANCE,
            'reconcile.legal',
            'contract.handed'
        ], true))$fields.='<label class="registry-ui-checkbox">'
        . '<input type="checkbox" name="confirmed" value="1" required>'
        . '<span>Проверка выполнена, подтверждаю результат</span>'
        . '</label>';
        $body = '<form id="'
        . $formId
        . '"'.(in_array($action,['contract.legal','contract.packet','contract.submit'],true)?' class="registry-ui-modal-grid"':'')
        . ($action==='contract.submit'?' enctype="multipart/form-data"':'')
        . ' method="post" action="/rental/action"><input type="hidden" name="_csrf" value="'
        . View::e(Http::csrf())
        . '"><input type="hidden" name="id" value="'
        . $id
        . '"><input type="hidden" name="version" value="'
        . $c['version']
        . '"><input type="hidden" name="action" value="'
        . View::e($action)
        . '"><input type="hidden" name="command_key" value="'
        . bin2hex(random_bytes(16))
        . '">'
        . $fields
        . '</form>'
        . $extra;
        $foot = '<button class="btn '.(in_array($action,['contract.delete','contract.reconcile'],true)?'btn-danger':'btn-primary').'" type="submit" form="'
        . $formId
        . '"'.($action==='contract.legal' && !$legalFile?' disabled':'').'>'
        . ($action==='contract.legal'?'Согласовать и передать бухгалтеру':($action==='contract.delete'?'Удалить черновик':'Подтвердить')).'</button>';
        return RentalUI::modal($title,$body,$foot,$action==='contract.reconcile'?'contracts-active':'contracts');
    }
}
