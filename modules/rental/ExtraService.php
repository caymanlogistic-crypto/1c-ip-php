<?php
declare(strict_types = 1);
namespace Modules\Rental;
use PDO;
use RuntimeException;
use App\Audit;
final class ExtraService {

    private static function next(PDO $p, string $table): int {
        return \App\BusinessIds::next($p,$table,9000000);
    }

    private static function update(PDO $p, string $table, int $id, array $fields): void {
        $set = [
        ];
        foreach ($fields as $k => $v)$set[] = '`'
        . $k
        . '`=?';
        $p->prepare('UPDATE '
        . $table
        . ' SET '
        . implode(',', $set)
        . ',version=version+1 WHERE id=?')->execute([
            ...array_values($fields),
            $id
        ]);
    }

    public static function execute(PDO $p, array $u, string $action, array $in, ?AddendumReviewWord $reviewWord=null,array &$createdFiles=[]): array {
        $id = (int)($in['id'] ?? 0);
        $message = 'Изменение сохранено.';
        if (str_starts_with($action, 'invoice.'))return FinanceService::execute($p, $u, $action, $in);
        if ($action==='organization.bank.save') return OrganizationBank::save($p,$u,$in);
        if ($action===PartyDeliveryChannel::SAVE) return PartyDeliveryChannel::save($p,$u,$in);
        if (in_array($action, [
            'party.save',
            'cadastre.save',
            'object.save',
            'organization.save'
        ], true)) {
            Service::roles(match ($action) {
                'party.save' => DirectoryRules::partySaveRoles($id),
                'organization.save' => ['accountant'],
                default => ['manager'],
            });
            $table = match ($action) {
                'party.save' => 'parties', 'cadastre.save' => 'cadastre', 'object.save' => 'rental_objects', default => 'organization'
            };
            $old = $id?Service::get($p, $table, $id):null;
            if ($old)Service::version($old, $in);
            $fields = [
            ];
            $directoryAudit=[];
            if ($table === 'parties') {
                if ($old && WorkspaceReset::hidden($old))throw new RuntimeException('Контрагент не найден.',404);
                if (!DirectoryRules::canEditPartyPassport($id,$u['role']) && array_key_exists('passport',$in)) {
                    throw new RuntimeException('Паспортные сведения существующего контрагента недоступны для изменения.',403);
                }
                $fields=DirectoryRules::party($in,$old);
                $partyDetails=DirectoryRules::partyDetails($in,$old?DirectoryDetails::read($p,'parties',$id):[]);
                $type=$partyDetails['party_type'] ?? '';
                if ($type==='company' && !empty($fields['kpp']) && !preg_match('/^\d{9}$/D',$fields['kpp']))
                    throw new RuntimeException('КПП должен содержать 9 цифр.',422);
                if ($fields['inn']!=='') {
                    // Lock the identity range in the command transaction, including concurrent inserts.
                    $q=$p->query('SELECT id,inn,blocked FROM parties p WHERE '.WorkspaceReset::visibleSql('p').' ORDER BY id FOR UPDATE');
                    foreach ($q->fetchAll() as $existing) {
                        if((int)$existing['id']===$id || preg_replace('/\D/','',(string)$existing['inn'])!==$fields['inn'])continue;
                        if($existing['blocked'])throw new RuntimeException('Работа с контрагентом с этим ИНН заблокирована.',422);
                        if(!$old || preg_replace('/\D/','',(string)$old['inn'])!==$fields['inn'])throw new RuntimeException('Контрагент с ИНН '.$fields['inn'].' уже существует. Выберите существующую карточку.',422);
                    }
                }
                $keys=['bank','account','bik','correspondent_account'];
                $bankInput=array_intersect_key($in,array_flip($keys));
                if (($old || $type==='person') && !array_filter($bankInput,static fn($value)=>trim((string)$value)!=='')) {
                    $in=array_diff_key($in,$bankInput);
                } elseif (!$old || $bankInput) {
                    $in=array_replace($in,DirectoryRules::bank($in));
                }
            }
            elseif($table === 'cadastre') {
                if (trim((string)($in['floor'] ?? ''))==='') throw new RuntimeException('Укажите этаж.',422);
                $area = Service::area($in['area'] ?? '');
                if (bccomp($area, '0', 2) <= 0)throw new RuntimeException('Площадь должна быть положительной.');
                if ($id) {
                    $q = $p->prepare('SELECT COALESCE(SUM(area),0) FROM rental_objects WHERE cadastre_id=?');
                    $q->execute([
                        $id
                    ]);
                    if (bccomp(bcadd($area, '0.001', 4), (string)$q->fetchColumn(), 4)<0 && (!$old || $old['area'] === null || bccomp($area, $old['area'], 4)<0))throw new RuntimeException('Площадь меньше суммы дочерних объектов.');
                }
                $number = trim($in['number'] ?? '');
                if (!$number)throw new RuntimeException('Укажите кадастровый номер.');
                $q = $p->prepare('SELECT id FROM cadastre WHERE number=? AND id<>? LIMIT 1 FOR UPDATE');
                $q->execute([
                    $number,
                    $id
                ]);
                if ($q->fetchColumn() && (!$old || $old['number'] !== $number))throw new RuntimeException('Кадастровый объект с таким номером уже существует.');
                $fields = [
                    'number' => $number,
                    'area' => $area,
                    'floor' => $in['floor'] ?? '',
                    'type' => $in['type'] ?? 'Нежилое помещение',
                    'rentable' => DirectoryRules::boolean($in['rentable'] ?? 1)
                ];
            }
            elseif($table === 'rental_objects') {
                $parent = Service::get($p, 'cadastre', (int)($in['cadastre_id'] ?? 0));
                if (!DirectoryScope::realCadastre($parent) || !DirectoryScope::cadastreAvailable($parent))throw new RuntimeException('Кадастровый объект не разрешён для сдачи.');
                if (trim((string)($in['floor'] ?? ''))==='') throw new RuntimeException('Укажите этаж.',422);
                $area = Service::area($in['area'] ?? '');
                if (bccomp($area, '0', 2) <= 0)throw new RuntimeException('Площадь должна быть положительной.');
                $q = $p->prepare('SELECT COALESCE(SUM(area),0) FROM rental_objects WHERE cadastre_id=? AND id<>?');
                $q->execute([
                    $parent['id'],
                    $id
                ]);
                if ($parent['area'] === null || bccomp(bcadd((string)$q->fetchColumn(), $area, 4), bcadd($parent['area'], '0.001', 4), 4)>0 && (!$old || (int)$old['cadastre_id'] !== (int)$parent['id'] || $old['area'] === null || bccomp($area, $old['area'], 4)>0))throw new RuntimeException('Превышен остаток площади кадастрового объекта.');
                $active = DirectoryRules::boolean($in['active'] ?? 1);
                $fields = [
                    'name' => trim($in['name'] ?? ''),
                    'type' => $in['type'] ?? 'Офис',
                    'area' => $area,
                    'floor' => $in['floor'] ?? '',
                    'cadastre_id' => $parent['id'],
                    'active' => $active
                ];
                if (array_key_exists('free_since', $in)) {
                    $fields['free_since'] = $in['free_since'] === ''?null:Service::date($in['free_since']);
                    if ($fields['free_since'] !== null && $fields['free_since']>date('Y-m-d'))throw new RuntimeException('Дата освобождения не может быть в будущем.');
                }
                if (!$fields['name'])throw new RuntimeException('Укажите наименование объекта.');
                if ($old && (int)$old['active'] !== $active) {
                    $date = Service::date((string)($in['active_on'] ?? ''));
                    if ($date>date('Y-m-d')) throw new RuntimeException('Дата изменения состояния не может быть в будущем.',422);
                    $q=$p->prepare('SELECT MAX(started_on) FROM rental_object_periods WHERE object_id=?');$q->execute([$id]);
                    $last=$q->fetchColumn();
                    if ($last && $date<$last) throw new RuntimeException('Дата изменения состояния раньше последнего изменения.',422);
                    $p->prepare('UPDATE rental_object_periods SET ended_on=? WHERE object_id=? AND ended_on IS NULL')->execute([
                        $date,
                        $id
                    ]);
                    $p->prepare('INSERT INTO rental_object_periods(object_id,active,started_on,reason) VALUES(?,?,?,?)')->execute([
                        $id,
                        $active,
                        $date,
                        $in['reason'] ?? ''
                    ]);
                }
            }
            else {
                $fields=DirectoryRules::organization($in);
            }
            if ($old)self::update($p, $table, $id, $fields);
            else {
                $id = $table === 'organization'?1:self::next($p, $table);
                $fields = [
                    'id' => $id
                ]+$fields+[
                    'source_json' => '{}'
                ];
                $p->prepare('INSERT INTO '
                . $table
                . ' (`'
                . implode('`,`', array_keys($fields))
                . '`) VALUES('
                . implode(',', array_fill(0, count($fields), '?'))
                . ')')->execute(array_values($fields));
            }
            if ($table==='parties' && $partyDetails) DirectoryDetails::store($p,$table,$id,$partyDetails);
            if ($table==='parties' && !$old) PartyLegalReview::requireOnNewParty($p,$id);
            if ($table==='cadastre' && (array_key_exists('ownership_record',$in) || array_key_exists('ownership_date',$in))) {
                $details=DirectoryDetails::read($p,$table,$id);
                foreach (['ownership_record','ownership_date'] as $field) {
                    if (array_key_exists($field,$in)) $details[$field]=DirectoryDetails::text($in,$field,150);
                }
                if (empty($details['ownership_record'])!==empty($details['ownership_date']))
                    throw new RuntimeException('Укажите номер и дату записи ЕГРН вместе.',422);
                if (!empty($details['ownership_date'])) Service::date($details['ownership_date']);
                DirectoryDetails::store($p,$table,$id,$details);
            }
            if ($table==='rental_objects') {
                if (array_key_exists('building_room_number',$in) || array_key_exists(ObjectPlan::INTERNAL_NUMBER,$in)) {
                    $details=DirectoryDetails::read($p,$table,$id);
                    if (array_key_exists('building_room_number',$in)) {
                        $details['building_room_number']=DirectoryDetails::text($in,'building_room_number',150);
                    }
                    if (array_key_exists(ObjectPlan::INTERNAL_NUMBER,$in)) {
                        $internal=DirectoryRules::boolean($in[ObjectPlan::INTERNAL_NUMBER]);
                        if ($internal && empty($details['building_room_number']) && ($fields['type']!=='Офис'
                            || !ObjectPlan::hasRoomBoundaries($in['object_plan'] ?? DirectoryDetails::read($p,'object_plan',$id)))) {
                            throw new RuntimeException('Для внутреннего номера загрузите план офиса с границами помещения.',422);
                        }
                        $details[ObjectPlan::INTERNAL_NUMBER]=(bool)$internal && empty($details['building_room_number']);
                        $directoryAudit[ObjectPlan::INTERNAL_NUMBER]=$details[ObjectPlan::INTERNAL_NUMBER];
                    }
                    DirectoryDetails::store($p,$table,$id,$details);
                }
                if (isset($in['object_plan'])) DirectoryDetails::store($p,'object_plan',$id,$in['object_plan']);
            }
            if ($table === 'rental_objects' && !$old)$p->prepare('INSERT INTO rental_object_periods(object_id,active,started_on,reason) VALUES(?,?,CURRENT_DATE,?)')->execute([
                $id,
                $fields['active'],
                $in['reason'] ?? 'Создание объекта'
            ]);
            foreach ($fields as $field => $value)$p->prepare('INSERT INTO rental_field_overrides(entity_type,entity_id,field_name,actor_id) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE actor_id=VALUES(actor_id),changed_at=CURRENT_TIMESTAMP')->execute([
                $table,
                $id,
                $field,
                $u['id']
            ]);
            if ($table === 'parties' && array_key_exists('account', $in)) {
                $q=$p->prepare('SELECT * FROM party_bank_accounts WHERE party_id=? AND operational=1 ORDER BY id LIMIT 1');
                $q->execute([$id]);
                $oldBank=$q->fetch();
                if ($oldBank && $in['bank']===DirectoryUi::bankName($oldBank)) $in['bank']=$oldBank['bank'];
                $account = trim($in['account']);
                if ($account && !preg_match('/^\d{20}$/D', $account))throw new RuntimeException('Банковский счёт должен содержать 20 цифр.');
                $p->prepare('UPDATE party_bank_accounts SET operational=0 WHERE party_id=?')->execute([
                    $id
                ]);
                if ($account)$p->prepare("INSERT INTO party_bank_accounts(party_id,bank,account,bik,correspondent_account,operational,source_json) VALUES(?,?,?,?,?,1,'{}')")->execute([
                    $id,
                    $in['bank'] ?? '',
                    $account,
                    $in['bik'] ?? '',
                    $in['correspondent_account'] ?? ''
                ]);
            }
            Service::event($p, $u, $action, 'Сохранена карточка '
            . $table
            . ' #'
            . $id);
            Audit::record($action, $table, $id, $old, $fields+$directoryAudit);
            return [
                'id' => $id,
                'message' => $message
            ];
        }
        if (str_starts_with($action, 'reservation.')) {
            Service::roles([
                'manager'
            ]);
            $old = $id?Service::get($p, 'reservations', $id):null;
            if ($old) {
                Service::version($old, $in);
                if ($old['document_id'] !== null)throw new RuntimeException('Резервирование по допсоглашению меняется через само ДС.');
            }
            if ($old && WorkspaceReset::hidden($old)) throw new RuntimeException('Резервирование не найдено.',404);
            $stopped=$old ? CustomerBookings::stopped($p,$old) : null;
            $reason='';
            if ($action === 'reservation.cancel') {
                if (!$old || (!CustomerBookings::openForDecision($old) && !$stopped)
                    || (!$stopped && CustomerBookings::expired($old,date('Y-m-d'))))
                    throw new RuntimeException('Резервирование уже завершено.',409);
                if ($stopped && ($in['client_declined'] ?? null)!=='1')
                    throw new RuntimeException('Подтвердите отказ клиента или верните заявку в работу.',422);
                $reason=trim((string)($in['reason'] ?? '')) ?: 'Снято менеджером';
                if (($in['client_declined'] ?? '')==='1') $reason='Клиент отказался. '.$reason;
                $source=Importer::decodeExact($old['source_json']);
                $source['cancellation']=['reason'=>$reason,'contract_id'=>$stopped['id'] ?? null];
                $p->prepare("UPDATE reservations SET status='cancelled',source_json=?,version=version+1 WHERE id=?")
                    ->execute([Importer::json($source),$id]);
            }
            elseif (in_array($action,['reservation.extend','reservation.reopen'],true)) {
                $reopen=$action==='reservation.reopen';
                if (!$old || ($reopen ? !$stopped : !CustomerBookings::openForDecision($old) || CustomerBookings::expired($old,date('Y-m-d'))))
                    throw new RuntimeException('Действие недоступно для этой заявки.',409);
                $until=$reopen ? $old['until_date'] : Service::date($in['until_date'] ?? '');
                if ($reopen && $until<date('Y-m-d'))
                    throw new RuntimeException('Исходный срок истёк. Создайте новое резервирование.',409);
                if (!$reopen && ($until<date('Y-m-d') || $until<=$old['until_date']))
                    throw new RuntimeException('Укажите новую дату окончания резервирования.',422);
                if ($old['party_id'] && Service::blockedPartyForNew($p,Service::get($p,'parties',(int)$old['party_id'])))
                    throw new RuntimeException('Контрагент заблокирован.',409);
                $start=max(date('Y-m-d'),$old['start_date']);
                Service::available($p,[(int)$old['object_id']],$start,$start,null,null,false,null,true);
                $reason=$reopen ? trim((string)($in['reason'] ?? '')) : 'Срок продлён менеджером';
                if ($reopen && ($reason==='' || ($in['still_interested'] ?? null)!=='1'))
                    throw new RuntimeException('Подтвердите интерес клиента и укажите основание.',422);
                $source=Importer::decodeExact($old['source_json']);
                if ($reopen) {
                    $source['last_reopened']=['contract_id'=>(int)$stopped['id'],'reason'=>$reason];
                    unset($source['cancellation']);
                }
                $p->prepare("UPDATE reservations SET until_date=?,status='active',contract_id=NULL,source_json=?,version=version+1 WHERE id=?")
                    ->execute([$until,Importer::json($source),$id]);
            }
            elseif($action === 'reservation.create') {
                $oid=filter_var($in['object_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if ($oid===false) throw new RuntimeException('Выберите помещение.',422);
                $whitespace='[\p{Z}\x{9}-\x{D}\x{FEFF}]';
                $text=static fn(mixed $value): string => is_string($value)?preg_replace('/^'.$whitespace.'+|'.$whitespace.'+$/u','',$value) ?? '':'';
                $client=$text($in['client_name'] ?? null);
                $comment=$text($in['comment'] ?? null);
                if ($client==='') throw new RuntimeException('Укажите предварительное имя клиента.',422);
                if ($comment==='') throw new RuntimeException('Укажите комментарий к резервированию.',422);
                $start=Service::date(is_string($in['start_date'] ?? null)?$in['start_date']:'');
                $until=Service::date(is_string($in['until_date'] ?? null)?$in['until_date']:'');
                if ($until<date('Y-m-d'))throw new RuntimeException('Срок резервирования уже истёк.');
                $party = !empty($in['party_id'])?(int)$in['party_id']:null;
                if ($party) {
                    $pa = Service::get($p, 'parties', $party);
                    if ($pa['blocked'])throw new RuntimeException('Контрагент заблокирован.');
                }
                Service::available($p, [
                    $oid
                ], $start, $start, null, null, false, null, true);
                $id = self::next($p, 'reservations');
                $p->prepare("INSERT INTO reservations(id,object_id,party_id,client_name,author_id,start_date,end_date,until_date,status,comment,source_json) VALUES(?,?,?,?,?,?,NULL,?,'active',?,'{}')")->execute([
                    $id,
                    $oid,
                    $party,
                    $client,
                    $u['id'],
                    $start,
                    $until,
                    $comment
                ]);
            }
            else throw new RuntimeException('Неизвестное действие резервирования.');
            $current=Service::get($p,'reservations',$id);
            CustomerBookings::history($p,$action,$old,$current,$reason,isset($stopped['id'])?(int)$stopped['id']:null,null,false,(string)$in['command_key']);
            Service::event($p,$u,$action,'Резервирование №'.$id.($reason!==''?' · '.$reason:''),isset($stopped['id'])?(int)$stopped['id']:null);
            return [
                'id' => $id,
                'message' => $action === 'reservation.cancel'?'Резервирование снято.':'Резервирование сохранено.'
            ];
        }
        if (str_starts_with($action, 'template.')) return TemplateService::execute($p,$u,$action,$in);
        if (str_starts_with($action, 'document.'))return self::document($p, $u, $action, $in,$reviewWord,$createdFiles);
        if ($action === FinalSettlement::APPROVE_FINANCE || $action === 'reconcile.legal') {
            $c = Service::get($p, 'contracts', $id);
            Service::version($c, $in);
            if (!in_array($c['status'], [
                'reconciling',
                'ended'
            ], true))throw new RuntimeException('Договор не на финальной сверке.');
            $financeReview=$action===FinalSettlement::APPROVE_FINANCE;
            $field=$financeReview?'finance_review':'legal_review';
            Service::roles($financeReview?[
                'accountant'
            ]:[
                'lawyer'
            ]);
            if (empty($in['confirmed']))throw new RuntimeException('Подтвердите результат сверки.');
            $reviewKind=$financeReview?'finance':'legal';
            $finance=null;
            if ($financeReview && ($in['finance_method'] ?? '')===FinalSettlement::OFFSET) {
                Access::contract($id,2);
                $finance=FinalSettlement::recordedOffsetInput($p,$id,$in);
            } elseif ($financeReview && ($in['finance_method'] ?? '')===FinalSettlement::NO_DEBT) {
                Access::contract($id,2);
                if (!empty($c['finance_review'])
                    && FinalReview::current($p,$c,'finance',FinalReview::approvals($p,$id)['finance'] ?? null)) {
                    throw new RuntimeException('Финансовая сверка уже подтверждена.',409);
                }
                $finance=FinalSettlement::noDebtInput($p,$id,$in);
            } elseif ($financeReview && ($in['with_financial_basis'] ?? '')==='1') {
                Access::contract($id,2);
                $finance=FinalSettlement::financialInput($p,$id,$in);
            }
            FinalReview::assertApproval($p,$c,$u,$reviewKind,$finance);
            $previous=FinalReview::approvals($p,$id)[$reviewKind] ?? null;
            if ($finance!==null) FinalSettlement::recordApprovedFinance($p,$u,$id,$finance);
            if ($financeReview) {
                $scope=FinalSettlement::scoped($p,$id) ? " AND COALESCE(kind,'')<>'Обеспечительный платёж'" : '';
                $p->prepare("UPDATE invoices SET manual_review=0,control_closed=1 WHERE contract_id=? AND status='active'".$scope)->execute([$id]);
            }
            $signature = Evidence::signature($p, $id);
            $p->prepare('INSERT INTO rental_reviews(contract_id,kind,baseline_hash,actor_id) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE baseline_hash=VALUES(baseline_hash),actor_id=VALUES(actor_id),confirmed_at=CURRENT_TIMESTAMP')->execute([
                $id,
                $reviewKind,
                $signature,
                $u['id']
            ]);
            $p->prepare('UPDATE contracts SET '
            . $field
            . '=1,version=version+1 WHERE id=?')->execute([
                $id
            ]);
            FinalReview::approved($p,$c,$u,$reviewKind,$previous);
            Service::event($p, $u, $action, 'Проверка финальной сверки: '
            . $field, $id);
            if (Evidence::complete($p, $id)) {
                $summary=ReturnAct::alternative($p,$c)
                    ?'Бухгалтер и юрист подтвердили сверку. Физический возврат не применяется. Договор завершён.'
                    :'Бухгалтер, юрист и акт возврата подтверждены; договор завершён';
                Service::event($p,$u,'contract.completed',$summary,$id);
            }
            return [
                'message' => $message
            ];
        }
        throw new RuntimeException('Неизвестное действие.');
    }

    private static function document(PDO $p, array $u, string $action, array $in, ?AddendumReviewWord $reviewWord=null,array &$createdFiles=[]): array {
        $id = (int)($in['id'] ?? 0);
        $d = $id?Service::get($p, 'rental_documents', $id):null;
        if ($d)Service::version($d, $in);
        $c = Service::get($p, 'contracts', (int)($d['contract_id'] ?? $in['contract_id'] ?? 0));
        if(ContractDraft::deleted($c))throw new RuntimeException('Договор не найден.',404);
        if (in_array($action, AddendumCorrection::ACTIONS, true)) {
            if (!$d) throw new RuntimeException('Документ не найден.',404);
            return AddendumCorrection::execute($p,$u,$action,$d,$in);
        }
        if ($d && in_array($action,['document.send','document.handed','document.sign','document.apply'],true)) {
            AddendumCorrection::assertCanProcess($p,$d);
        }
        $manual = $action===ManualAddendum::SAVE;
        if ($d && ManualAddendum::isManual($d) && !$manual && !in_array($action,['document.cancel','document.return-removed'],true)) {
            throw new RuntimeException('Ручную запись можно обновить из её карточки.',409);
        }
        if ($manual) {
            Access::contract((int)$c['id'],2);
            Service::roles(['manager']);
            if ((int)($in['base_version'] ?? 0)!==(int)$c['version'] || ($d && $d['status']!=='draft')) {
                throw new RuntimeException('Условия договора или стадия ДС изменились. Откройте карточку заново.',409);
            }
            if ((string)($in['manual_confirmed'] ?? '')!=='1') throw new RuntimeException('Подтвердите проверку введённых условий.',422);
        }
        if ($action==='document.send') {
            if (!$d) throw new RuntimeException('Документ не найден.',404);
            Service::roles(['accountant']);
            if (PersonalDocumentHandoff::forParty($p,(int)$c['party_id']))
                throw new RuntimeException('Документы физлицу передаёт менеджер лично.',409);
            $intent=Delivery::prepareDocument($p,$u,$d,$in);
            Service::event($p,$u,$action,'Подготовлена отправка ДС и счетов; подтверждение транспорта ещё не получено.',(int)$c['id']);
            return ['id'=>$id,'intent'=>$intent,'message'=>$intent['send_error'] ?? (in_array($intent['status'],['unknown','claimed'],true)
                ?'Результат прежней отправки требует сверки. Повторная отправка запрещена.':'Пакет ДС подготовлен. Отправка ещё не подтверждена.')];
        }
        if ($action === 'document.return-removed') {
            Service::roles([
                'manager'
            ]);
            if (!$d || !$d['applied'] || !in_array($d['status'],['signed','applied'],true) || empty($in['both_signed']))throw new RuntimeException('Нужен подписанный акт возврата исключённых помещений.');
            $date = Service::date($in['return_date'] ?? '');
            if ($date<$d['effective_date'] || $date>date('Y-m-d'))throw new RuntimeException('Проверьте дату фактического возврата.');
            $file = Evidence::latest($p, 'document', $id, 'removed-return-act', (int)$d['version']);
            $p->prepare('UPDATE rental_object_holds SET return_confirmed=1,return_date=?,return_file_id=? WHERE document_id=? AND return_confirmed=0')->execute([
                $date,
                $file['id'],
                $id
            ]);
            $p->prepare('UPDATE rental_objects o JOIN rental_object_holds h ON h.object_id=o.id SET o.free_since=?,o.version=o.version+1 WHERE '.\App\ContractOccupancy::physicalPredicate('h').' AND h.document_id=? AND h.return_confirmed=1')->execute([
                $date,
                $id
            ]);
            $p->prepare('UPDATE rental_documents SET version=version+1 WHERE id=?')->execute([
                $id
            ]);
            Service::event($p, $u, $action, 'Загружен акт возврата исключённых помещений по ДС №'
            . $d['number'], (int)$c['id']);
            return [
                'id' => $id,
                'message' => 'Фактический возврат помещений подтверждён.'
            ];
        }
        if ($action === 'document.apply' && $d && $d['applied'])return [
            'id' => $id,
            'message' => 'Условия уже применены; повторного начисления нет.'
        ];
        if (in_array($c['status'], [
            'closed',
            'cancelled'
        ], true))throw new RuntimeException('Работа по договору завершена.');
        if ($d && $action!=='document.manager-return' && $d['base_hash'] !== Evidence::documentBase($p, (int)$c['id']))throw new RuntimeException('Исходные условия договора изменились. Создайте ДС по актуальным условиям.');
        if (in_array($action, [
            'document.create',
            'document.edit',
            ManualAddendum::SAVE
        ], true)) {
            Service::roles([
                'manager'
            ]);
            if ($c['status'] !== 'active')throw new RuntimeException('Допсоглашение создаётся к действующему договору.');
            $continuation=ExpiryContinuation::context($p,$d,$in,'addendum');
            if ($manual && $continuation) throw new RuntimeException('ДС связано с уведомлением о продлении. Проверьте согласованные условия в карточке уведомления.',409);
            if ($continuation && !$d && $continuation['link'])
                return ['id'=>$continuation['link']['id'],'message'=>'Связанное ДС уже подготовлено.'];
            ExpiryContinuation::validate($continuation,$in,'addendum');
            if ($d && (!in_array($d['status'], [
                'draft',
                'returned'
            ], true) || $d['applied'] || ($d['status'] === 'returned' && $d['return_to'] !== 'manager')))throw new RuntimeException('Редактирование ДС не назначено менеджеру.');
            if (isset($in['base_version']) && (int)$in['base_version'] !== (int)$c['version'])throw new RuntimeException('Исходный договор изменился.');
            $q = $p->prepare("SELECT id FROM rental_documents WHERE contract_id=? AND id<>? AND applied=0 AND status<>'cancelled' LIMIT 1 FOR UPDATE");
            $q->execute([
                $c['id'],
                $id
            ]);
            if ($q->fetchColumn())throw new RuntimeException('По договору уже есть незавершённое ДС.');
            $kind = $in['kind'] ?? $d['kind'] ?? 'renewal';
            if ($manual && $kind!=='renewal') throw new RuntimeException('Ручной ввод доступен для изменения условий действующего договора.',422);
            if (!in_array($kind, [
                'renewal',
                'termination'
            ], true))throw new RuntimeException('Тип допсоглашения неизвестен.');
            $effective = Service::date($in['effective_date'] ?? $d['effective_date'] ?? '');
            $selection = $manual ? ['scope'=>'change','percent'=>null]
                : AddendumIndexation::selection($continuation || $kind!=='renewal' ? [] : $in,$d);
            AddendumIndexation::validate($p,$c,$in,$selection,$effective);
            $terms = Addenda::terms($p, $c, $in, $d);
            if ($terms['end']<$effective)throw new RuntimeException('Срок помещений заканчивается раньше вступления ДС в силу.');
            $number = trim($in['number'] ?? $d['number'] ?? '');
            $date = Service::date($in['document_date'] ?? $d['document_date'] ?? '');
            if (!$number)throw new RuntimeException('Укажите номер ДС.');
            $review = $manual ? ManualAddendum::review($p,$c,$effective,$number,$terms) : '';
            $status = $manual ? ($review===''?'applied':'draft') : (($in['intent'] ?? 'draft')==='submit'?'legal':'draft');
            if ($d && $d['status'] === 'returned' && $status === 'draft')throw new RuntimeException('Доработанное ДС нужно повторно направить на согласование.');
            $baseDate = !empty($in['base_date'])?Service::date($in['base_date']):($d['base_date'] ?? $c['document_date']);
            $partEdit = null;
            if ($d) {
                $snapshot = $d;
                $partSnapshot = \App\BillingPartHistory::snapshot($p, 'document', $id, (int)$d['version']);
                if ($partSnapshot !== null) $snapshot['part_terms'] = $partSnapshot;
                if (array_key_exists('part_rows', $terms)) {
                    $partEdit = \App\BillingPartTerms::beginEdit($p, 'document', $id, (int)$d['version']);
                }
                $p->prepare('INSERT INTO rental_document_versions(document_id,version,snapshot_json,actor_id) VALUES(?,?,?,?)')->execute([
                    $id,
                    $d['version'],
                    Importer::json($snapshot),
                    $u['id']
                ]);
                $p->prepare('UPDATE rental_documents SET number=?,document_date=?,effective_date=?,start_date=?,end_date=?,amount=?,status=?,return_to=NULL,reason=NULL,version=version+1 WHERE id=?')->execute([
                    $number,
                    $date,
                    $effective,
                    $terms['start'],
                    $terms['end'],
                    $terms['amount'],
                    $status,
                    $id
                ]);
                $p->prepare("DELETE FROM rental_approvals WHERE entity_type='document' AND entity_id=?")->execute([
                    $id
                ]);
            }
            else {
                $id = self::next($p, 'rental_documents');
                if (array_key_exists('part_rows', $terms)) {
                    $partEdit = \App\BillingPartTerms::beginCreation($p, 'document', $id, [
                        'actor_id' => (int)$u['id'], 'command_key' => (string)$in['command_key'],
                        'source_rule_sha256' => \App\BillingPartAdmission::NATIVE_SOURCE,
                        'parent_contract_id' => (int)$c['id'], 'initial_status' => $status,
                    ]);
                }
                $p->prepare("INSERT INTO rental_documents(id,contract_id,number,kind,status,effective_date,document_date,start_date,end_date,amount,base_version,base_hash,source_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'{}')")->execute([
                    $id,
                    $c['id'],
                    $number,
                    $kind,
                    $status,
                    $effective,
                    $date,
                    $terms['start'],
                    $terms['end'],
                    $terms['amount'],
                    $c['version'],
                    Evidence::documentBase($p,
                    (int)$c['id'])
                ]);
            }
            if (!$d || !isset(Importer::decodeExact($d['source_json'])['change_baseline'])) {
                $baseline = AddendumChanges::baseline($p,$c);
                $source = ($d ? Importer::decodeExact($d['source_json']) : ['entryMode'=>'current']);
                $source['change_baseline'] = $baseline;
                $p->prepare('UPDATE rental_documents SET source_json=CAST(? AS JSON) WHERE id=?')
                    ->execute([Importer::json($source),$id]);
            }
            $p->prepare('UPDATE rental_documents SET base_date=? WHERE id=?')->execute([
                $baseDate,
                $id
            ]);
            Addenda::saveTerms($p, $id, $terms['rows']);
            AddendumIndexation::saveSelection($p,$id,$selection);
            ExpiryContinuation::bind($p,$continuation,$id,'addendum');
            if ($partEdit !== null) {
                \App\BillingPartTerms::save($p, 'document', $id, PartTerms::storageRows($terms['part_rows']),
                    PartTerms::basis($u, (string)$in['command_key'], $d?(int)$d['version']+1:1, $partEdit,
                        $terms['replace_part_branch'] ?? false, $terms['part_rows']), $partEdit);
                \App\BillingPartTerms::finish($p, $partEdit);
            }
            if ($manual) {
                $saved = Service::get($p,'rental_documents',$id);
                $p->prepare('UPDATE rental_documents SET source_json=CAST(? AS JSON) WHERE id=?')
                    ->execute([Importer::json(ManualAddendum::source($saved,$review)),$id]);
                if ($status==='applied') {
                    Addenda::apply($p,$c,$saved,$action,$u,(string)$in['command_key']);
                    $p->prepare('UPDATE rental_documents SET applied=1 WHERE id=?')->execute([$id]);
                }
                Service::event($p,$u,$action,'Ручной ввод ДС №'.$number.' к договору '.$c['number'],(int)$c['id']);
                return ['id'=>$id,'message'=>$review ?: 'Условия договора обновлены вручную.'];
            }
            if ($status === 'legal')Addenda::reserve($p, $c, $id);
            if ($reviewWord) {
                $version=(int)Service::get($p,'rental_documents',$id)['version'];
                $reviewWord->save($p,$id,$version,$createdFiles);
            }
            Service::event($p, $u, $action, 'Сохранено ДС №'
            . $number
            . ' к договору '
            . $c['number'], (int)$c['id']);
            return [
                'id' => $id,
                'message' => $status === 'legal'?'ДС направлено юристу.':'Черновик ДС сохранён.'
            ];
        }
        if (!$d)throw new RuntimeException('Документ не найден.', 404);
        $status = $d['status'];
        $next = $status;
        $return = null;
        $reason = null;
        switch ($action) {
            case 'document.submit':Service::roles([
                'manager'
            ]);
            if (!in_array($status, [
                'draft',
                'returned'
            ], true) || ($status === 'returned' && $d['return_to'] !== 'manager'))throw new RuntimeException('ДС не готово к согласованию.');
            Addenda::reserve($p, $c, $id);
            $next = 'legal';
            break;
            case 'document.legal':Service::roles([
                'lawyer'
            ]);
            if (!($status === 'legal' || ($status === 'returned' && $d['return_to'] === 'lawyer')))throw new RuntimeException('ДС не у юриста.');
            foreach (Occupancy::documentTerms($p,$id) as $t)if (Occupancy::physical($t))Service::available($p, [
                (int)$t['object_id']
            ], $t['start_date'], $t['end_date'], (int)$c['id']);
            $file=Evidence::findLatest($p,'document',$id,'lawyer-file',(int)$d['version']);
            if ($file===null) throw new RuntimeException('Сначала загрузите или сформируйте редакцию ДС для согласования.',422);
            if (array_key_exists('approval_file_id',$in) && $in['approval_file_id']!==$file['id']) {
                throw new RuntimeException('Редакция ДС изменилась. Откройте проверку заново и скачайте сохранённый файл.',409);
            }
            $sig = Evidence::documentSignature($p, $d, $file['id']);
            $p->prepare("INSERT INTO rental_approvals(entity_type,entity_id,role,baseline_hash,file_id,actor_id) VALUES('document',?,'lawyer',?,?,?) ON DUPLICATE KEY UPDATE baseline_hash=VALUES(baseline_hash),file_id=VALUES(file_id),actor_id=VALUES(actor_id)")->execute([
                $id,
                $sig,
                $file['id'],
                $u['id']
            ]);
            $next = ManagerPacketReview::request($in)?'returned':'accounting';
            $return = $next==='returned'?ManagerPacketReview::TARGET:null;
            break;
            case 'document.manager-review':
            case 'document.manager-return':
            Access::document($id,2);
            $reason=ManagerPacketReview::verify($p,$u,'document',$d,$action,$in);
            $next=$reason===null?'accounting':'returned';
            $return=$reason===null?null:'lawyer';
            break;
            case 'document.return':Service::roles($status === 'accounting'?[
                'accountant'
            ]:[
                'lawyer'
            ]);
            if (!in_array($status, [
                'legal',
                'accounting'
            ], true))throw new RuntimeException('ДС не на согласовании.');
            $reason = trim($in['reason'] ?? '');
            if (!$reason)throw new RuntimeException('Укажите причину.');
            $next = 'returned';
            $return = $status === 'accounting'?'lawyer':'manager';
            $p->prepare("DELETE FROM rental_approvals WHERE entity_type='document' AND entity_id=?")->execute([
                $id
            ]);
            break;
            case 'document.forward':Service::roles([
                'lawyer'
            ]);
            if ($status !== 'returned' || $d['return_to'] !== 'lawyer')throw new RuntimeException('Замечания не назначены юристу.');
            $reason = trim($in['reason'] ?? $d['reason'] ?? '');
            if (!$reason)throw new RuntimeException('Укажите причину.');
            $next = 'returned';
            $return = 'manager';
            break;
            case 'document.packet':Service::roles([
                'accountant'
            ]);
            if (!in_array($status,['accounting','approved'],true))throw new RuntimeException('ДС не у бухгалтера.');
            foreach ([
                'counterparty_confirmed',
                'financial_confirmed',
                'document_confirmed'
            ] as $key)if (empty($in[$key]))throw new RuntimeException('Нужны три подтверждения.');
            $q = $p->prepare("SELECT * FROM rental_approvals WHERE entity_type='document' AND entity_id=? AND role='lawyer'");
            $q->execute([
                $id
            ]);
            $approval = $q->fetch();
            if (!$approval || $approval['baseline_hash'] !== Evidence::documentSignature($p, $d, $approval['file_id']))throw new RuntimeException('Юрист должен подтвердить актуальный файл ДС.');
            if ($status==='accounting') AddendumBilling::issue($p, $c, $d);
            $next = 'approved';
            break;
            case 'document.handed':
            Service::roles(PersonalDocumentHandoff::forParty($p,(int)$c['party_id'])?['manager']:['manager','accountant']);
            if ($status !== 'approved' || empty($in['confirmed']))throw new RuntimeException('Подтвердите личную передачу согласованного ДС.');
            $next = 'sent';
            break;
            case 'document.sign':Service::roles([
                'manager'
            ]);
            if ($status !== 'sent' || empty($in['both_signed']))throw new RuntimeException('Нужен файл ДС с подписями обеих сторон.');
            $signedFile = Evidence::latest($p, 'document', $id, 'signed-addendum', (int)$d['version']);
            Evidence::signedDocumentParts($p, $d, $signedFile);
            $next = 'signed';
            if ($d['effective_date'] <= date('Y-m-d')) {
                if ($d['kind'] === 'termination')$p->prepare("UPDATE contracts SET status='reconciling',finish_date=?,finish_reason=?,version=version+1 WHERE id=?")->execute([
                    $d['effective_date'],
                    'Подписанное соглашение о завершении',
                    $c['id']
                ]);
                else Addenda::apply($p, $c, $d, 'document.sign', $u, (string)$in['command_key']);
                $p->prepare('UPDATE rental_documents SET applied=1 WHERE id=?')->execute([
                    $id
                ]);
            }
            break;
            case 'document.apply':Service::roles([
                'accountant'
            ]);
            if ($status !== 'signed' || $d['effective_date']>date('Y-m-d'))throw new RuntimeException('Подписанные условия ещё не вступили в силу.');
            if (\App\BillingPartTerms::state($p, 'document', $id)!==null || \App\BillingParts::terms($p, 'document', $id)) {
                $signedFile = Evidence::latest($p, 'document', $id, 'signed-addendum', (int)$d['version']-1);
                Evidence::signedDocumentParts($p, $d, $signedFile);
            }
            if ($d['kind'] === 'termination')$p->prepare("UPDATE contracts SET status='reconciling',finish_date=?,finish_reason=?,version=version+1 WHERE id=?")->execute([
                $d['effective_date'],
                'Подписанное соглашение о завершении',
                $c['id']
            ]);
            else Addenda::apply($p, $c, $d, 'document.apply', $u, (string)$in['command_key']);
            $p->prepare('UPDATE rental_documents SET applied=1 WHERE id=?')->execute([
                $id
            ]);
            $next = 'signed';
            break;
            case 'document.cancel':Service::roles([
                'manager',
                'director'
            ]);
            if ($d['applied'])throw new RuntimeException('Применённое ДС нельзя аннулировать.');
            $reason = trim($in['reason'] ?? '');
            if (!$reason)throw new RuntimeException('Укажите причину.');
            $next = 'cancelled';
            $p->prepare("UPDATE reservations SET status='cancelled',version=version+1 WHERE document_id=? AND status='active'")->execute([
                $id
            ]);
            break;
            default:throw new RuntimeException('Неизвестное действие с ДС.');
        }
        $p->prepare('UPDATE rental_documents SET status=?,return_to=?,reason=?,version=version+1 WHERE id=?')->execute([
            $next,
            $return,
            $reason,
            $id
        ]);
        $transitionLabel=match(true) {
            $return===ManagerPacketReview::TARGET=>'Передано менеджеру на проверку',
            $action==='document.manager-review'=>'Менеджер проверил условия и передал комплект бухгалтеру',
            $action==='document.manager-return'=>'Менеджер вернул комплект юристу',
            default=>Controller::status($next),
        };
        Service::event($p, $u, $action, 'ДС №'
        . $d['number']
        . ': '
        . $transitionLabel.($reason?' · '.$reason:''), (int)$c['id']);
        return [
            'id' => $id,
            'message' => 'Допсоглашение сохранено.'
        ];
    }
}
