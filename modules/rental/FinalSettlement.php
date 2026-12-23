<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit,Auth,PagePolicy};
use PDO;
use RuntimeException;

final class FinalSettlement
{
    public const TERMS='closing.terms';
    public const CONTINUATION='closing.archive-continuation';
    public const FINANCE='closing.financial-basis';
    public const APPROVE_FINANCE='reconcile.finance';
    public const OFFSET='recorded-offset';
    public const NO_DEBT='no-debt';
    public const AGREEMENT='closing.agreement';
    public const AGREEMENT_FILE='closing-agreement';
    public const DRAFT_FILE='closing-agreement-draft';
    public const REPLACE_DRAFT='closing.replace-agreement-draft';
    public const SUBMIT_AGREEMENT='closing.submit-agreement';
    public const REVIEW_AGREEMENT='closing.review-agreement';
    public const RETURN_AGREEMENT='closing.return-agreement';
    public const ACCOUNTANT_RETURN_AGREEMENT='closing.accountant-return-agreement';
    public const AGREEMENT_ACTIONS=[self::SUBMIT_AGREEMENT,self::REVIEW_AGREEMENT,self::RETURN_AGREEMENT,self::ACCOUNTANT_RETURN_AGREEMENT];
    public const ACTIONS=[self::TERMS,self::CONTINUATION,self::FINANCE,self::AGREEMENT,...self::AGREEMENT_ACTIONS];
    public const VARIABLES=['open'=>'Открытый расчёт','counted'=>'Сумма подтверждена','exempt'=>'Не применяется по подтверждённому основанию'];
    public const AGREEMENT_STATES=['signed'=>'Отдельное соглашение подписано','not_required'=>'Отдельное соглашение не требуется','unresolved'=>'Применимость требует решения'];
    private const NS='rental_closing_basis';

    public static function fact(PDO $db,string $namespace,string $key): array
    {
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? AND operative=1');
        $q->execute([$namespace,$key]);
        return Importer::decodeExact($q->fetchColumn() ?: '{}');
    }

    public static function read(PDO $db,int $id): array
    {
        return self::fact($db,self::NS,(string)$id);
    }

    public static function stage(array $contract): void
    {
        if (!FinalReview::ready($contract)) throw new RuntimeException('Договор не на финальной сверке.',409);
    }

    public static function scheduled(array $contract,?string $today=null): bool
    {
        return $contract['status']==='reconciling' && !empty($contract['finish_date'])
            && $contract['finish_date']>($today ?? date('Y-m-d'));
    }

    public static function agreementProgress(PDO $db,array $contract,?string $today=null): ?array
    {
        if ($contract['status']!=='reconciling' || empty($contract['finish_date'])) return null;
        $data=self::read($db,(int)$contract['id']);
        $agreement=$data['agreement']['state'] ?? 'unresolved';
        $review=$data['agreement_review'] ?? [];
        if (!self::scheduled($contract,$today)
            && ($agreement!=='unresolved' || !empty($contract['legal_review']) || !$data)) return null;
        if ($agreement==='unresolved' && ($review['state']??null)==='signing') {
            $position=TerminationAgreementEdo::position($db,$contract,$review);
            if ($position['state']==='signed_in_edo' && !empty($review['signed_attachment_id'])) {
                $file=self::files($db,(int)$contract['id'])[$review['signed_attachment_id']] ?? null;
                if ($file) {
                    $position=array_replace($position,['state'=>'signed_file_review','owner'=>'lawyer',
                        'stage'=>'Подписанный файл приложен · подтвердить соглашение','signed_file'=>$file]);
                }
            }
            return $position+['review'=>$review];
        }
        [$state,$stage,$owner]=match ($agreement) {
            'signed'=>['resolved','Соглашение подписано',null],
            'not_required'=>['resolved','Соглашение не требуется',null],
            default=>match ($review['state'] ?? '') {
                'legal'=>['legal','Проект на проверке','lawyer'],
                'returned'=>['returned','Проект возвращён на доработку','manager'],
                default=>['draft','Подготовить соглашение','manager'],
            },
        };
        return compact('state','stage','owner','review');
    }

    public static function canAttachEdoSigned(array $actor,?array $progress): bool
    {
        return in_array($actor['role'],['manager','admin'],true)
            && ($progress['state'] ?? '')==='signed_in_edo'
            && PagePolicy::level('rental.approvals',$actor)>=2;
    }

    public static function attachEdoSigned(PDO $db,array $actor,array $contract,string $fileId): void
    {
        $progress=self::agreementProgress($db,$contract);
        if (!self::canAttachEdoSigned($actor,$progress) || !Auth::can('rental.write')) {
            throw new RuntimeException('Загрузить файл может менеджер после подписания соглашения в Диадоке.',409);
        }
        $id=(int)$contract['id'];
        $file=self::files($db,$id)[$fileId] ?? null;
        if (!$file) throw new RuntimeException('Подписанный файл отсутствует в карточке.',422);
        Evidence::integrity($file);
        self::saveBasis($db,$actor,'closing.attach-edo-signed',$id,'agreement_review',
            self::read($db,$id),array_replace($progress['review'],['signed_attachment_id'=>$fileId]));
        $db->prepare('UPDATE contracts SET version=version+1 WHERE id=?')->execute([$id]);
    }

    public static function draftFile(PDO $db,array $contract): ?array
    {
        return Evidence::findLatest($db,'contract',(int)$contract['id'],self::DRAFT_FILE);
    }

    public static function draftUpload(PDO $db,array $contract,bool $replace=false): void
    {
        $allowed=$replace?['legal']:['draft','returned'];
        if (!in_array(self::agreementProgress($db,$contract)['state'] ?? '',$allowed,true)) {
            if ($replace) throw new RuntimeException('Юрист может заменить проект на этапе проверки.',409);
            throw new RuntimeException('Проект можно заменить на этапе подготовки или доработки.',409);
        }
    }

    public static function replaceDraft(PDO $db,array $actor,array $contract,string $fileId,string $sha): void
    {
        $id=(int)$contract['id'];
        $before=self::read($db,$id);
        $review=array_replace($before['agreement_review'],['file_id'=>$fileId,'sha256'=>$sha]);
        self::saveBasis($db,$actor,self::REPLACE_DRAFT,$id,'agreement_review',$before,$review);
        $db->prepare('UPDATE contracts SET version=version+1 WHERE id=?')->execute([$id]);
    }

    public static function agreementActionRole(string $action): string
    {
        return match($action) {
            self::SUBMIT_AGREEMENT=>'manager',
            self::ACCOUNTANT_RETURN_AGREEMENT=>'accountant',
            default=>'lawyer',
        };
    }

    public static function agreementActionAllowed(string $action,?array $progress): bool
    {
        return match($action) {
            self::SUBMIT_AGREEMENT=>in_array($progress['state'] ?? '',['draft','returned'],true),
            self::ACCOUNTANT_RETURN_AGREEMENT=>!empty($progress['accountant_return']),
            default=>($progress['state'] ?? '')==='legal',
        };
    }

    private static function reviewAgreement(PDO $db,array $actor,string $action,array $contract,array $input): array
    {
        $manager=$action===self::SUBMIT_AGREEMENT;
        Service::roles([self::agreementActionRole($action)]);
        $progress=self::agreementProgress($db,$contract);
        if (!self::agreementActionAllowed($action,$progress)) {
            throw new RuntimeException('Этап соглашения изменился. Откройте карточку заново.',409);
        }
        $file=self::draftFile($db,$contract);
        if (!$file || $file['id']!==($input['file_id'] ?? null)
            || (!$manager && !hash_equals((string)$progress['review']['sha256'],$file['sha256']))) {
            throw new RuntimeException('Откройте актуальный проект соглашения.',409);
        }
        Evidence::integrity($file);
        $comment=DirectoryDetails::text($input,'comment',1500);
        if (!$manager && $action!==self::REVIEW_AGREEMENT && $comment==='') {
            throw new RuntimeException('Укажите, что нужно исправить.',422);
        }
        $id=(int)$contract['id'];
        $before=self::read($db,$id);
        $value=['state'=>match($action) {
            self::SUBMIT_AGREEMENT=>'legal',self::REVIEW_AGREEMENT=>'signing',default=>'returned',
        },'file_id'=>$file['id'],'sha256'=>$file['sha256'],'comment'=>$comment];
        self::saveBasis($db,$actor,$action,$id,'agreement_review',$before,$value);
        $db->prepare('UPDATE contracts SET version=version+1 WHERE id=?')->execute([$id]);
        return ['id'=>$id,'message'=>match($action) {
            self::SUBMIT_AGREEMENT=>'Проект соглашения передан юристу.',
            self::REVIEW_AGREEMENT=>'Проект соглашения согласован. Следующий шаг указан в карточке.',
            default=>'Проект соглашения возвращён менеджеру.',
        }];
    }

    public static function timeline(array $input): array
    {
        $dates=[];
        foreach (['notice_date','notice_due','last_payable_day'] as $field) {
            $value=DirectoryDetails::text($input,$field,10);
            $dates[$field]=$value===''?null:Service::date($value);
        }
        if ($dates['notice_date'] && $dates['notice_date']>date('Y-m-d'))
            throw new RuntimeException('Фактическое уведомление не может быть датировано будущим.',422);
        return $dates+['notice_rule'=>DirectoryDetails::text($input,'notice_rule',600)];
    }

    public static function start(PDO $db,int $id,array $input): void
    {
        if (($input['closing_scope'] ?? '')==='1') self::store($db,$id,['timeline'=>self::timeline($input)]);
    }

    public static function files(PDO $db,int $id): array
    {
        $q=$db->prepare("SELECT * FROM rental_files WHERE entity_type='contract' AND entity_id=? AND kind=? ORDER BY upload_order DESC");
        $q->execute([$id,self::AGREEMENT_FILE]);
        return array_column($q->fetchAll(),null,'id');
    }

    public static function legalBasisFiles(PDO $db,int $id): array
    {
        $q=$db->prepare("SELECT f.* FROM rental_files f
            LEFT JOIN rental_documents d ON f.entity_type='document' AND f.entity_id=d.id
            WHERE (f.entity_type='contract' AND f.entity_id=? AND f.kind='signed-contract')
                OR (d.contract_id=? AND d.status IN ('signed','applied') AND f.kind='signed-addendum')
            ORDER BY f.upload_order DESC");
        $q->execute([$id,$id]);
        return array_column($q->fetchAll(),null,'id');
    }

    public static function invoices(PDO $db,int $id): array
    {
        $q=$db->prepare("SELECT id,number,amount,paid,period,kind,source_json FROM invoices WHERE contract_id=? AND status='active'
            AND COALESCE(kind,'')<>'Обеспечительный платёж' ORDER BY id");
        $q->execute([$id]);
        return array_column($q->fetchAll(),null,'id');
    }

    public static function balance(PDO $db,int $id,array $finance): array
    {
        if (!isset($finance['debt'],$finance['penalty'])) return ['question'=>'Подтвердите сумму долга и неустойки.'];
        $target=bcadd($finance['debt'],$finance['penalty'],2);
        $gross='0.00';
        $paid='0.00';
        $invoices=self::invoices($db,$id);
        foreach ($finance['invoice_ids'] as $invoiceId) {
            $invoice=$invoices[$invoiceId] ?? null;
            if (!$invoice || $invoice['amount']===null || $invoice['paid']===null
                || bccomp($invoice['paid'],'0',2)<0 || bccomp($invoice['paid'],$invoice['amount'],2)>0)
                return ['question'=>'Уточните сумму или учтённую оплату выбранного окончательного счёта.'];
            $gross=bcadd($gross,$invoice['amount'],2);
            $paid=bcadd($paid,$invoice['paid'],2);
        }
        if (bccomp($target,$gross,2)!==0)
            return ['question'=>'Свяжите окончательные счета на подтверждённую сумму долга и неустойки.'];
        $remaining=bcsub($target,$paid,2);
        return compact('target','paid','remaining');
    }

    public static function scoped(PDO $db,int $id): bool
    {
        return self::hasClosingBasis(self::read($db,$id));
    }

    private static function hasClosingBasis(array $data): bool
    {
        return isset($data['timeline']) || isset($data['finance']) || isset($data['agreement']);
    }

    public static function assertReview(PDO $db,array $contract,string $kind,?array $finance=null): void
    {
        $id=(int)$contract['id'];
        $data=self::read($db,$id);
        // A legacy in-flight review keeps its original rules until its closing basis is recorded.
        if (($kind==='finance'?!self::hasClosingBasis($data):!$data) && $finance===null) return;
        if ($kind==='legal') {
            $decision=$data['agreement'] ?? [];
            $mode=$decision['state'] ?? 'unresolved';
            if ($mode==='unresolved')
                throw new RuntimeException('Уточните, требуется ли отдельное итоговое соглашение, и зафиксируйте юридическое основание.',409);
            $files=$mode==='signed'?self::files($db,$id):self::legalBasisFiles($db,$id);
            $file=$files[$decision['id'] ?? ''] ?? null;
            if (!$file || !hash_equals($decision['sha256'],$file['sha256']))
                throw new RuntimeException('Подтвердите сохранённый подписанный файл для выбранного юридического основания.',409);
            Evidence::integrity($file);
            return;
        }
        $finance??=$data['finance'] ?? [];
        if (!empty($finance['no_debt'])) {
            if ($question=self::noDebtQuestion($db,$id,$finance))
                throw new RuntimeException($question,409);
            return;
        }
        if (isset($finance['offset'])) {
            if ($finance['offset']['remaining']!=='0.00') {
                throw new RuntimeException('После зачёта осталась задолженность. Закрыть расчёты можно при нулевом остатке.',409);
            }
            if (!isset(self::offsetTargets($db,$id)[$finance['offset']['target_id']])) {
                throw new RuntimeException('Проверьте связанный договор, по которому провели зачёт.',409);
            }
            return;
        }
        if (($finance['variable'] ?? 'open')==='open')
            throw new RuntimeException('Переменные расходы остаются открытыми. Подтвердите сумму или основание, по которому они не применяются.',409);
        $balance=self::balance($db,$id,$finance);
        if (isset($balance['question'])) throw new RuntimeException($balance['question'],409);
        if (bccomp($balance['remaining'],'0',2)>0)
            throw new RuntimeException('Окончательные счета ещё не погашены по учётным данным.',409);
        if ($question=self::omittedInvoiceQuestion($db,$id,$finance))
            throw new RuntimeException($question,409);
    }

    public static function noDebtQuestion(PDO $db,int $id,array $finance): ?string
    {
        if (($finance['variable'] ?? null)==='open') {
            return 'Переменные расходы ещё открыты. Завершите обычную финансовую сверку.';
        }
        if (($finance['variable'] ?? null)==='counted' && !isset($finance['variable_amount'])) {
            return 'Уточните сумму переменных расходов в итоговых расчётах.';
        }
        if (isset($finance['offset'])) return 'По договору указан зачёт. Проверьте его в итоговых расчётах.';
        if ($question=self::omittedInvoiceQuestion($db,$id,[])) return $question;
        if ($finance) {
            $balance=self::balance($db,$id,$finance);
            if (isset($balance['question'])) return $balance['question'];
            if ($balance['remaining']!=='0.00') return 'По итоговым расчётам осталась задолженность.';
        }
        return VariableExpenseReport::closingQuestion($db,$id);
    }

    public static function noDebtInput(PDO $db,int $id,array $input): array
    {
        if (($input['confirmed'] ?? null)!=='1')
            throw new RuntimeException('Подтвердите нулевой остаток по договору.',422);
        $finance=self::read($db,$id)['finance'] ?? [];
        if (!$finance) $finance=['debt'=>'0.00','penalty'=>'0.00','invoice_ids'=>[]];
        return array_replace($finance,['no_debt'=>true]);
    }

    public static function omittedInvoiceQuestion(PDO $db,int $id,array $finance): ?string
    {
        $selected=array_fill_keys($finance['invoice_ids'] ?? [],true);
        foreach (self::invoices($db,$id) as $invoice) {
            if (isset($selected[$invoice['id']])) continue;
            $source=Importer::decodeExact($invoice['source_json']);
            $identified=!empty($source['regular_invoice']) || !empty($source['manual_regular_invoice'])
                || !empty($source['separate_initial_invoice']);
            $remaining=InvoiceFacts::remaining($invoice);
            if ($remaining===null || ($remaining!=='0.00' && !$identified))
                return 'Сверьте исходные суммы и применимость счёта № '.$invoice['number'].' к финальному расчёту.';
            if (bccomp($remaining,'0.00',2)>0)
                return 'По действующему счёту № '.$invoice['number'].' остаётся непогашенная сумма по учёту. Проверьте его в итоговых расчётах.';
        }
        return null;
    }

    public static function execute(PDO $db,array $actor,string $action,array $input): array
    {
        if (in_array($action,self::AGREEMENT_ACTIONS,true)) {
            $id=(int)($input['id'] ?? 0);
            Access::contract($id,2);
            $contract=Service::get($db,'contracts',$id);
            Service::version($contract,$input);
            return self::reviewAgreement($db,$actor,$action,$contract,$input);
        }
        $kind=match($action){self::TERMS=>'timeline',self::CONTINUATION=>'continuation',self::FINANCE=>'finance',default=>'agreement'};
        Service::roles([match($kind){'timeline','continuation'=>'manager','finance'=>'accountant',default=>'lawyer'}]);
        $id=(int)($input['id'] ?? 0);
        Access::contract($id,2);
        $contract=Service::get($db,'contracts',$id);
        Service::version($contract,$input);
        self::stage($contract);
        $before=self::read($db,$id);
        $finish=$contract['finish_date'];
        if ($kind==='timeline') {
            $delivery=PacketEdoDelivery::latest($db,'termination',$id,true);
            if (in_array($delivery['status']??null,['claimed','unknown'],true)) {
                throw new RuntimeException('Сначала проверьте результат сохранения соглашения в Диадоке.',409);
            }
            $reason=DirectoryDetails::text($input,'reason',1500);
            if ($reason==='') throw new RuntimeException('Укажите основание завершения.',422);
            $value=self::timeline($input);
            if ($contract['status']==='ended') {
                $finish=Service::date((string)($input['finish_date'] ?? $finish ?? ''));
                if ($finish>date('Y-m-d') || ($contract['start_date'] && $finish<$contract['start_date'])) {
                    throw new RuntimeException('Дата прекращения должна быть не раньше начала аренды и не позднее сегодняшнего дня.',422);
                }
                $value['finish_date']=$finish;
            }
        } elseif ($kind==='continuation') {
            $value=ContinuousLease::archiveDecision($db,$contract,$input);
        } elseif ($kind==='agreement') {
            $value=self::legalInput($db,$id,$input);
        } else {
            $value=self::financialInput($db,$id,$input);
        }
        $previous=$before[$kind] ?? ($kind==='continuation'?[]:null);
        if (Importer::canonicalJson($previous)===Importer::canonicalJson($value)
            && ($kind!=='timeline' || ($reason===$contract['finish_reason'] && $finish===$contract['finish_date'])))
            return ['id'=>$id,'message'=>'Это основание уже сохранено.'];
        $keys=match($kind){'timeline','continuation'=>['finance','legal'],'finance'=>['finance'],default=>['legal']};
        foreach ($keys as $key) FinalReview::clear($db,$id,$key);
        if ($kind==='timeline') {
            if ($finish!==$contract['finish_date'] && isset($before['continuation'])) {
                self::saveBasis($db,$actor,self::CONTINUATION,$id,'continuation',$before,[]);
                $before=self::read($db,$id);
            }
            $db->prepare('UPDATE contracts SET finish_reason=?,finish_date=? WHERE id=?')->execute([$reason,$finish,$id]);
        }
        self::saveBasis($db,$actor,$action,$id,$kind,$before,$value);
        if ($kind==='timeline' && in_array($before['agreement_review']['state'] ?? '',['legal','signing'],true)) {
            $saved=self::read($db,$id);
            $review=array_replace($saved['agreement_review'],['state'=>'returned','comment'=>'Сроки или основание завершения изменились. Сверьте проект и передайте его снова.']);
            self::saveBasis($db,$actor,$action,$id,'agreement_review',$saved,$review);
        }
        $db->prepare('UPDATE contracts SET version=version+1 WHERE id=?')->execute([$id]);
        return ['id'=>$id,'message'=>'Основание финальной сверки сохранено.'];
    }

    public static function signedDate(array $input): string
    {
        $date=Service::date((string)($input['signed_on'] ?? ''));
        if ($date>date('Y-m-d')) throw new RuntimeException('Подписание не может быть датировано будущим.',422);
        return $date;
    }

    private static function legalInput(PDO $db,int $id,array $input): array
    {
        $mode=(string)($input['agreement_state'] ?? '');
        $reason=DirectoryDetails::text($input,'legal_basis',1000);
        if (!isset(self::AGREEMENT_STATES[$mode])) throw new RuntimeException('Укажите применимость итогового соглашения.',422);
        if ($mode==='unresolved') return ['state'=>$mode,'reason'=>$reason];
        $files=$mode==='signed'?self::files($db,$id):self::legalBasisFiles($db,$id);
        $selected=(string)($input[$mode==='signed'?'file_id':'basis_file_id'] ?? '');
        $file=$files[$selected] ?? null;
        if (!$file || ($input['confirmed'] ?? '')!=='1' || ($mode==='not_required' && $reason===''))
            throw new RuntimeException('Выберите подписанный файл и подтвердите основание. Для выезда без соглашения укажите пункт или условие.',422);
        Evidence::integrity($file);
        return ['state'=>$mode,'reason'=>$reason,'id'=>$file['id'],'sha256'=>$file['sha256']]
            +($mode==='signed'?['signed_on'=>self::signedDate($input)]:[]);
    }

    public static function financialInput(PDO $db,int $id,array $input): array
    {
        $variable=(string)($input['variable'] ?? '');
        $variableSource=DirectoryDetails::text($input,'variable_source',1000);
        if (!isset(self::VARIABLES[$variable]) || ($variable!=='open' && $variableSource===''))
            throw new RuntimeException('Укажите сведения от поставщика или подтверждённое основание по переменным расходам.',422);
        $amount=$variable==='counted'?Service::money($input['variable_amount'] ?? ''):null;
        $source=DirectoryDetails::text($input,'finance_source',1000);
        $debt=DirectoryDetails::text($input,'debt',25);
        $penalty=DirectoryDetails::text($input,'penalty',25);
        if (($debt!=='' || $penalty!=='') && ($source==='' || ($input['confirmed'] ?? '')!=='1'))
            throw new RuntimeException('Укажите основание долга и неустойки и подтвердите сверку.',422);
        $ids=array_values(array_unique(array_map('intval',(array)($input['invoice_ids'] ?? []))));
        sort($ids,SORT_NUMERIC);
        if (array_diff($ids,array_keys(self::invoices($db,$id))))
            throw new RuntimeException('Окончательный счёт должен принадлежать этому договору.',422);
        return ['variable'=>$variable,'variable_source'=>$variableSource,'variable_amount'=>$amount,'finance_source'=>$source,
            'debt'=>$debt===''?null:Service::money($debt),'penalty'=>$penalty===''?null:Service::money($penalty),'invoice_ids'=>$ids];
    }

    public static function offsetTargets(PDO $db,int $id): array
    {
        $query=$db->prepare("SELECT DISTINCT successor.id,successor.number,p.name,p.inn
            FROM contracts old
            JOIN contract_objects old_object ON old_object.contract_id=old.id
            JOIN contract_objects next_object ON next_object.object_id=old_object.object_id
            JOIN contracts successor ON successor.id=next_object.contract_id
            JOIN parties p ON p.id=successor.party_id
            JOIN parties old_party ON old_party.id=old.party_id
            WHERE old.id=? AND successor.party_id<>old.party_id AND p.inn<>old_party.inn
                AND p.inn<>'' AND old_party.inn<>''
                AND successor.start_date>old.finish_date AND successor.status IN ('active','reconciling','ended','closed')
                AND ".ContractDraft::visibleSql('successor')."
            ORDER BY successor.number");
        $query->execute([$id]);
        return array_column($query->fetchAll(),null,'id');
    }

    public static function recordedOffsetInput(PDO $db,int $id,array $input): array
    {
        if (!self::scoped($db,$id)) throw new RuntimeException('Сначала зафиксируйте основание финальной сверки.',409);
        $targetId=(int)($input['offset_target'] ?? 0);
        $target=self::offsetTargets($db,$id)[$targetId] ?? null;
        $reference=DirectoryDetails::text($input,'offset_reference',1000);
        if ($target===null || $reference==='' || ($input['confirmed'] ?? '')!=='1') {
            throw new RuntimeException('Выберите новый договор, укажите документ о зачёте и подтвердите итоговый остаток.',422);
        }
        Access::contract($targetId);
        $amount=self::offsetMoney($input,'offset_amount');
        if ($amount==='0.00') throw new RuntimeException('Укажите сумму проведённого зачёта больше нуля.',422);
        return ['offset'=>[
            'target_id'=>$targetId,'target_number'=>$target['number'],'target_inn'=>$target['inn'],
            'amount'=>$amount,'remaining'=>self::offsetMoney($input,'offset_remaining'),
            'reference'=>$reference,
        ]];
    }

    private static function offsetMoney(array $input,string $field): string
    {
        $amount=DirectoryDetails::text($input,$field,32);
        $amount=trim(str_replace(["\u{00A0}","\u{202F}"],' ',$amount));
        if (preg_match('/^[0-9]{1,3}(?: [0-9]{3})+(?:[,.][0-9]+)?$/D',$amount)) {
            $amount=str_replace(' ','',$amount);
        }
        return Service::money(str_replace(',','.',$amount));
    }

    public static function recordApprovedFinance(PDO $db,array $actor,int $id,array $finance): void
    {
        $before=self::read($db,$id);
        if (Importer::canonicalJson($before['finance'] ?? null)!==Importer::canonicalJson($finance)) {
            self::saveBasis($db,$actor,self::FINANCE,$id,'finance',$before,$finance);
        }
    }

    private static function saveBasis(PDO $db,array $actor,string $action,int $id,string $kind,array $before,array $value): void
    {
        self::store($db,$id,array_replace($before,[$kind=>$value]));
        Audit::record($action,'contract',$id,$before[$kind] ?? null,$value+['actor'=>$actor['name'],'when'=>date(DATE_ATOM)]);
    }

    private static function store(PDO $db,int $id,array $data): void
    {
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)')
            ->execute([self::NS,(string)$id,Importer::json($data)]);
    }
}
