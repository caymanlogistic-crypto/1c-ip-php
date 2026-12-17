<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth,DB,People,View};
use PDO;

final class LeaseRegistry
{
    public static function section(array $contract): string
    {
        if (in_array($contract['status'],['closed','ended'],true)) return 'contracts-completed';
        if ($contract['status']==='cancelled') return 'approvals';
        if (RusSteelLeaseLink::corrected($contract)) return 'contracts-active';
        if ($contract['finish_date']!==null && $contract['status']==='reconciling') return 'contracts-active';
        $raw=json_decode($contract['source_json'],true) ?: [];
        if (!RegistryState::managed($contract) && !empty($raw['imported'])) {
            return ($raw['sourceStatus'] ?? '')==='Действует'?'contracts-active':'approvals';
        }
        return in_array($contract['status'],['active','reconciling'],true)?'contracts-active':($contract['status']==='draft'?'contracts':'approvals');
    }

    public static function expiry(?string $end,string $today): string
    {
        if ($end===null) return '';
        $last=new \DateTimeImmutable($end);
        $now=new \DateTimeImmutable($today);
        if ((int)$now->diff($last)->format('%r%a')<=7) return 'red';
        $previous=$last->modify('first day of previous month');
        $previous=$previous->setDate((int)$previous->format('Y'),(int)$previous->format('m'),min((int)$last->format('d'),(int)$previous->format('t')));
        return $today>=$previous->format('Y-m-d')?'yellow':'';
    }

    public static function expiryComment(?string $end,string $today): string
    {
        if (!$end) return '';
        $days=(int)(new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($end))->format('%r%a');
        return $days===0?'Аренда заканчивается сегодня':($days>0
            ?ObjectFacts::days($days).' до окончания аренды'
            :'Аренда закончилась '.ObjectFacts::days(-$days).' назад');
    }

    public static function expiryProgress(PDO $db,string $today): array
    {
        $read=$db->prepare("SELECT c.id,c.end_date,notice.fact_json notice_json,successor.status successor_status,
            pending.status addendum_status,pending.number addendum_number,pending.effective_date addendum_date,
            EXISTS(SELECT 1 FROM rental_documents d WHERE d.contract_id=c.id AND d.kind='renewal' AND d.applied=0
                AND d.status<>'cancelled' AND d.end_date>c.end_date AND ".WorkspaceReset::visibleSql('d')."
                AND (d.status IN ('sent','signed')
                    OR EXISTS(SELECT 1 FROM reservations r WHERE r.document_id=d.id AND r.status='active'))) planned,
            EXISTS(SELECT 1 FROM rental_documents d WHERE d.contract_id=c.id AND d.kind='renewal' AND d.applied=1
                AND d.end_date=c.end_date AND d.source_json->>'$.change_baseline.end_date'<c.end_date) renewed
            FROM contracts c
            LEFT JOIN rental_documents pending ON pending.id=(
                SELECT d.id FROM rental_documents d WHERE d.contract_id=c.id AND d.applied=0
                    AND (d.status='sent' OR (d.status='signed' AND d.end_date>c.end_date))
                    AND ".WorkspaceReset::visibleSql('d')."
                    ORDER BY d.id DESC LIMIT 1)
            LEFT JOIN rental_facts notice ON notice.namespace=? AND notice.operative=1
                AND notice.source_key=CONCAT(c.id,':',c.end_date)
            LEFT JOIN rental_facts continuation ON continuation.namespace=? AND continuation.operative=1
                AND continuation.source_key=CONCAT(c.id,':',c.end_date)
            LEFT JOIN contracts successor ON continuation.fact_json->>'$.kind'='contract'
                AND successor.id=CAST(continuation.fact_json->>'$.id' AS UNSIGNED)
                AND ".WorkspaceReset::visibleSql('successor')."
            WHERE c.status='active' AND c.end_date IS NOT NULL");
        $read->execute([ExpiryNotice::NS,ExpiryContinuation::NS]);
        $progress=[];
        foreach ($read->fetchAll() as $row) {
            $severity=self::expiry($row['end_date'],$today);
            $notice=Importer::decodeExact($row['notice_json'] ?? '{}');
            $notified=isset($notice['sent']) && in_array($notice['state'],['sent','replied'],true);
            $successorSent=in_array($row['successor_status'],['sent','signed','active'],true);
            $ending=$severity!=='' && !$row['planned'] && !$successorSent;
            $addendum=$row['addendum_number']!==null ? LeaseCalculationAddenda::label($row['addendum_number']) : '';
            [$color,$label]=match (true) {
                in_array($row['successor_status'],['signed','active'],true) => ['gray','Новый договор оформлен'],
                $row['successor_status']==='sent' => ['green','Новый договор направлен на подпись'],
                $row['addendum_status']==='signed' => ['blue',($addendum ?: 'ДС').' подписано'
                    .($row['addendum_date'] ? ' · новые условия с '.RegistryState::date($row['addendum_date'])
                        : ', ожидает вступления в силу')],
                $row['addendum_status']==='sent' => ['green','ДС направлено на подпись'],
                $notified => ['blue','Уведомление об окончании направлено'],
                $ending => [$severity,$row['end_date']<$today?'Срок аренды закончился':'Приближается окончание срока'],
                $row['renewed'] && $severity==='' => ['gray','Продление оформлено'],
                default => ['',''],
            };
            $progress[(int)$row['id']]=[
                'color'=>$color,'label'=>$label,'ending'=>$ending,'reminder'=>$ending && !$notified ? $severity : '',
            ];
        }
        return $progress;
    }

    public static function commentHtml(array $view): string
    {
        $notice=$view['expiry_comment'];
        $recent=$view['package']??null;
        return ($notice!==''?'<div><strong class="registry-ui-error">'.View::e($notice).'</strong></div>':'')
            .View::e($view['comment'] ?: ($notice==='' && !$recent?'—':''))
            .($recent?'<div><strong class="registry-ui-success">Принят на обслуживание '.RegistryState::date($recent['date']).'</strong></div>':'');
    }

    public static function projection(array $contract,string $role,array $tasks,bool $closed,bool $ending,array $reviews=[]): array
    {
        $mine=array_values(array_filter($tasks,fn($task)=>$task['entity']==='contract' && (int)$task['id']===(int)$contract['id']
            && ($task['role']===$role || $role==='admin') && ($role!=='director' || $contract['status']==='reconciling' || !in_array($task['severity'],['red','yellow'],true))));
        $comment=implode('; ',array_unique(array_column($mine,'text')));
        $completed=self::section($contract)==='contracts-completed';
        if ($comment==='' && $closed) $comment=!empty($reviews['return_not_applicable'])
            ?'Взаиморасчёты и юридическая проверка подтверждены. Физический возврат не применяется.'
            :'Взаиморасчёты, юридическая проверка и акт возврата подтверждены.';
        elseif ($comment==='' && $completed) $comment='Аренда завершена. Подтверждения финальной сверки пока не представлены.';
        if (FinalSettlement::scheduled($contract)) {
            $agreement=FinalSettlement::agreementProgress(DB::pdo(),$contract);
            $responsible=$agreement['owner']?[$agreement['owner']]:[];
            $comment=$agreement['stage'].' · прекращение '.RegistryState::date($contract['finish_date']);
        } elseif ($contract['status']==='reconciling') {
            $responsible=[];
            foreach (['finance'=>'accountant','legal'=>'lawyer','act'=>'manager'] as $key=>$owner) if (empty($reviews[$key])) $responsible[]=$owner;
        } else {
            $responsible=array_values(array_unique(array_column(array_filter($mine,fn($task)=>in_array($task['severity'],['red','yellow'],true)),'role')));
            if (!$responsible && !$completed) $responsible=[RegistryState::owner($contract) ?: 'manager'];
        }
        $stage=RegistryState::stage($contract);
        if (!RegistryState::managed($contract) && $completed && empty($contract['finish_date'])) {
            $raw=json_decode($contract['source_json'],true) ?: [];
            $stage=!empty($raw['sourceStatus']) && $raw['sourceStatus']!=='Действует'?$raw['sourceStatus']:Controller::status($contract['status']);
        }
        return ['severity'=>RegistryState::severity($mine),'comment'=>$comment,'responsible'=>$responsible,
            'expiry_comment'=>$ending?self::expiryComment($contract['end_date'],date('Y-m-d')):'',
            'stage'=>$stage,'closed'=>$closed,'ending'=>$ending,
            'end'=>$closed && $contract['finish_date']?$contract['finish_date']:$contract['end_date']];
    }

    public static function page(bool $active): string
    {
        $page=$active?'contracts-active':'contracts-completed';
        Access::pages([$page]);
        $user=Auth::user();
        $query=isset($_GET['reset'])?'':trim((string)($_GET['q'] ?? ''));
        $types=['office'=>'Офис','parking'=>'Машиноместо'];
        $typeFilter=$active && !isset($_GET['reset']) && is_string($_GET['type'] ?? null) && isset($types[$_GET['type']])
            ?$_GET['type']:'all';
        $flag=(string)($_GET['flag'] ?? 'all');
        if (!in_array($flag,$active?['all','ending','review']:['all','ended','closed'],true)) $flag='all';
        $items=[];
        $states=$active?"('active','reconciling')":"('ended','closed')";
        $contracts=Controller::query('SELECT c.*,p.name party_name,p.inn party_inn FROM contracts c JOIN parties p ON p.id=c.party_id WHERE c.status IN '.$states.' ORDER BY c.id DESC');
        $today=date('Y-m-d');
        $progress=$active?self::expiryProgress(DB::pdo(),$today):[];
        $tasks=Indicators::tasks($today,null,[$page],expiryProgress:$progress);
        $addenda=$active?LeaseCalculationAddenda::byContract(DB::pdo(),$contracts,$today):[];
        $packages=$active?RecentContractPackages::byContract(DB::pdo(),$today):[];
        foreach ($contracts as $contract) {
            if (self::section($contract)!==$page) continue;
            $closed=false;$reviews=[];
            if ($contract['status']==='closed' || $contract['status']==='reconciling') {
                $signature=Evidence::signature(DB::pdo(),(int)$contract['id']);
                $proof=Controller::query("SELECT after_json FROM audit_log WHERE action='contract.completed' AND entity_type='contract' AND entity_id=? ORDER BY id DESC LIMIT 1",[(string)$contract['id']])[0]['after_json'] ?? null;
                $proof=$proof?json_decode($proof,true):null;
                $closed=$contract['status']==='closed' && isset($proof['closure_proof']['closed_baseline'])
                    && hash_equals($signature,$proof['closure_proof']['closed_baseline']);
                foreach (Controller::query('SELECT kind,baseline_hash FROM rental_reviews WHERE contract_id=?',[$contract['id']]) as $review) $reviews[$review['kind']]=hash_equals($signature,$review['baseline_hash']);
                try {
                    $file=Evidence::latest(DB::pdo(),'contract',(int)$contract['id'],'return-act');
                    $reviews['act']=$contract['return_confirmed'] && hash_equals($signature,$file['baseline_hash'] ?? '');
                } catch (\RuntimeException $error) {if($error instanceof \PDOException)throw $error;}
                if (ReturnAct::alternative(DB::pdo(),$contract)) $reviews['act']=$reviews['return_not_applicable']=true;
            }
            $cycle=$progress[$contract['id']] ?? [];
            $ending=$cycle['ending'] ?? false;
            $view=self::projection($contract,$user['role'],$tasks,$closed,$ending,$reviews);
            $view['expiry_stage']=$cycle['label'] ?? '';
            $view['package']=$packages[$contract['id']]??null;
            $view['color']=$active?(($cycle['color'] ?? '') ?: ($view['package']?'green':$view['severity'])):'gray';
            $groups=[];
            foreach (Controller::query('SELECT o.type,o.name FROM contract_objects co JOIN rental_objects o ON o.id=co.object_id WHERE co.contract_id=? ORDER BY o.id',[$contract['id']]) as $object) {
                $groups[$object['type'] ?: 'Объекты'][]=$object['name'];
            }
            if ($typeFilter!=='all' && !isset($groups[$types[$typeFilter]])) continue;
            $objects='';
            foreach ($groups as $type=>$names) {
                $prefix=match($type){'Офис'=>'Офисы','Машиноместо'=>'Машиноместа',default=>$type};
                $objects.='<div class="registry-ui-primary"><span class="registry-executor-secondary">'.View::e($prefix).':</span> '.View::e(implode(', ',$names)).'</div>';
            }
            if ($objects==='') $objects='—';
            $responsible=implode('; ',array_map(fn($role)=>People::workflowName($role),$view['responsible']));
            $addendum=implode(', ',$addenda[$contract['id']] ?? []);
            if (!WorkRegistry::matches($query,[$contract['number'],$addendum,$contract['document_date'],$contract['party_name'],$contract['party_inn'],
                RegistryState::date($contract['start_date']),RegistryState::date($view['end']),strip_tags($objects),$view['stage'],
                $view['expiry_stage'],$view['comment'],$view['expiry_comment'],$contract['amount'],$responsible])) continue;
            $items[]=compact('contract','view','objects','responsible','addendum');
        }
        $tabs=self::tabs($items,$active);
        $rows=[];$sum='0.00';$known=0;
        foreach ($items as $item) {
            ['contract'=>$contract,'view'=>$view,'objects'=>$objects,'responsible'=>$responsible,'addendum'=>$addendum]=$item;
            if (!self::selected($item,$flag)) continue;
            if ($contract['amount']!==null) {$sum=bcadd($sum,$contract['amount'],2);$known++;}
            $stage=$view['closed']?'<strong class="registry-ui-success">'.View::e($view['stage']).'</strong>':View::e($view['stage']);
            if ($view['expiry_stage']!=='') $stage.='<div class="registry-ui-secondary">'.View::e($view['expiry_stage']).'</div>';
            $rows[]=['_attrs'=>'class="'.RegistryState::rowClass($view['color']).'" data-rental-url="/rental/contract?id='.(int)$contract['id'].'" tabindex="0"',
                View::e($contract['number']),...($active?[View::e($addendum ?: '—')]:[]),View::e($contract['party_name']),RegistryState::date($contract['start_date']),RegistryState::date($view['end']),$objects,
                $stage,self::commentHtml($view),Controller::money($contract['amount']),View::e($responsible ?: '—')];
        }
        $actions=$active && in_array($user['role'],['manager','admin'],true) && Auth::can('rental.write')
            && \App\PagePolicy::level('rental.contracts',$user)>=2?RentalUI::button('Создать договор','/rental/new-contract',true):'';
        $title=$active?'Действующие договоры':'Завершённые договоры';
        $typeSelect='';
        if ($active) {
            $typeSelect='<select class="toolbar-select" id="lease-object-type" name="type" aria-label="Тип объекта">';
            foreach (['all'=>'Показать все','office'=>'Офисы','parking'=>'Машиноместа'] as $value=>$label) {
                $typeSelect.='<option value="'.$value.'"'.($typeFilter===$value?' selected':'').'>'.$label.'</option>';
            }
            $typeSelect.='</select>';
        }
        $filterState='<input type="hidden" name="flag" value="'.View::e($flag).'">';
        $reset='<button type="submit" name="reset" value="1" class="registry-ui-reset"'
            .($query==='' && $typeFilter==='all'?' hidden':'').'>'.($active?'Сбросить фильтр':'Сбросить фильтры').'</button>';
        $controls=$active?$filterState.$reset.$typeSelect.DirectoryUi::search($query,true)
            :'<form method="get" data-rental-registry-filter>'.$filterState.DirectoryUi::search($query).$reset.'</form>';
        $body=Controller::heading($title,$active?'Действующие условия аренды, сроки и назначенные действия.':'История завершённой аренды и подтверждений расчётов.',$actions)
            .($active?RentalUI::notice():'').Controller::tabs($tabs,$flag,!$active,$active?['q'=>$query,'type'=>$typeFilter]:[]).DirectoryUi::registry('rental-'.$page,
                ['Договор',...($active?['ДС']:[]),'Контрагент','Начало','Окончание','Объекты аренды','Стадия','Комментарий','Аренда с НДС','Ответственный'],$rows,
                ['short',...($active?['short']:[]),'flex','short','code','flex','text','flex','money','text'],$controls,
                ' · Аренда с НДС: <b>'.Controller::money($known?$sum:($rows?null:'0.00')).'</b>',filterForm:$active);
        return View::page($title,$body,$page);
    }

    private static function selected(array $item,string $flag): bool
    {
        return match($flag) {
            'ending'=>$item['view']['ending'],
            'review'=>$item['contract']['status']==='reconciling' && !FinalSettlement::scheduled($item['contract']),
            'ended'=>$item['contract']['status']==='ended',
            'closed'=>$item['view']['closed'],
            default=>true,
        };
    }

    public static function tabs(array $items,bool $active): array
    {
        $tabs=[];
        $labels=$active?['all'=>'Все','ending'=>'Заканчиваются','review'=>'На завершении']
            :['all'=>'Все','ended'=>'Аренда завершена','closed'=>'Расчёты закрыты'];
        foreach ($labels as $flag=>$label) {
            $visible=array_filter($items,fn($item)=>self::selected($item,$flag));
            $colors=$active && $flag==='all'?[2=>'green',3=>'blue']:['red','yellow','green','blue'];
            $counts=[0,0,0,0];
            foreach ($visible as $item) {
                $view=$item['view'];
                $color=$active && isset($view['color'])?$view['color']:(!empty($view['package'])?'green':$view['severity']);
                $index=array_search($color,$colors,true);
                if ($index!==false) $counts[$index]++;
            }
            $tabs[$flag]=[$label,count($visible),$counts];
        }
        return $tabs;
    }
}
