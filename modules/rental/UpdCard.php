<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{DB,Http,View};
use Modules\Integrations\YakovlevTestProgress;
use RuntimeException;

final class UpdCard
{
    public const ROUTE='/rental/upd';
    private const FORM='upd-confirm';
    private const DRAFT_ACTION='Подготовить УПД за месяц';
    private const REVIEW_DRAFT_ACTION='Подготовить УПД по счетам без расхождений';
    private const ERROR_NOTICE='rental_upd_error';
    private const DIADOC_NOTICE='rental_upd_diadoc_result';
    private const FILTERS=['all'=>'Все','review'=>'Нет расхождений','figures'=>'Расхождения','excluded'=>'Исключены'];

    public static function page(): string
    {
        $post=($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST';
        RegularInvoice::requireAccess($post ? 2 : 1);
        if ($post) {
            Http::checkCsrf();
            $input=$_POST;
            unset($input['_csrf']);
            $month=UpdRegister::month($input['month'] ?? null);
            $filter=self::filter($input['flag'] ?? null);
            if (($input['action'] ?? null)===UpdOnecRefresh::ACTION) {
                if (($_SERVER['HTTP_ACCEPT'] ?? '')===YakovlevTestProgress::CONTENT_TYPE) {
                    session_write_close();
                    YakovlevTestProgress::stream(static function(YakovlevTestProgress $progress) use($month,$input): array {
                        UpdOnecRefresh::run($month,$input['command_key'] ?? null,$progress);
                        return ['Данные 1С обновлены. Сверка завершена.',false];
                    });
                }
                try {
                    UpdOnecRefresh::run($month,$input['command_key'] ?? null);
                } catch (RuntimeException $error) {
                    if ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) throw $error;
                    $_SESSION[self::ERROR_NOTICE]=$error->getMessage();
                }
                Http::redirect(self::route($month,filter:$filter));
            }
            if (in_array($input['action'] ?? null,UpdClosing::ACTIONS,true)) return self::closing($input,$month,$filter);
            $action=match ($input['action'] ?? null) {
                UpdAmountDecision::SAVE=>UpdAmountDecision::SAVE,
                UpdAmountDecision::REOPEN=>UpdAmountDecision::REOPEN,
                UpdPaymentPurpose::SAVE=>UpdPaymentPurpose::SAVE,
                default=>UpdRegister::SAVE,
            };
            $fetch=($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')==='ERP-Fetch';
            unset($input['flag'],$input['action']);
            try {
                Service::command($action,$input);
            } catch (RuntimeException $error) {
                if ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) throw $error;
                if ($fetch) {
                    http_response_code($error->getCode());
                    return RentalUI::alert($error->getMessage(),'','error');
                }
                $_SESSION[self::ERROR_NOTICE]=$error->getMessage();
            }
            if (!$fetch) Http::redirect(self::route($month,filter:$filter));
            header('X-Rental-Completion-URL: '.self::route($month,filter:$filter));
            if ($action!==UpdRegister::SAVE && ($_SERVER['HTTP_X_RENTAL_COMPLETION_FRAGMENT'] ?? '')==='1') {
                header('X-Rental-Completion-Fragment: 1');
                return self::listing($month,$filter,fragment:true);
            }
            return '';
        }
        $month=UpdRegister::month($_GET['month'] ?? date('Y-m'));
        $filter=self::filter($_GET['flag'] ?? null);
        $view=$_GET['view'] ?? null;
        if (in_array($view,['prepare','exchange','issue-status'],true)) {
            RegularInvoice::requireAccess(2);
            if (!UpdAmountDecision::canDecide()) throw new RuntimeException('Нет права сохранять черновики УПД.',403);
            if ($view==='issue-status') {
                header('Cache-Control: no-store');
                Http::json(self::closingStatus($month,$filter));
            }
            if ($view==='exchange') {
                header('Cache-Control: no-store');
                session_write_close();
                $db=DB::pdo();
                if (in_array(UpdClosingBatch::state($db,$month,UpdClosingBatch::current($db,$month)),['starting','running'],true)) {
                    Http::json(['message'=>'Выполняется массовый выпуск.'],409);
                }
                Http::json(['statuses'=>UpdExchangeStatus::check($db,$month,$_GET['parties'] ?? null)]);
            }
            return self::listing($month,$filter,prepare:true);
        }
        if ($view===UpdDocumentPreview::VIEW) {
            return UpdDocumentPreview::page(DB::pdo(),$month,(int)($_GET['id'] ?? 0),$filter);
        }
        return isset($_GET['id']) ? self::detail($month,(int)$_GET['id'],$filter,$view) : self::listing($month,$filter);
    }

    private static function closing(array $input,string $month,string $filter): string
    {
        $action=$input['action'];
        unset($input['action'],$input['flag']);
        $json=($_SERVER['HTTP_X_UPD_CLOSING'] ?? '')==='1';
        $reconcile=$action===UpdClosing::RECONCILE;
        $redirect=$reconcile ? self::route($month,(int)($input['id'] ?? 0),$filter)
            : self::route($month,filter:$filter).'&view=prepare';
        if (!$reconcile && UpdClosing::validDocumentDate($input['document_date'] ?? null)) {
            $redirect.='&document_date='.$input['document_date'];
        }
        if (in_array($action,UpdClosing::BACKGROUND,true)) ignore_user_abort(true);
        $execute=static function(?YakovlevTestProgress $progress=null) use($action,$input,$month): array {
            $result=Service::command($action,$input);
            if (isset($result['batch'])) UpdClosingBatch::launch($month,$result['batch']);
            elseif (in_array($action,UpdClosing::BACKGROUND,true)) $result['failed']=true;
            $result['processed']=isset($result['next']);
            if ($result['processed']) {
                $result=array_replace($result,UpdClosing::run($month,$result['next'],$result['operation'],$action===UpdClosing::ROLLBACK,
                    $progress,reconcile:$action===UpdClosing::RECONCILE));
            }
            return ['message'=>$result['message'],'processed'=>$result['processed'],'failed'=>!empty($result['failed'])];
        };
        if ($json && ($_SERVER['HTTP_ACCEPT'] ?? '')===YakovlevTestProgress::CONTENT_TYPE) {
            YakovlevTestProgress::stream(static function(YakovlevTestProgress $progress) use($execute): array {
                $result=$execute($progress);
                return [$result['message'],$result['failed'],['processed'=>$result['processed']]];
            });
        }
        try {
            $result=$execute();
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException || !in_array($error->getCode(),[409,422],true)) throw $error;
            if ($json) Http::json(['message'=>$error->getMessage()],$error->getCode());
            $_SESSION[self::ERROR_NOTICE]=$error->getMessage();
            Http::redirect($redirect);
        }
        if ($json) Http::json($result);
        if ($reconcile) $_SESSION[self::DIADOC_NOTICE]=['invoice'=>(int)$input['id'],'result'=>$result];
        Http::redirect($redirect);
    }

    private static function errorNotice(): string
    {
        $message=$_SESSION[self::ERROR_NOTICE] ?? null;
        unset($_SESSION[self::ERROR_NOTICE]);
        return is_string($message) ? RentalUI::alert($message,'','error') : '';
    }

    public static function route(string $month,int $id=0,string $filter='all',bool $amount=false,bool $purpose=false,bool $issue=false,
        string $schedule=''): string
    {
        return self::ROUTE.'?'.http_build_query(array_filter(['month'=>$month,'schedule'=>$schedule,'id'=>$id,'flag'=>$filter==='all' ? '' : $filter,
            'view'=>match (true) {$purpose=>'payment-purpose',$amount=>'amount',$issue=>'issue',default=>''}]));
    }

    private static function filter(mixed $value): string
    {
        if ($value==='matched') return 'review';
        return is_string($value) && isset(self::FILTERS[$value]) ? $value : 'all';
    }

    private static function listing(string $month,string $filter,bool $prepare=false,bool $fragment=false): string
    {
        $db=DB::pdo();
        $ready=[];
        $drafts=[];
        $release=[];
        $rows=[];
        $priorityIssues=[];
        $counts=array_fill_keys([...array_keys(self::FILTERS),'resolved','ready','prepared'],0);
        $totals=array_fill_keys(array_keys(self::FILTERS),['invoices'=>[],'upd'=>[]]);
        $matched=[];
        $rentAmounts=[];
        $onec=UpdOnecCheck::load($db,$month);
        $availability=UpdClosing::availability($month);
        $closingDate=$availability['date'];
        $canTrack=$prepare || UpdAmountDecision::canDecide();
        $journal=$canTrack ? UpdClosing::journal($db,$month) : [];
        $track=$canTrack && ($closingDate!==null || $journal);
        foreach (UpdRegister::invoices($db,$month,byParty:$prepare) as $invoice) {
            $archived=$onec[(int)$invoice['id']] ?? null;
            $basis=UpdEvidence::basis($db,$invoice,$month);
            $row=UpdRegister::row($db,$invoice,$month,$rentAmounts,$archived['party_type'] ?? null,$basis);
            $check=$archived ?? UpdOnecCheck::compare(
                UpdReconciliation::amounts($db,$invoice,$row,$month,$rentAmounts)['charge'],null,null);
            $rent=$row['kind']==='rent' || in_array($invoice['kind'],['Аренда','Первый период'],true);
            $canPrepare=isset($row['token']) && empty($row['draft'])
                && (!$rent || ($check['matched'] && !empty($check['all_linked']) && !empty($check['bank_confirmed'])));
            if ($charge=$basis['service_charge'] ?? null) $matched[$charge]=true;
            $status=$row['status']==='Готов к формированию' && !$canPrepare ? 'Нужна сверка' : $row['status'];
            $approved=$check['rent_supplement'] ?? null;
            $supplement=$approved || isset($check['supplement']);
            if ($approved && !isset($row['original']) && empty($row['draft'])) {
                $combined=UpdClosing::eligible($db,$invoice,$check,$month,$row);
                if (!isset($combined['reason'])) $status='Готов к формированию';
            }
            $bankPurposeIssue=$rent && !empty($check['payment_purpose_issue']);
            $group=match ($status) {
                'Готов к формированию'=>'ready',
                'Проект сохранён','Имеется УПД 1С'=>'prepared',
                'Исключён'=>!empty($row['person_no_upd']) && $check['matched'] ? 'review' : 'excluded',
                default=>$check['matched'] && !$bankPurposeIssue ? 'review' : 'figures',
            };
            $purposeMismatch=$group==='figures' && $bankPurposeIssue;
            $moneyMismatch=$group==='figures' && $check['mismatch'];
            $amountDecision=$moneyMismatch ? UpdAmountDecision::current($db,$invoice,$month,$check) : [];
            $paymentIssue=$moneyMismatch ? UpdAmountDecision::paymentIssue($check) : null;
            $paymentDecision=$moneyMismatch ? UpdAmountDecision::current($db,$invoice,$month,$check,payment:true) : [];
            if (($paymentDecision['source'] ?? null)===UpdAmountDecision::SHORTFALL) $paymentDecision=[];
            $unlinked=$group==='figures' ? UpdAmountDecision::unlinkedBills($check) : [];
            $issueDecision=$group==='figures' && !$moneyMismatch
                ? UpdAmountDecision::basisDecision($db,$invoice,$month,UpdAmountDecision::basisToken($invoice,$row,$check)) : $paymentDecision;
            $skip=($issueDecision['source'] ?? null)==='skip';
            if ($skip || (!$purposeMismatch && (($amountDecision && $paymentIssue===null) || $issueDecision))) $group='resolved';
            $reviewed=in_array($group,['review','resolved','ready'],true);
            if ($prepare && $rent && (isset($journal[(int)$invoice['id']]) || ($status!=='Исключён'
                && ($filter!=='review' || $reviewed) && ($issueDecision['source'] ?? null)!=='skip'))) {
                $proof=isset($row['original'])
                    ? ['amount'=>$row['amount'],'reason'=>'Есть УПД в 1С. Сверьте его перед выпуском.']
                    : UpdReleaseBasis::forDecision($db,$invoice,$check,$amountDecision,$month,$paymentDecision);
                $release[]=['invoice'=>$invoice,'amount'=>$proof['amount'],'reason'=>$proof['reason'] ?? null,
                    'supplement_number'=>$proof['rent_supplement']['number'] ?? null,
                    'matched'=>$check['matched'],'amount_decision'=>(bool)$amountDecision,
                    'payment_choice'=>UpdAmountDecision::releaseChoice($paymentDecision)];
            }
            $counts['all']++;
            $counts[$group]++;
            if ($reviewed && $group!=='review') $counts['review']++;
            $visible=$filter==='all' || $filter===$group || ($filter==='review' && $reviewed);
            $bucket=$reviewed ? 'review' : $group;
            foreach (isset($totals[$bucket]) ? ['all',$bucket] : ['all'] as $key) {
                $totals[$key]['invoices'][(int)$invoice['id']]=$approved ? $check['billed'] : UpdEvidence::money($invoice['amount']);
                if (isset($row['original'])) $totals[$key]['upd'][$row['original']['record']['id']]=$row['amount'];
            }
            if ($canPrepare) {
                $ready[]=['invoice'=>$invoice,'token'=>$row['token'],'amount'=>$row['amount']];
            } elseif (!empty($row['draft'])) {
                $drafts[]=['invoice'=>$invoice,'amount'=>$row['amount']];
            }
            $statusLabel=match ($status) {
                'Нужна сверка'=>'На сверке',
                'Готов к формированию'=>'Готов к УПД',
                'Имеется УПД 1С'=>'Есть УПД 1С',
                'Проект сохранён'=>'Проект готов',
                default=>$status,
            };
            $multipleBills=($check['count'] ?? 0)>1;
            if ($group==='figures' && $rent && !$moneyMismatch) {
                $statusLabel=match (null) {
                    $check['calculated']=>'Нет расчёта ERP',
                    $check['billed']=>'Нет данных о счёте 1С',
                    $check['received']=>'Оплата не подтверждена',
                    default=>$statusLabel,
                };
            }
            $decision='<span class="registry-ui-status'.($group==='figures' ? ' registry-ui-error'
                : ($group==='prepared' ? ' registry-ui-success' : '')).'">'
                .View::e(match ($group) {
                    'resolved'=>$issueDecision ? UpdAmountDecision::PAYMENT_CHOICES[$issueDecision['source']] : 'Сумма принята',
                    'review'=>!empty($row['person_no_upd']) ? 'Суммы совпали' : 'На сверке · суммы совпали',
                    'figures'=>match (true) {
                        $supplement=>'Доплата по ДС · счета оплачены',
                        (bool)$unlinked=>'Счёт 1С без связи с ERP',
                        $purposeMismatch=>UpdPaymentPurpose::ISSUE,
                        $moneyMismatch && !$amountDecision && UpdAmountDecision::token($check)!==null
                            =>self::differenceLabel(bcsub($check['calculated'],$check['billed'],2),$multipleBills),
                        $moneyMismatch=>$paymentIssue ?? 'Расхождение',
                        default=>$statusLabel,
                    },
                    default=>$statusLabel,
                }).'</span>';
            if (!empty($row['person_no_upd'])) $decision.=self::note(UpdRegister::PERSON_NOTICE,error:true);
            elseif ($track) {
                $entry=$journal[(int)$invoice['id']] ?? null;
                $decision.='<div data-upd-registry-issue="'.(int)$invoice['id'].'"'
                    .' data-upd-issue-version="'.($entry ? self::closingVersion($entry) : '').'">'
                    .($entry ? self::closingRegistryEntry($entry) : '').'</div>';
            }
            foreach ($supplement ? [] : $unlinked as $missing) {
                $decision.=self::note('№ '.$missing['number'].' · '.self::moneyText($missing['amount']));
            }
            if ($group==='excluded' && $invoice['status']==='revoked') $decision.=self::note($row['question']);
            $action=in_array($group,['figures','resolved'],true)
                ? self::issueAction(self::route($month,(int)$invoice['id'],$filter,
                    amount:$moneyMismatch || (bool)$unlinked,purpose:$purposeMismatch && !$skip,issue:true),
                    $group==='resolved' ? 'Решение' : 'Разобрать') : '';
            $url=View::e(self::route($month,(int)$invoice['id'],$filter));
            $tenant='<strong class="registry-ui-primary">'.View::e($invoice['party_name']).'</strong>'
                .'<div class="registry-ui-reason"><a href="'.$url.'" data-rental-open="'.$url.'" aria-label="Открыть основание">Основание</a></div>';
            $invoiceReference='';
            $bill=null;
            foreach ($check['bills'] ?? [] as $candidate) {
                if ((int)$candidate['invoice_id']!==(int)$invoice['id']) continue;
                $bill=$candidate;
                break;
            }
            if ($bill!==null || trim((string)$invoice['number'])!=='') {
                $billUrl='/rental/invoice?id='.(int)$invoice['id'];
                $billLabel=$bill!==null ? '№ '.$bill['number'] : 'ERP № '.$invoice['number'];
                $invoiceReference='<div class="registry-ui-reason"><a href="'.$billUrl.'" data-rental-open="'.$billUrl.'">'
                    .View::e($billLabel).'</a></div>';
                if (isset($bill['amount'],$invoice['amount']) && bccomp($bill['amount'],$invoice['amount'],2)!==0) {
                    $invoiceReference.=self::note('Счёт целиком '.self::moneyText($invoice['amount']));
                }
            }
            if ($supplement) {
                foreach ($check['bills'] as $extra) {
                    if ($extra['invoice_id']===null) $invoiceReference.=self::note('№ '.$extra['number'].' · доплата');
                }
            }
            $invoiceCell=self::money($supplement ? $check['billed'] : ($bill['amount'] ?? null))
                .'<div class="registry-amount-reference-inline">'.$invoiceReference.'</div>';
            $calculated=self::money($check['calculated']).($approved ? self::note('С учётом доплаты по ДС')
                : ($supplement ? self::note('Основная аренда')
                : ($multipleBills ? self::note('За весь договор') : '')));
            $cells=[$tenant,View::e($invoice['contract_number']),$calculated,$invoiceCell,
                self::money($supplement ? $check['received'] : ($bill['paid_from_1c'] ?? null)),$invoiceReference,$decision,$action];
            $position=$counts['all'];
            $cells['_attrs']='data-upd-group="'.$group.'" data-upd-position="'.$position.'"'
                .($moneyMismatch?' data-upd-amount-issue':'').($visible?'':' hidden');
            if ($filter==='figures' && $moneyMismatch) $priorityIssues[]=$cells;
            else $rows[]=$cells;
        }
        foreach (RentalServices::monthRows($db,$month) as $service) {
            if (isset($matched[$service['charge_id'] ?? ''])) continue;
            try { $lease=Access::contract((int)$service['lease_id']); }
            catch (RuntimeException $error) {
                if ($error instanceof \PDOException || !in_array($error->getCode(),[403,404],true)) throw $error;
                continue;
            }
            $counts['all']++;
            $counts['figures']++;
            $serviceAction=$service['service_id']
                ? self::issueAction('/rental/service?'.http_build_query(['id'=>$service['service_id'],'period'=>$month]),'Разобрать') : '';
            $rows[]=[View::e($service['kind']),View::e($lease['number']),
                self::money($service['amount']),'—','—','','<strong class="registry-ui-error">Нет счёта</strong>',$serviceAction,
                '_attrs'=>'data-upd-group="figures" data-upd-position="'.$counts['all'].'"'
                    .(in_array($filter,['all','figures'],true)?'':' hidden')];
        }
        if ($prepare) return self::draftPreview($month,$filter,$counts['figures'],$ready,$drafts,$release,$journal,$availability);
        $table=Controller::table(['Арендатор','№ договора','Расчёт ERP','Выставлено в 1С',
            'Получено в 1С','Счёт 1С','Статус','Действия'],array_merge($priorityIssues,$rows),
            ['text','text','money','money','money','text','text','text'],inferRowLinks:false,
            profile:'rental-amount-comparison',horizontalScroll:true,showEmptyRow:$counts[$filter]===0);
        $draftAction='';
        $showDraftAction=self::showReleaseActions($filter,$counts['figures']);
        if ($counts['all']>0 && UpdAmountDecision::canDecide()) {
            $preview=self::route($month,filter:$filter).'&view=prepare';
            $draftAction='<div class="inline-actions" data-upd-prepare'
                .(self::showReleaseActions('all',$counts['figures'])?' data-upd-prepare-all':'')
                .' data-upd-prepare-label-all="'.View::e(self::DRAFT_ACTION).'"'
                .' data-upd-prepare-label-review="'.View::e(self::REVIEW_DRAFT_ACTION).'"'
                .($showDraftAction?'':' hidden').'><a class="btn btn-success-solid registry-ui-return-link" href="'.View::e($preview)
                .'" data-rental-open="'.View::e($preview).'">'
                .View::e($filter==='review' ? self::REVIEW_DRAFT_ACTION : self::DRAFT_ACTION).'</a></div>';
        }
        $schedule=InvoicePeriods::month($_GET['schedule'] ?? null);
        $toolbar='<div class="table-toolbar registry-ui-toolbar"><div class="registry-ui-toolbar-summary"'
            .($draftAction!=='' && $showDraftAction?' data-upd-toolbar-with-draft':'').'>'.$draftAction
            .self::totalsMarkup($totals,$filter).'<div class="toolbar-right">'
            .'<a class="btn btn-secondary registry-ui-return-link" href="'.View::e(DocumentSchedulePage::route($schedule ?: $month)).'">'
            .'Вернуться к графику</a></div></div></div>';
        $title='УПД · '.MonthlyRentReconciliationPage::monthLabel($month);
        $tabs=[];
        foreach (self::FILTERS as $key=>$label) {
            if ($key==='excluded' && $counts[$key]===0 && $filter!==$key) continue;
            $tabs[$key]=[$label,$counts[$key]];
        }
        $tracking=$track ? ' data-upd-issue-url="'.View::e(self::route($month,filter:$filter).'&view=issue-status').'"' : '';
        $refresh='';
        if (UpdAmountDecision::canDecide()) {
            $refresh='<form method="post" action="'.self::ROUTE.'" data-upd-refresh>';
            foreach (['_csrf'=>Http::csrf(),'action'=>UpdOnecRefresh::ACTION,'month'=>$month,'flag'=>$filter,
                'command_key'=>\Modules\Integrations\Support::uuid()] as $name=>$value) {
                $refresh.=PremisesActsCard::hidden($name,$value);
            }
            $refresh.='<button type="submit" class="btn btn-secondary">Обновить данные 1С</button></form>';
        }
        $body=View::heading($title,'Сверка за месяц начисления',actions:$refresh).self::errorNotice()
            .Controller::tabs($tabs,$filter,context:array_filter(['month'=>$month,'schedule'=>$schedule]))
            .'<section class="table-card registry-ui-card registry-ui-card--full-width registry-ui-scroll" data-upd-list'.$tracking.'>'
            .$toolbar.$table.'</section>'
            .($refresh!=='' ? YakovlevTestProgress::dialog('upd-refresh-progress') : '')
            .'<script defer src="/design/system/registry-interactions.js"></script>';
        return $fragment ? View::workspaceFragment($body) : View::page($title,$body,DocumentSchedulePage::MENU_KEY);
    }

    private static function totalsMarkup(array $totals,string $filter): string
    {
        $body='';
        foreach ($totals as $key=>['invoices'=>$invoices,'upd'=>$upd]) {
            $body.='<div class="registry-ui-toolbar-summary" data-upd-totals="'.$key.'"'.($key===$filter?'':' hidden').'>'
                .'<span>Счетов <b>'.count($invoices).'</b></span>'
                .'<span title="Полные суммы счетов ERP">Сумма счетов <b>'.self::totalMoney($invoices).'</b></span>'
                .'<span title="Подтверждённые УПД в 1С">Выставлено УПД <b>'.count($upd).'</b></span>'
                .'<span>Сумма УПД <b>'.self::totalMoney($upd).'</b></span></div>';
        }
        return $body;
    }

    private static function totalMoney(array $amounts): string
    {
        if (in_array(null,$amounts,true)) return '—';
        return self::money(array_reduce($amounts,static fn(string $sum,string $amount): string=>bcadd($sum,$amount,2),'0.00'));
    }

    private static function draftPreview(string $month,string $filter,int $issues,array $ready,array $drafts,array $release,array $journal,array $availability): string
    {
        $showBatch=self::showReleaseActions($filter,$issues);
        if ($availability['date']!==null || $journal) return self::closingPreview($month,$filter,$release,$journal,$availability,$showBatch);
        $actions='';
        if ($issues>0 && $filter!=='review') {
            $body=RentalUI::alert('В списке снова есть открытые расхождения.','','warning');
        } else {
            $limit=UpdRegister::MAX_DRAFTS;
            $checked=count($ready)<=$limit;
            $documents=[];
            foreach ($release as $record) $documents[(int)$record['invoice']['id']]=$record;
            foreach ($ready as $record) {
                $id=(int)$record['invoice']['id'];
                $documents[$id]=$record+['project'=>'Готов к сохранению']+($documents[$id] ?? []);
            }
            foreach ($drafts as $record) {
                $id=(int)$record['invoice']['id'];
                $documents[$id]=$record+['project'=>'Черновик ERP']+($documents[$id] ?? []);
            }
            $rows=[];
            foreach ($documents as $id=>$record) {
                $invoice=$record['invoice'];
                $number=View::e($invoice['number']);
                if (isset($record['supplement_number'])) {
                    $number.=self::note('№ '.$record['supplement_number'].' · доплата по ДС');
                }
                if (isset($record['token'])) {
                    $number='<label class="registry-ui-checkbox"><input type="checkbox" name="choices['.$id.']" value="'
                        .View::e($record['token']).'"'.($checked?' checked':'').'> '.$number.'</label>';
                }
                $reason=$record['reason'] ?? null;
                $paymentChoice=$record['payment_choice'] ?? null;
                $decision=$paymentChoice!==null || ($record['amount_decision'] ?? false);
                $status=View::e($reason ?? $record['project'] ?? ($paymentChoice!==null
                    ? UpdAmountDecision::PAYMENT_CHOICES[$paymentChoice]
                    : ($decision ? 'Сумма 1С принята, оплата подтверждена' : 'Строки счёта и оплата подтверждены')));
                if ($reason!==null || $decision) {
                    $destination=self::route($month,$id,$filter,amount:$decision,purpose:$reason===UpdPaymentPurpose::ISSUE,issue:true);
                    $status.='<div class="registry-ui-reason">'.self::issueAction($destination,$reason===null && $decision ? 'Решение' : 'Разобрать').'</div>';
                }
                $rows[]=[$number,View::e($invoice['party_name']),self::money($record['amount']),$status];
            }
            $queue=$rows
                ? '<div class="registry-ui-review-terms">'.Controller::table(['Счёт','Арендатор','Сумма УПД','Статус'],$rows,
                    ['text','flex','money','text'],inferRowLinks:false,profile:'rental-upd-drafts').'</div>'
                : '<p class="registry-ui-modal-help">Пока нет проектов для сохранения.</p>';
            if ($ready) {
                $form='<form id="'.self::FORM.'" method="post" action="'.self::ROUTE.'" data-upd-draft-limit="'.$limit.'">';
                foreach (['_csrf'=>Http::csrf(),'month'=>$month,'flag'=>$filter,'confirmed'=>'1',
                    'command_key'=>bin2hex(random_bytes(16))] as $name=>$value) {
                    $form.=PremisesActsCard::hidden($name,$value);
                }
                $help=$checked ? 'Снимите отметку со счетов, которые хотите отложить.' : 'Выберите до '.$limit.' счетов.';
                $queue=$form.'<p class="registry-ui-modal-help">'.$help.'</p>'.$queue.'</form>';
                $actions='<button class="btn btn-success-solid" type="submit" form="'.self::FORM.'" data-upd-draft-save'
                    .($checked?'':' disabled').'>Сохранить в черновики</button>';
            }
            $body='';
            if ($release) {
                $confirmed=count(array_filter($release,static fn(array $record): bool=>$record['reason']===null));
                $body='<p class="registry-ui-modal-help">Подтверждено '.$confirmed.' из '.count($release).'.</p>';
                $body.='<p class="registry-ui-modal-text" id="upd-closing-batch-note">'
                    .View::e(UpdClosing::availabilityText($availability)).'</p>';
                $actions.=self::closingForm($month,$filter,UpdClosing::TRIAL,'Создать пробный УПД',disabled:true);
                if ($showBatch) $actions.=self::closingForm($month,$filter,UpdClosing::BATCH,self::batchLabel($filter),disabled:true);
            }
            $body.=$queue;
        }
        return RentalUI::reviewModal(self::DRAFT_ACTION,self::errorNotice().$body,$actions,DocumentSchedulePage::MENU_KEY,
            closeLabel:$actions ? 'Отмена' : 'Закрыть',returnUrl:self::route($month,filter:$filter));
    }

    private static function batchLabel(string $filter,bool $pending=false): string
    {
        if ($pending) return 'Продолжить выпуск';
        return $filter==='review' ? 'Выпустить УПД по счетам без расхождений' : 'Выпустить все готовые УПД';
    }

    private static function showReleaseActions(string $filter,int $issues): bool
    {
        return $filter==='review' || ($filter==='all' && $issues===0);
    }

    private static function closingPreview(string $month,string $filter,array $release,array $journal,array $availability,bool $showBatch): string
    {
        $date=$availability['date'];
        if ($date!==null && UpdClosing::validDocumentDate($_GET['document_date'] ?? null)) {
            $date=$_GET['document_date'];
        }
        $trialAvailable=$date!==null;
        $pending=false;
        foreach ($journal as $entry) {
            if ($entry['mode']==='trial' && $entry['state']!=='rolled_back') $trialAvailable=false;
            if (UpdClosing::issuePending($entry,'batch')) $pending=true;
        }
        $rows=[];
        $hasReady=false;
        foreach ($release as $item) {
            $invoice=$item['invoice'];
            $id=(int)$invoice['id'];
            $entry=$journal[$id] ?? null;
            $state=$entry['state'] ?? null;
            $number=View::e($invoice['number']);
            $extraNumber=$entry['basis']['rent_supplement']['number'] ?? $item['supplement_number'] ?? null;
            if ($extraNumber) $number.=self::note('№ '.$extraNumber.' · доплата по ДС');
            $eligible=$item['reason']===null && (!$entry || $state==='rolled_back');
            $hasReady=$hasReady || $eligible;
            $party='<div data-upd-issue-party>'.self::closingParty($invoice,$eligible && $date!==null).'</div>';
            $approved=$item['amount_decision'] || $item['payment_choice']!==null;
            $resetStatus=$state==='rolled_back' ? self::rollbackStatus($item['reason'],$item['matched']) : null;
            $status=View::e($item['reason'] ?? ($item['payment_choice']!==null ? UpdAmountDecision::PAYMENT_CHOICES[$item['payment_choice']]
                : ($item['amount_decision'] ? 'Сумма 1С принята' : 'Готов к выпуску')));
            $cell=$entry ? self::closingEntry($month,$filter,$entry,$date!==null,$resetStatus)
                : ($eligible ? '<span class="registry-ui-success">'.$status.'</span>' : $status);
            if (!$entry && ($item['reason']!==null || $approved)) {
                $url=self::route($month,$id,$filter,amount:$approved && $item['reason']===null,
                    purpose:$item['reason']===UpdPaymentPurpose::ISSUE,issue:true);
                $cell.='<div class="registry-ui-reason">'.self::issueAction($url,$item['reason']===null ? 'Решение' : 'Разобрать').'</div>';
            }
            $cell='<div data-upd-issue-id="'.$id.'" data-upd-issue-version="'.($entry ? self::closingVersion($entry,$resetStatus) : '').'"'
                .' data-upd-issue-unavailable="'.($eligible ? '0' : '1').'">'.$cell.'</div>';
            $sample=$item['reason']===null && $date!==null ? ' data-upd-sample-id="'.$id.'"' : '';
            $exchange='<span class="registry-ui-status" data-upd-exchange-party="'.(int)$invoice['party_id'].'"'.$sample.'>Не проверен</span>';
            $rows[]=[$party,$number,self::money($state==='rolled_back' ? $item['amount']
                : ($entry['basis']['amount'] ?? $item['amount'])),$exchange,$cell];
        }
        $batchReady=$date!==null && ($pending || $hasReady);
        $sampleRows=UpdClosing::sampleRows($journal);
        $samplePending=(bool)array_filter($sampleRows,static fn(array $row):bool=>UpdClosing::issuePending($row,'sample'));
        $actions=self::closingForm($month,$filter,UpdClosing::TRIAL,'Пробный выпуск по одному счёту',disabled:true,documentDate:$date)
            .self::closingForm($month,$filter,UpdClosing::SAMPLE,$samplePending ? 'Продолжить пробу на 5 контрагентов' : 'Пробный выпуск на 5 контрагентов',
                disabled:!$samplePending,documentDate:$date,resume:$samplePending)
            .self::closingForm($month,$filter,UpdClosing::SAMPLE_ROLLBACK,'Откатить пробные УПД',disabled:$date===null,hidden:!$sampleRows);
        if ($showBatch) {
            $actions.=self::closingForm($month,$filter,UpdClosing::BATCH,self::batchLabel($filter,$pending),
                disabled:!$batchReady,documentDate:$date,resume:$pending)
                .self::closingForm($month,$filter,UpdClosing::BATCH,'Выпустить выбранные УПД',
                    disabled:true,hidden:true,documentDate:$date,selected:true);
        }
        $body=self::errorNotice();
        $body.=$date===null
            ? '<p class="registry-ui-modal-help" id="upd-closing-batch-note" role="status">'.View::e(UpdClosing::availabilityText($availability)).'</p>'
            : '<div class="form-grid-4"><label class="field"><span class="field-label">Дата УПД</span>'
                .'<input class="field-input" type="date" aria-label="Дата УПД" value="'.View::e($date).'" data-upd-date-picker required></label></div>';
        $url=self::route($month,filter:$filter).'&view=';
        $body.='<div data-upd-exchange-url="'.View::e($url.'exchange').'" data-upd-exchange-batch="'.UpdExchangeStatus::BATCH_SIZE.'"'
            .' data-upd-issue-url="'.View::e($url.'issue-status').'" data-upd-sample-size="'.UpdClosing::SAMPLE_SIZE.'"'
            .' data-upd-selection-limit="'.UpdRegister::MAX_DRAFTS.'" data-upd-trial-available="'.(int)$trialAvailable.'">'
            .'<div data-upd-batch-error hidden>'.RentalUI::alert('',tone:'error').'</div>'
            .Controller::table(['Контрагент','Счёт','Сумма УПД','Обмен в Диадоке','Статус выпуска'],$rows,
                ['flex','code','money','text','long'],inferRowLinks:false,profile:'rental-upd-closing',horizontalScroll:true)
            .'</div>';
        $body.=YakovlevTestProgress::dialog('upd-closing-progress');
        $queue='<div data-upd-queue-footer hidden>'.RentalUI::alert('Выпуск УПД',
            'Окно и страницу можно закрыть. ERP продолжит работу.',filled:true).'</div>';
        $visible=array_column(array_column($release,'invoice'),null,'id');
        $rollback=UpdClosing::batchRollbackSelection(array_intersect_key($journal,$visible));
        $rollbackAction=self::closingForm($month,$filter,UpdClosing::BATCH_ROLLBACK,'Откатить массовый выпуск',
            disabled:$date===null,hidden:!$rollback['items'],rollbackSelection:$rollback);
        return RentalUI::reviewModal('Выпуск УПД за месяц',$body,'<div class="inline-actions">'.$actions.'</div>',DocumentSchedulePage::MENU_KEY,
            returnUrl:self::route($month,filter:$filter),fullWidth:true,leadingActions:$rollbackAction.$queue);
    }

    private static function closingParty(array $invoice,bool $selectable): string
    {
        $party=View::e($invoice['party_name']);
        if (!$selectable) return $party;
        return '<label class="registry-ui-checkbox"><input type="checkbox" data-upd-choice value="'.(int)$invoice['id'].'"'
            .' aria-label="'.View::e('Выбрать '.$invoice['party_name'].' по счёту '.$invoice['number']).'">'
            .'<span>'.$party.'</span></label>';
    }

    private static function rollbackStatus(?string $reason,bool $matched): string
    {
        return $reason ?? ($matched ? 'На сверке · суммы совпали' : 'Готов к выпуску');
    }

    private static function closingEntry(string $month,string $filter,array $entry,bool $canOperate,?string $resetStatus=null): string
    {
        $state=$entry['state'];
        $cell=$resetStatus===null ? self::closingLabel($entry)
            : '<span class="registry-ui-status">'.View::e($resetStatus).'</span>';
        if ($state==='saved' && !UpdClosing::sent($entry)) $cell.='<div class="registry-ui-reason"><a href="https://diadoc.kontur.ru/'
            .\Modules\Integrations\YakovlevDiadocApi::SELLER_BOX.'/Folder/Drafts" target="_blank" rel="noopener">Открыть черновики</a></div>';
        if ($canOperate && in_array($state,['error','running','queued'],true) && empty($entry['rollback_started'])) {
            $cell.=self::closingForm($month,$filter,UpdClosing::RETRY,'Проверить и продолжить',$entry);
        }
        if ($canOperate && $entry['mode']==='trial' && $state!=='rolled_back' && !UpdClosing::sent($entry)) {
            $cell.=self::closingForm($month,$filter,UpdClosing::ROLLBACK,'Откатить пробный',$entry);
        }
        return $cell;
    }

    private static function closingLabel(array $entry): string
    {
        $state=$entry['state'];
        $stage=$state==='running' && !empty($entry['rollback_started'])
            ? 'Откат УПД · '.$entry['stage'] : $entry['stage'];
        $document=isset($entry['number']) ? 'УПД № '.InvoiceDocument::number($entry['number'])
            .(isset($entry['date']) ? ' от '.Documents::dateText($entry['date']) : '') : 'УПД';
        $status=match ($state) {
            'saved'=>match ($entry['edo']['status'] ?? null) {
                'signed'=>'Подписан контрагентом · '.$document,
                'sent'=>'Отправлен в Диадоке · '.$document,
                'draft'=>'Черновик в Диадоке · '.$document,
                default=>'Сохранён как черновик · '.$document,
            },
            'onec_only'=>$document.' создан в 1С',
            'queued'=>'В очереди',
            'running'=>'Выполняется · '.($stage==='preflight' ? 'Проверка перед выпуском' : $stage),
            'error'=>($entry['stage']==='preflight' ? 'Проверка перед выпуском' : $entry['stage']).'. '.$entry['error'],
            'rolled_back'=>$entry['stage'],
        };
        $class=match ($state) {
            'saved','onec_only'=>' registry-ui-success',
            'queued','running'=>' registry-ui-info',
            'error'=>' registry-ui-error',
            default=>'',
        };
        return '<span class="registry-ui-status'.$class.'">'.View::e($status).'</span>'
            .($state==='onec_only' ? self::note('В ЭДО не отправлено. '.($entry['edo_reason'] ?? ''),error:true) : '');
    }

    private static function closingRegistryEntry(array $entry): string
    {
        return $entry['state']==='rolled_back' ? '' : self::closingLabel($entry);
    }

    private static function closingVersion(array $entry,?string $resetStatus=null): string
    {
        $visible=array_intersect_key($entry,array_flip(
            ['mode','state','stage','date','number','error','operation','edo','edo_reason','rollback_started']));
        if ($resetStatus!==null) $visible['reset_status']=$resetStatus;
        return hash('sha256',Importer::json($visible));
    }

    private static function closingStatus(string $month,string $filter): array
    {
        $db=DB::pdo();
        $date=UpdClosing::date($month);
        $batch=UpdClosingBatch::current($db,$month);
        $state=UpdClosingBatch::state($db,$month,$batch);
        $invoices=array_column(UpdRegister::invoices($db,$month),null,'id');
        $journal=array_intersect_key(UpdClosing::journal($db,$month),$invoices);
        $rows=[];
        $total=$processed=$errors=0;
        $pending=false;
        $trialAvailable=$date!==null;
        $sampleRows=UpdClosing::sampleRows($journal);
        $samplePending=false;
        $checks=null;
        foreach ($journal as $id=>$entry) {
            $pending=$pending || UpdClosing::issuePending($entry,'batch');
            $samplePending=$samplePending || UpdClosing::issuePending($entry,'sample');
            if ($entry['mode']==='trial' && $entry['state']!=='rolled_back') $trialAvailable=false;
            $resetStatus=null;
            $selectable=false;
            if ($entry['state']==='rolled_back') {
                $checks ??= UpdOnecCheck::load($db,$month);
                $check=$checks[$id] ?? [];
                $proof=UpdClosing::eligible($db,$invoices[$id],$check,$month);
                $resetStatus=self::rollbackStatus($proof['reason'] ?? null,$check['matched'] ?? false);
                $selectable=$date!==null && !isset($proof['reason']);
            }
            $rows[$id]=['version'=>self::closingVersion($entry,$resetStatus),'html'=>self::closingEntry($month,$filter,$entry,$date!==null,$resetStatus),
                'registry'=>self::closingRegistryEntry($entry),'selectable'=>$selectable];
            if ($entry['state']==='rolled_back') $rows[$id]['party']=self::closingParty($invoices[$id],$selectable);
            if (($batch['items'][$id] ?? null)!==($entry['operation'] ?? '')) continue;
            $total++;
            if (!UpdClosing::jobPending($entry,$batch)) {
                $processed++;
                if ($entry['state']==='error') $errors++;
            }
        }
        $rollback=UpdClosing::batchRollbackSelection($journal);
        return ['rows'=>$rows,'batch'=>$state===null ? null : ['state'=>$state,'total'=>$total,'processed'=>$processed,
            'errors'=>$errors,'notice'=>$batch['notice'] ?? null,'kind'=>$batch['kind'] ?? 'batch'],
            'pending'=>$pending,'releaseAvailable'=>$date!==null,'trialAvailable'=>$trialAvailable,
            'batchRollback'=>['count'=>count($rollback['items']),'token'=>$rollback['token']],
            'sample'=>['ready'=>$date!==null,'started'=>(bool)$sampleRows,'pending'=>$samplePending]];
    }

    private static function closingForm(string $month,string $filter,string $action,string $label,?array $entry=null,
        bool $disabled=false,bool $hidden=false,?string $documentDate=null,bool $resume=false,bool $selected=false,
        ?array $rollbackSelection=null): string
    {
        $id=$action===UpdClosing::TRIAL ? ' id="upd-closing-trial"' : '';
        $prompt=match ($action) {
            UpdClosing::TRIAL=>'Создать один УПД в 1С? При действующем обмене ERP сохранит черновик в Диадоке.',
            UpdClosing::BATCH=>$selected ? 'Выпустить УПД только по отмеченным счетам?'
                : ($filter==='review' ? 'Запустить выпуск по счетам без расхождений за выбранный месяц?'
                    : 'Запустить выпуск по всем готовым счетам за выбранный месяц?'),
            UpdClosing::SAMPLE=>'Создать по одному УПД в 1С для пяти компаний? При действующем обмене ERP сохранит черновики в Диадоке.',
            UpdClosing::SAMPLE_ROLLBACK=>'Удалить черновики Диадока и документы 1С, созданные пробным выпуском на пять компаний?',
            UpdClosing::BATCH_ROLLBACK=>'Откатить массовый выпуск за выбранный месяц? ERP удалит черновики Диадока и связанные документы 1С. Исходные счета и оплата сохранятся.',
            UpdClosing::ROLLBACK=>'Удалить черновик Диадока и созданные пробным выпуском документы 1С?',
            default=>null,
        };
        $message=$prompt;
        if ($documentDate!==null) {
            $message.=$resume ? ' Очередь продолжится с сохранёнными датами.'
                : ' Дата УПД · '.Documents::dateText($documentDate).'.';
        }
        if ($rollbackSelection!==null) $message.=' Счетов к обработке: '.count($rollbackSelection['items']).'.';
        $confirmation=$prompt===null ? '' : ' data-confirm="'.View::e($message).'" data-confirm-title="'.View::e($label)
            .'" data-confirm-label="'.View::e($label).'"'.(in_array($action,[UpdClosing::ROLLBACK,UpdClosing::SAMPLE_ROLLBACK,UpdClosing::BATCH_ROLLBACK],true) ? '' : ' data-confirm-tone="success"');
        $form='<form'.$id.' method="post" action="'.self::ROUTE.'"'
            .($action!==UpdClosing::RECONCILE ? ' data-upd-closing-action="'.View::e($action).'"' : '')
            .' class="inline-actions"'.(in_array($entry['mode'] ?? null,['batch','sample'],true) ? ' data-upd-batch-row' : '')
            .($hidden ? ' hidden' : '').$confirmation;
        if ($action===UpdClosing::BATCH) $form.=' data-upd-batch-start="'.View::e(self::batchLabel($filter))
            .'" data-upd-batch-resume="'.View::e(self::batchLabel($filter,true)).'"';
        if ($selected) $form.=' data-upd-selected-batch';
        if ($rollbackSelection!==null) $form.=' data-upd-rollback-prompt="'.View::e($prompt).'"';
        if ($documentDate!==null) $form.=' data-upd-date-prompt="'.View::e($prompt).'" data-upd-resume="'.($resume ? '1' : '0').'"';
        $form.='>';
        $fields=['_csrf'=>Http::csrf(),'month'=>$month,'flag'=>$filter,'action'=>$action,'confirmed'=>'1','command_key'=>bin2hex(random_bytes(16))];
        if ($entry) $fields+=['id'=>(string)$entry['invoice_id'],'operation'=>$entry['operation']];
        if ($action===UpdClosing::TRIAL) $fields['id']='';
        if ($selected) $fields['selected_ids']='';
        if ($rollbackSelection!==null) $fields['rollback_token']=$rollbackSelection['token'] ?? '';
        if ($documentDate!==null) $fields['document_date']=$documentDate;
        foreach ($fields as $field=>$value) $form.=PremisesActsCard::hidden($field,$value);
        $buttonClass=match ($action) {
            UpdClosing::TRIAL,UpdClosing::SAMPLE,UpdClosing::BATCH=>'btn-success-solid',
            UpdClosing::BATCH_ROLLBACK=>'btn-danger',
            default=>'btn-secondary',
        };
        $description=$disabled && $action===UpdClosing::BATCH ? ' aria-describedby="upd-closing-batch-note"' : '';
        return $form.'<button class="btn '.$buttonClass.'" type="submit"'.($disabled ? ' disabled' : '').$description.'>'
            .View::e($label).'</button></form>';
    }

    private static function issueAction(string $url,string $label): string
    {
        $url=View::e($url);
        return '<a class="btn btn-secondary" href="'.$url.'" data-rental-open="'.$url.'">'.View::e($label).'</a>';
    }

    private static function detail(string $month,int $id,string $filter,mixed $view): string
    {
        $db=DB::pdo();
        $invoice=UpdRegister::invoices($db,$month,$id)[0] ?? throw new RuntimeException('Счёт недоступен за выбранный месяц.',404);
        $rentAmounts=[];
        $archived=UpdOnecCheck::load($db,$month)[$id] ?? null;
        $row=UpdRegister::row($db,$invoice,$month,$rentAmounts,$archived['party_type'] ?? null);
        $review=UpdReconciliation::amounts($db,$invoice,$row,$month,$rentAmounts);
        $check=$archived ?? UpdOnecCheck::compare($review['charge'],null,null);
        if (isset($check['rent_supplement']) && !isset($row['original']) && empty($row['draft'])) {
            $combined=UpdClosing::eligible($db,$invoice,$check,$month,$row);
            $row['amount']=$combined['amount'];
            $row['question']=$combined['reason'] ?? null;
            $row['status']=isset($combined['reason']) ? 'Нужна сверка' : 'Готов к выпуску';
            $row['reference']=$check['rent_supplement']['agreement'];
        }
        if ($view==='amount') return self::amountDetail($db,$invoice,$row,$check,$month,$filter);
        if ($view==='payment-purpose') return self::paymentPurposeModal($db,$invoice,$check,$row,$month,$filter);
        $basisToken=UpdAmountDecision::basisToken($invoice,$row,$check);
        [$decisionBody,$actions,$hasDecision]=self::basisDecisionForm($db,$invoice,$month,$filter,$basisToken,compact:$view==='issue');
        if ($view==='issue') {
            $help=self::basisIssueHelp($invoice,$check,$row);
            if ($help==='' && !$hasDecision) {
                if ($check['mismatch']) return self::amountDetail($db,$invoice,$row,$check,$month,$filter);
                $help=self::decisionHelp('Счёт № '.$invoice['number'].' · '.($row['question'] ?? $row['status']),
                    'Подробности можно сверить по ссылке «Основание» в строке счёта.');
            }
            if ($actions!=='' && !$hasDecision) $help.='<p class="registry-ui-modal-text">'
                .'Если УПД не нужен, нажмите «Не выставлять УПД». Кнопка «Выставить УПД» сохранит решение. '
                .'Сам выпуск станет доступен после проверки счёта и оплаты.</p>';
            return RentalUI::reviewModal('Расхождение по УПД',$help.$decisionBody,$actions,DocumentSchedulePage::MENU_KEY,
                closeLabel:$actions!=='' && !$hasDecision ? 'Отмена' : 'Закрыть',
                returnUrl:self::route($month,filter:$filter),wide:false);
        }
        $source=$row['original']['record'] ?? [];
        $contract=RentalUI::pairs([['Арендатор',$invoice['party_name']],['Месяц начислений',MonthlyRentReconciliationPage::monthLabel($month)]])
            .'<div class="demo-row">'.self::contract($invoice).self::service($row,$month).'</div>';
        $body=self::errorNotice();
        if (($_SESSION[self::DIADOC_NOTICE]['invoice'] ?? null)===$id) {
            $notice=$_SESSION[self::DIADOC_NOTICE]['result'];
            unset($_SESSION[self::DIADOC_NOTICE]);
            $body.=RentalUI::alert($notice['message'],tone:$notice['failed'] ? 'error' : 'success');
        }
        $body.=RentalUI::reviewSection('Договор',$contract);
        $sums=[['Расчёт ERP',self::moneyText($check['calculated'])],
            ['Выставлено в 1С',self::moneyText($check['billed'])],
            ['Получено в 1С',self::moneyText($check['received'])],
            ['Всего по счёту ERP',Controller::money($invoice['amount'])],['Учтено по счёту ERP',Controller::money($invoice['paid'])]];
        if (isset($check['rent_supplement'])) {
            $add=$check['rent_supplement'];
            $sums=[...array_slice($sums,0,3),['Основная аренда',self::moneyText($add['base_amount'])],
                ['Доплата с '.Documents::dateText($add['from']).' по '.Documents::dateText($add['through']),self::moneyText($add['amount'])]];
        }
        $fields=[['Сумма УПД',$row['amount']===null ? '—' : Controller::money($row['amount'])],
            ['Основание',$row['reference'] ?? '—'],['Дата УПД',Documents::dateText($row['date'] ?? substr($source['record_date'] ?? '',0,10))]];
        if (isset($row['question']) && empty($row['person_no_upd']) && $row['question']!=='Нужны оригинал счёта и подтверждённые строки начислений.') {
            $fields[]=['Что проверить',$row['question']];
        }
        if (!isset($check['rent_supplement']) && $review['invoice_month'] !== null) $sums[]=['Строки счёта за месяц',Controller::money($review['invoice_month'])];
        if ($review['note'] !== null && $review['note']!==($row['question'] ?? null)) $sums[]=['Сверка расчёта',$review['note']];
        if (isset($row['payment_question'])) {
            $sums[]=['По распределениям',Controller::money($row['allocated_paid'])];
            if ($row['payment_question']!==($row['question'] ?? null)) $sums[]=['Сверка оплаты',$row['payment_question']];
        }
        if (isset($row['date_rule'])) $fields[]=['Правило даты',$row['date_rule']];
        if (isset($row['calendar'])) $fields[]=['Рабочий календарь',$row['calendar']];
        if (isset($row['payment'])) {
            $sums[]=['Поступление № '.$row['payment']['payment_id'],$row['payment']['reference']];
            $sums[]=['Проведение по выписке',self::timestamp($row['payment']['posted_at'])];
        }
        if (isset($row['before'])) $fields[]=['Учётное время УПД','Ранее '.self::timestamp($row['before']).'. Точное время не назначено.'];
        if (isset($row['balance'])) {
            $fields[]=['Зачтено в проекте',Controller::money($row['credit']['amount'] ?? '0.00')];
            $fields[]=['Остаток после зачёта',Controller::money($row['balance'])];
        }
        if (isset($row['credit'])) {
            $fields[]=['Аванс № '.$row['credit']['payment_id'],$row['credit']['reference']];
            if ($row['credit']['already_booked'] ?? false) $fields[]=['Распределение','Уже учтено по этому счёту'];
        }
        if ($source) {
            $fields[]=['Номер УПД 1С',$source['number']];
            $fields[]=['Оригинал в сохранённом источнике',$source['collection'].' / '.$source['source_key']];
            $fields[]=['Контрольная сумма снимка',$source['snapshot_sha']];
            if ($row['local_draft_exists']) $fields[]=['История','По тому же основанию ранее сохранён локальный проект.'];
        }
        if (isset($row['created_at'])) $fields[]=['Проект сохранён',self::timestamp($row['created_at'])];
        $body.=RentalUI::reviewSection('Сверка сумм',RentalUI::pairs($sums)
            .'<div class="demo-row">'.RentalUI::button('Счёт № '.$invoice['number'],'/rental/invoice?id='.$id).'</div>');
        $breakdown=($check['count'] ?? 0)>1 && UpdAmountDecision::token($check)!==null
            ? UpdInvoiceDifference::breakdown($db,(int)$invoice['contract_id'],$month,$check) : [];
        $body.=self::contractBills($check,$breakdown);
        $body.=self::paymentPurpose($db,$invoice,$check,$row,$month,$filter);
        $body.=RentalUI::reviewSection('Данные УПД',RentalUI::pairs($fields),!empty($row['person_no_upd'])
            ? UpdRegister::PERSON_NOTICE : $row['status']);
        if (UpdAmountDecision::canDecide()) {
            $entry=UpdClosing::entry($db,$month,$id);
            if (UpdClosing::canReconcile($entry)) {
                $body.=RentalUI::reviewSection('Диадок',self::closingLabel($entry)
                    .'<div class="demo-row">'.self::closingForm($month,$filter,UpdClosing::RECONCILE,
                        'Сверить статус Диадока',$entry).'</div>');
            }
        }
        $lines=[];
        foreach ($row['lines'] ?? $row['original']['lines'] ?? [] as $line) $lines[]=[
            View::e($line['description']),self::money($line['net'] ?? null),self::money($line['tax'] ?? null),
            self::money($line['gross'] ?? $line['amount'] ?? null),
        ];
        if ($lines) $body.=RentalUI::reviewSection('Строки УПД','<div class="registry-ui-review-terms">'
            .Controller::table(['Строка','Без НДС','НДС','Сумма'],$lines,['flex','money','money','money']).'</div>');
        return RentalUI::reviewModal('Основание УПД',$body.$decisionBody,$actions,DocumentSchedulePage::MENU_KEY,
            closeLabel:$hasDecision ? 'Закрыть' : ($actions==='' ? 'К списку за месяц' : ''),
            returnUrl:self::route($month,filter:$filter));
    }

    private static function basisDecisionForm(\PDO $db,array $invoice,string $month,string $filter,?string $token,bool $compact): array
    {
        $decision=UpdAmountDecision::basisDecision($db,$invoice,$month,$token);
        $body='';
        $actions='';
        if ($decision) {
            $choice=UpdAmountDecision::PAYMENT_CHOICES[$decision['source']];
            $body=$compact ? self::decisionHelp('Решение сохранено. '.$choice.'.')
                : RentalUI::reviewSection(($decision['actor_role'] ?? null)==='admin' ? 'Решение администратора' : 'Решение бухгалтера',
                    RentalUI::pairs([['По УПД',$choice],['Сохранено',self::timestamp($decision['created_at'])]]));
            if (UpdAmountDecision::canDecide()) {
                $body.=self::reopenForm($invoice,$month,$filter,'basis',$decision);
                $actions=self::reopenButton();
            }
        } elseif ($token!==null && UpdAmountDecision::canDecide()) {
            $body.='<form id="upd-basis-decision" method="post" action="'.self::ROUTE.'" hidden>';
            foreach (['_csrf'=>Http::csrf(),'action'=>UpdAmountDecision::SAVE,'month'=>$month,'flag'=>$filter,'id'=>$invoice['id'],
                'context'=>'basis','token'=>$token,'command_key'=>bin2hex(random_bytes(16))] as $name=>$value)
                $body.=PremisesActsCard::hidden($name,(string)$value);
            $body.='</form>';
            $actions=self::issueDecisionButtons('upd-basis-decision');
        }
        return [$body,$actions,(bool)$decision];
    }

    private static function paymentPurposeModal(\PDO $db,array $invoice,array $check,array $row,string $month,string $filter): string
    {
        $pending=array_values(array_filter(UpdPaymentPurpose::read($db,$invoice,$check),
            static fn(array $conflict): bool => empty($conflict['confirmed'])));
        $close='Закрыть';
        $action='';
        $body=self::decisionHelp('Сверка назначения платежа больше не требуется.');
        if ($pending) {
            $canDecide=UpdAmountDecision::canDecide() && UpdPaymentPurpose::eligible($invoice,$check,$row);
            $actionable=array_values(array_filter($pending,static fn(array $item): bool => !empty($item['token'])));
            $conflict=$actionable[0] ?? $pending[0];
            $assigned='№ '.$invoice['number'];
            $mentioned='№ '.implode(', № ',$conflict['mentioned']);
            $listed=count($conflict['mentioned'])===1 ? 'указан счёт ' : 'указаны счета ';
            $other=count($conflict['mentioned'])===1 ? 'за счёт '.$mentioned : 'за другой счёт';
            $problem='В назначении платежа на '.self::moneyText($conflict['amount']).' '.$listed.$mentioned
                .'. В 1С деньги зачли на счёт '.$assigned.'.';
            $help=[];
            $bodyForm='';
            if ($canDecide && !empty($conflict['token'])) {
                $help[]='Если деньги за счёт '.$assigned.', нажмите «Подтвердить привязку».';
                $bodyForm=self::paymentPurposeForm($invoice,$conflict,$month,$filter,'confirm','upd-confirm-purpose').'</form>';
                $action='<button class="btn btn-success-solid" type="submit" form="upd-confirm-purpose">Подтвердить привязку</button>';
                $close='Отмена';
            }
            $help[]='Если деньги '.$other.', исправьте распределение платежа в 1С. Затем нажмите «Обновить данные 1С» в реестре УПД.';
            if (empty($conflict['token'])) {
                $help=['Проверьте распределение этого платежа по счетам в 1С. После исправления нажмите «Обновить данные 1С» в реестре УПД.'];
            }
            $body=self::decisionHelp($problem,...$help).$bodyForm;
            if (count($pending)>1) $body.=self::decisionHelp('По этому счёту есть ещё платежи для сверки.');
        }
        return RentalUI::reviewModal('Сверка назначения платежа',$body,$action,DocumentSchedulePage::MENU_KEY,
            closeLabel:$close,returnUrl:self::route($month,filter:$filter),wide:false);
    }

    private static function paymentPurpose(\PDO $db,array $invoice,array $check,array $row,string $month,string $filter): string
    {
        if (!in_array($invoice['kind'],['Аренда','Первый период'],true) || empty($check['bills'])) return '';
        $body='';
        $pending=false;
        $canReopen=UpdAmountDecision::canDecide() && UpdPaymentPurpose::eligible($invoice,$check,$row);
        foreach (UpdPaymentPurpose::read($db,$invoice,$check) as $conflict) {
            if (empty($conflict['confirmed'])) {
                $pending=true;
                continue;
            }
            $pairs=[['Платёж № '.$conflict['number'].' от '.Documents::dateText($conflict['date']),self::moneyText($conflict['amount'])],
                ['Привязка подтверждена','Счёт № '.$invoice['number']]];
            if (!empty($conflict['explanation'])) $pairs[]=['Пояснение',$conflict['explanation']];
            $body.=RentalUI::pairs($pairs);
            if ($canReopen && !empty($conflict['token'])) {
                $body.=self::paymentPurposeForm($invoice,$conflict,$month,$filter,'reopen')
                    .'<div class="demo-row"><button class="btn btn-secondary" type="submit">Снять подтверждение</button></div></form>';
            }
        }
        if ($pending) $body.=self::issueAction(self::route($month,(int)$invoice['id'],$filter,purpose:true),'Сверить назначение платежа');
        return $body==='' ? '' : RentalUI::reviewSection('Сверка назначения платежа',$body);
    }

    private static function paymentPurposeForm(array $invoice,array $conflict,string $month,string $filter,string $choice,string $id=''): string
    {
        $form='<form method="post" action="'.self::ROUTE.'"'.($id!=='' ? ' id="'.$id.'" hidden' : '').'>';
        foreach (['_csrf'=>Http::csrf(),'action'=>UpdPaymentPurpose::SAVE,'month'=>$month,'flag'=>$filter,
            'id'=>$invoice['id'],'token'=>$conflict['token'],'revision'=>$conflict['revision'] ?? '',
            'choice'=>$choice,'command_key'=>bin2hex(random_bytes(16))] as $name=>$value) {
            $form.=PremisesActsCard::hidden($name,(string)$value);
        }
        return $form;
    }

    private static function decisionHelp(string $problem,string ...$steps): string
    {
        $html='<p class="registry-ui-modal-text"><strong>'.View::e($problem).'</strong></p>';
        if ($steps) {
            $html.='<ul class="registry-ui-modal-text">';
            foreach ($steps as $step) $html.='<li>'.View::e($step).'</li>';
            $html.='</ul>';
        }
        return $html;
    }

    private static function basisIssueHelp(array $invoice,array $check,array $row): string
    {
        if (!in_array($row['status'],['Нужна сверка','Готов к формированию'],true)
            || !empty($row['person_no_upd']) || !empty($check['payment_purpose_issue'])
            || !in_array($invoice['kind'],['Аренда','Первый период'],true)) return '';
        $number='Счёт № '.$invoice['number'];
        $refresh='Затем нажмите «Обновить данные 1С» в реестре УПД.';
        return match (true) {
            $check['calculated']===null => self::decisionHelp('По этому договору нет расчёта ERP за выбранный месяц.',
                'Проверьте срок действия договора и начисления за месяц в ERP.'),
            $check['billed']===null => self::decisionHelp($number.' есть в ERP. В загруженных данных 1С связанного счёта нет.',
                'Проверьте счёт в 1С, контрагента, договор и месяц начислений. '.$refresh),
            $check['received']===null || ($check['matched'] && empty($check['bank_confirmed'])) =>
                self::decisionHelp('По счёту № '.$invoice['number'].' оплата по выписке 1С не подтверждена.',
                    'Проверьте, проведён ли платёж и на какой счёт он отнесён в 1С. '.$refresh),
            default => '',
        };
    }

    private static function contractBills(array $check,array $breakdown=[]): string
    {
        if (($check['count'] ?? 0)<2) return '';
        $bills=[];
        $periods='';
        foreach ($check['bills'] as $bill) {
            $label=View::e($bill['number']);
            if (empty($bill['invoice_id'])) {
                $label.=self::note(isset($check['supplement']) || isset($check['rent_supplement']) ? 'Доплата по ДС' : 'Нет связи с ERP');
            }
            $line=[$label,self::money($bill['amount']),self::money($bill['paid_from_1c'])];
            if ($breakdown) {
                $entry=$breakdown[(int)$bill['invoice_id']];
                $line=[View::e($bill['number']),self::money($entry['expected']),...array_slice($line,1),
                    self::differenceMoney($entry['difference'])];
                if ($entry['periods']) $periods.=self::differencePeriods($bill['number'],$entry['periods']);
            }
            $bills[]=$line;
        }
        $headings=$breakdown ? ['Счёт','Расчёт ERP','Выставлено в 1С','Получено в 1С','ERP − 1С']
            : ['Счёт','Выставлено за месяц','Получено за месяц'];
        return RentalUI::reviewSection('Счета по договору','<div class="registry-ui-review-terms">'
            .Controller::table($headings,$bills,['flex',...array_fill(0,count($headings)-1,'money')]).'</div>').$periods;
    }

    private static function differencePeriods(string $number,array $periods): string
    {
        $lines=[];
        foreach ($periods as $period) {
            $lines[]=[View::e(Documents::dateText($period['from']).' – '.Documents::dateText($period['to'])),
                self::money($period['erp']),self::money($period['onec']),self::differenceMoney($period['difference'])];
        }
        return RentalUI::reviewSection('Начисления по счёту № '.$number,'<div class="registry-ui-review-terms">'
            .Controller::table(['Период','Расчёт ERP','Выставлено в 1С','ERP − 1С'],$lines,['flex','money','money','money']).'</div>');
    }

    private static function differenceMoney(string $difference): string
    {
        if ($difference==='0.00') return self::money($difference);
        $sign=str_starts_with($difference,'-') ? '−' : '+';
        return '<strong class="registry-ui-error">'.$sign.self::money(ltrim($difference,'-')).'</strong>';
    }

    private static function differenceLabel(string $difference,bool $contract=false): string
    {
        $more=str_starts_with($difference,'-');
        $amount=self::moneyText(ltrim($difference,'-'));
        if ($contract) return '1С по договору '.($more ? '+' : '−').$amount;
        return ($more ? '1С больше на ' : '1С меньше на ').$amount;
    }

    private static function amendmentHelp(array $change): string
    {
        $periods=[];
        foreach ($change['periods'] as [$first,$last,$amount]) {
            $periods[]=Documents::dateText($first).' – '.Documents::dateText($last).' · '.self::moneyText($amount);
        }
        if (isset($change['reduction'])) {
            $credit=$change['reduction'];
            $periods[]='Место '.$credit['space'].' · уменьшение за оставшиеся дни по п. 2 ДС — '
                .self::moneyText($credit['credit']).', в том числе НДС '.self::moneyText($credit['vat']).'.';
            $periods[]='Счёт и оплата до перерасчёта — '.self::moneyText($credit['original']).'.';
        }
        if ($change['pending']) {
            $periods[]='В ERP нет подтверждения возврата по акту для '.implode(', ',$change['pending'])
                .(isset($change['reduction'])
                    ? '. Фактическая дата возврата не подтверждена. По ДС срок возврата денег — 15 рабочих дней с подписания акта.'
                    : '. До выбора суммы УПД сверьте дату возврата и перерасчёт по подписанному ДС.');
        }
        return self::decisionHelp('Расчёт по условиям до и после ДС № '.$change['number'],...$periods);
    }

    private static function unlinkedDetail(array $check,string $month,string $filter,array $unlinked): string
    {
        $supplement=isset($check['supplement']);
        $body=self::decisionHelp('По договору № '.$unlinked[array_key_first($unlinked)]['contract'].' выставлено в 1С '.self::moneyText($check['billed'])
            .', оплачено '.self::moneyText($check['received']).'.',
            $supplement
                ? 'Основная аренда — '.self::moneyText($check['calculated']).'. Доплата по дополнительному соглашению — '
                    .self::moneyText($check['supplement']).'. Оба счёта привязаны к договору. Для выпуска УПД нужно учесть доплату в начислениях ERP.'
                : 'Расчёт ERP — '.self::moneyText($check['calculated']).'. Сначала проверьте, все ли счета отражены в ERP и учтены ли дополнительные соглашения.');
        $body.=self::contractBills($check);
        foreach ($unlinked as $bill) {
            $body.='<p class="registry-ui-modal-text"><strong>'.View::e('№ '.$bill['number'].' от '.Documents::dateText($bill['issued']))
                .'</strong><br>'.View::e($bill['name']).'</p>';
            if (MonthlyRentReconciliationPage::available(\App\Auth::user() ?? [])) {
                $url=MonthlyRentReconciliationPage::ROUTE.'?'.http_build_query(['flag'=>'bills','first'=>$month,'last'=>$month,'q'=>$bill['number']]);
                $body.='<div class="demo-row">'.RentalUI::button('Сверить № '.$bill['number'],$url).'</div>';
            }
        }
        return RentalUI::reviewModal($supplement ? 'Аренда и доплата по договору' : 'Счёт 1С без связи с ERP',$body,'',DocumentSchedulePage::MENU_KEY,
            closeLabel:'Закрыть',returnUrl:self::route($month,filter:$filter),wide:true);
    }

    private static function amountDetail(\PDO $db,array $invoice,array $row,array $check,string $month,string $filter): string
    {
        $unlinked=UpdAmountDecision::unlinkedBills($check);
        if ($unlinked) {
            return self::unlinkedDetail($check,$month,$filter,$unlinked);
        }
        $amountToken=UpdAmountDecision::token($check);
        $amountDecision=UpdAmountDecision::current($db,$invoice,$month,$check);
        $paymentToken=UpdAmountDecision::paymentToken($check);
        $storedPaymentDecision=UpdAmountDecision::current($db,$invoice,$month,$check,payment:true);
        $paymentDecision=($storedPaymentDecision['source'] ?? null)===UpdAmountDecision::SHORTFALL ? [] : $storedPaymentDecision;
        $paymentIssue=UpdAmountDecision::paymentIssue($check);
        $shortfall=UpdAmountDecision::shortfall($check);
        $chooseAmount=$amountToken!==null && !$amountDecision;
        $choosePayment=!$chooseAmount && $paymentToken!==null && !$paymentDecision;
        $title=$chooseAmount || $paymentIssue===null ? 'Расхождение по УПД' : 'Решение по оплате';
        if (!$chooseAmount && !$choosePayment && ($amountDecision || $paymentDecision)) $title='Решение по УПД';
        $body=self::amountIssueHelp($check,$chooseAmount,$paymentDecision);
        if ($chooseAmount && ($change=UpdInvoiceDifference::amendment($db,(int)$invoice['contract_id'],$month,$check['calculated']))) {
            $body.=self::amendmentHelp($change);
        }
        if ($amountDecision) {
            $body.=self::decisionHelp('Принята сумма из '.UpdAmountDecision::SOURCES[$amountDecision['source']]
                .' — '.self::moneyText($amountDecision['amount']).'.');
        }
        if ($paymentDecision) {
            $result=UpdAmountDecision::PAYMENT_CHOICES[$paymentDecision['source']].'.';
            if (UpdAmountDecision::releaseChoice($paymentDecision)!==null) {
                $result='Сумма для выпуска '.self::moneyText($paymentDecision['amount'])
                    .'. Остаток по счёту '.self::moneyText($paymentDecision['shortfall']).'.';
            }
            $body.=self::decisionHelp($result);
            if (isset($paymentDecision['explanation'])) $body.='<p class="registry-ui-modal-text">'
                .View::e($paymentDecision['explanation']).'</p>';
        }
        $actions='';
        if (($chooseAmount || $choosePayment) && $invoice['status']==='active' && empty($row['draft']) && !isset($row['original']) && $row['status']!=='Исключён'
            && UpdAmountDecision::canDecide()) {
            $form='<form method="post" action="'.self::ROUTE.'" id="upd-amount-decision">';
            foreach (['_csrf'=>Http::csrf(),'action'=>UpdAmountDecision::SAVE,'month'=>$month,'flag'=>$filter,
                'id'=>$invoice['id'],'token'=>$chooseAmount ? $amountToken : $paymentToken,'command_key'=>bin2hex(random_bytes(16))] as $name=>$value)
                $form.=PremisesActsCard::hidden($name,(string)$value);
            if ($chooseAmount) {
                $options=['erp'=>'ERP · '.self::moneyText($check['calculated']),'onec'=>'1С · '.self::moneyText($check['billed'])];
                $form.='<fieldset aria-label="Какую сумму принять"><div class="radio-group">';
                foreach ($options as $source=>$label) {
                    $form.='<label class="radio-item"><input type="radio" name="source" value="'.$source.'" required>'
                        .'<span class="radio-mark"></span><span class="radio-label">'.View::e($label).'</span></label>';
                }
                $body.=$form.'</div></fieldset></form>';
                $actions='<button type="submit" class="btn btn-success-solid" form="upd-amount-decision" data-submit-requires-choice disabled>'
                    .'Принять сумму</button>';
            } elseif ($shortfall!==null) {
                $fullBasis=UpdReleaseBasis::inspect($db,$invoice,$check,$amountDecision,$month,UpdAmountDecision::BILLED_AMOUNT);
                $reason=$fullBasis['reason'] ?? (UpdClosing::hasReservedInvoice($db,$month,(int)$invoice['id'])
                    ? 'Этот счёт уже в журнале выпуска УПД.' : null);
                if ($reason!==null) {
                    $body.=self::decisionHelp($reason);
                } else {
                    $body.=$form.'</form>';
                    $actions='<button type="submit" class="btn btn-danger" form="upd-amount-decision" name="source" value="'
                        .UpdAmountDecision::BILLED_AMOUNT.'">Выпустить УПД на сумму счёта 1С</button>';
                    $help=['Красная кнопка выберет полную сумму счёта '.self::moneyText($fullBasis['amount']).'.'];
                    try {
                        $paidBasis=UpdReleaseBasis::onPayment($fullBasis,$fullBasis['received_amount']);
                        array_unshift($help,'Зелёная кнопка выберет сумму оплаты '.self::moneyText($paidBasis['amount']).'.');
                        $actions.='<button type="submit" class="btn btn-success-solid" form="upd-amount-decision" name="source" value="'
                            .UpdAmountDecision::PAID_AMOUNT.'">Выпустить УПД на сумму оплаты</button>';
                    } catch (\DomainException $error) {
                        $help[]=$error->getMessage();
                    }
                    $body.=self::decisionHelp('Выберите сумму УПД. Оплата и долг по счёту останутся прежними.',...$help)
                        .'<p class="registry-ui-modal-text">Сам выпуск запускается в окне «Подготовить УПД за месяц».</p>';
                }
            } else {
                $body.=$form.'</form>';
                $actions=self::issueDecisionButtons('upd-amount-decision');
            }
        }
        if (($amountDecision || $paymentDecision) && $invoice['status']==='active' && empty($row['draft'])
            && !isset($row['original']) && $row['status']!=='Исключён' && UpdAmountDecision::canDecide()) {
            $body.=self::reopenForm($invoice,$month,$filter,'amount',$amountDecision,$storedPaymentDecision);
            $actions=self::reopenButton().$actions;
        }
        if ($body==='') $body=self::decisionHelp('По этому счёту больше нет расхождения в суммах.');
        $closeLabel=$actions!=='' && ($chooseAmount || $choosePayment) ? 'Отмена' : 'Закрыть';
        return RentalUI::reviewModal($title,$body,$actions,DocumentSchedulePage::MENU_KEY,
            closeLabel:$closeLabel,returnUrl:self::route($month,filter:$filter),wide:false);
    }

    private static function amountIssueHelp(array $check,bool $chooseAmount,array $paymentDecision): string
    {
        $billed=self::moneyText($check['billed']);
        $received=self::moneyText($check['received']);
        $refresh='Затем нажмите «Обновить данные 1С» в реестре УПД.';
        if ($chooseAmount) {
            $difference=self::differenceLabel(bcsub($check['calculated'],$check['billed'],2));
            $context=($check['count'] ?? 0)>1 ? 'По договору ERP рассчитала ' : 'ERP рассчитала ';
            return self::decisionHelp($context.self::moneyText($check['calculated']).', в 1С выставлено '.$billed.'. '.$difference.'.',
                'Выберите верную сумму и нажмите «Принять сумму». Решение закроет разницу в сверке.',
                'Если счёт в 1С нужно исправить, внесите изменения в 1С. '.$refresh);
        }
        $paymentIssue=UpdAmountDecision::paymentIssue($check);
        if ($paymentDecision || $paymentIssue===null) return '';
        $context=($check['count'] ?? 0)>1 ? 'По договору в 1С выставлено ' : 'В 1С выставлено ';
        $problem=$context.$billed.', получено '.$received.'.';
        if ($paymentIssue==='Нет оплаты') {
            $issueHelp=UpdReleaseBasis::isUnpaidInvoice($check)
                ? '«Выставить УПД» разрешит подготовить документ по сверенному счёту без оплаты.'
                : 'Для выпуска без оплаты нужна подтверждённая связь с одним счётом 1С.';
            return self::decisionHelp($problem,'Если оплата уже поступила, проверьте её распределение в 1С. '.$refresh,
                'Если УПД по этому счёту не нужен, выберите «Не выставлять УПД». '.$issueHelp);
        }
        $shortfall=UpdAmountDecision::shortfall($check);
        if ($shortfall!==null) {
            return self::decisionHelp($problem.' Не хватает '.self::moneyText($shortfall).'.',
                'Если сумма оплаты в 1С указана неверно, исправьте распределение. '.$refresh);
        }
        if ($check['received']!==null && bccomp($check['received'],$check['billed'],2)>0) {
            $problem.=' Переплата '.self::moneyText(bcsub($check['received'],$check['billed'],2)).'.';
        }
        return self::decisionHelp($problem,'Проверьте, какие платежи отнесены на счёт в 1С. '.$refresh);
    }

    private static function issueDecisionButtons(string $form): string
    {
        $buttons='';
        foreach (['skip'=>'btn-danger','issue'=>'btn-success-solid'] as $value=>$style) {
            $buttons.='<button class="btn '.$style.'" type="submit" form="'.$form.'" name="source" value="'.$value.'">'
                .View::e(UpdAmountDecision::PAYMENT_CHOICES[$value]).'</button>';
        }
        return $buttons;
    }

    private static function reopenForm(array $invoice,string $month,string $filter,string $context,array ...$decisions): string
    {
        $form='<form id="upd-reopen" method="post" action="'.self::ROUTE.'">';
        foreach (['_csrf'=>Http::csrf(),'action'=>UpdAmountDecision::REOPEN,'month'=>$month,'flag'=>$filter,
            'id'=>$invoice['id'],'context'=>$context,'token'=>UpdAmountDecision::reopenToken(...$decisions),
            'command_key'=>bin2hex(random_bytes(16))] as $name=>$value) {
            $form.=PremisesActsCard::hidden($name,(string)$value);
        }
        return $form.'</form><p class="registry-ui-modal-help">Возврат отменит принятое решение. Вопрос можно будет разобрать заново.</p>';
    }

    private static function reopenButton(): string
    {
        return '<button class="btn btn-danger" type="submit" form="upd-reopen">Вернуть в расхождения</button>';
    }

    private static function timestamp(string $value): string
    {
        return (new \DateTimeImmutable($value))->format('d.m.Y H:i:s P');
    }

    private static function note(string $text,bool $error=false): string
    {
        $text=View::e($text);
        if ($error) $text='<span class="registry-ui-status registry-ui-error">'.$text.'</span>';
        return '<div class="registry-ui-reason">'.$text.'</div>';
    }

    private static function money(?string $amount): string
    {
        return View::e(self::moneyText($amount));
    }

    private static function moneyText(?string $amount): string
    {
        return $amount===null ? '—' : str_replace(' ',"\u{00A0}",Controller::money($amount));
    }

    private static function contract(array $invoice): string
    {
        return RentalUI::button('Договор № '.$invoice['contract_number'],'/rental/contract?id='.$invoice['contract_id']);
    }

    private static function service(array $row,string $month): string
    {
        $label=UpdRegister::TYPES[$row['kind']] ?? ($row['invoice']['kind'] ?: 'Уточнить вид');
        return !empty($row['agreement_id'])
            ? RentalUI::button($label,'/rental/service?'.http_build_query(['id'=>$row['agreement_id'],'period'=>$month]))
            : View::e($label);
    }
}
