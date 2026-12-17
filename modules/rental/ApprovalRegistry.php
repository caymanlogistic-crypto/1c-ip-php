<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth,PagePolicy,View};

final class ApprovalRegistry
{
    public static function page(): string
    {
        Access::pages(['approvals']);
        $actor=Auth::user();
        $role=$actor['role'];
        $query=isset($_GET['reset'])?'':trim((string)($_GET['q'] ?? ''));
        $filter=isset($_GET['reset'])?'all':(string)($_GET['filter'] ?? 'all');
        $flag=(string)($_GET['flag'] ?? 'all');
        if (!in_array($flag,['all','mine','returned','cancelled','termination'],true)) $flag='all';
        $tasks=Indicators::tasks(null,null,['approvals']);$entries=[];$stages=[];
        foreach (Controller::query("SELECT c.*,COALESCE(p.name,'—') party_name,p.inn party_inn FROM contracts c LEFT JOIN parties p ON p.id=c.party_id WHERE c.status IN ('legal','accounting','returned','approved','sent','cancelled') AND ".ContractDraft::visibleSql()." ORDER BY c.id") as $contract) {
            $entries[]=self::entry('contract',$contract,$contract,$role,$tasks);
        }
        foreach (Controller::query("SELECT c.*,p.name party_name,p.inn party_inn FROM contracts c JOIN parties p ON p.id=c.party_id
            WHERE c.status='reconciling' AND c.finish_date IS NOT NULL ORDER BY c.finish_date,c.id") as $contract) {
            if (!isset(Access::readableContractIds([(int)$contract['id']])[(int)$contract['id']])) continue;
            $progress=FinalSettlement::agreementProgress(\App\DB::pdo(),$contract);
            if (!$progress) continue;
            $entry=self::entry('contract',$contract,$contract,$role,$tasks);
            $mine=$progress['owner']===$role;
            $entry['kind']='termination';
            $entry['filter']='termination:'.$progress['state'];
            $entry['view']=['stage'=>$progress['stage'],'comment'=>$progress['review']['comment'] ?? '',
                'responsible'=>$progress['owner'],'actionNeeded'=>$mine,'cancelled'=>false,'severity'=>$mine?'yellow':''];
            $entries[]=$entry;
        }
        $corrections=AddendumCorrection::all(\App\DB::pdo());
        foreach (Controller::query("SELECT d.* FROM rental_documents d WHERE d.status<>'draft' AND ".WorkspaceReset::visibleSql('d')." ORDER BY d.id") as $document) {
            $correction=$corrections[$document['id']] ?? null;
            // A correction still needs handling after its date is confirmed.
            if (in_array($document['status'],['signed','applied'],true)
                && ($correction===null || !AddendumCorrection::eligible($document))) continue;
            $contract=Controller::query('SELECT c.*,COALESCE(p.name,\'—\') party_name,p.inn party_inn FROM contracts c LEFT JOIN parties p ON p.id=c.party_id WHERE c.id=?',[$document['contract_id']])[0] ?? null;
            if ($contract) $entries[]=self::entry('document',$document,$contract,$role,$tasks,$correction);
        }
        foreach (PartyLegalReview::work($actor) as $party) {
            $entries[]=['kind'=>'party','record'=>$party,'filter'=>'party:'.$party['status'],'view'=>[
                'stage'=>$party['stage'],'comment'=>$party['comment'],'responsible'=>$party['owner'],
                'actionNeeded'=>$party['mine'],'cancelled'=>false,'severity'=>$party['mine']?'yellow':'',
            ]];
        }
        if (ExpiryNotice::canRead()) {
            foreach (ExpiryNotice::approvalDrafts() as $record) {
                $notice=Importer::decodeExact($record['fact_json']);
                $stage=ExpiryNotice::reviewStage($notice);
                if (!isset(ExpiryNotice::REVIEW_STAGES[$stage])) continue;
                $record['status']=$stage;
                $record['new_start']=$notice['offer']['new_start'];
                $record['new_end']=$notice['offer']['new_end'];
                $record['amount']=$notice['offer']['new_amount'];
                $personal=$stage==='approved' && PersonalDocumentHandoff::forParty(\App\DB::pdo(),(int)$record['party_id']);
                $owner=ExpiryNotice::reviewOwner($stage,$personal);
                $entries[]=['kind'=>'notice','record'=>$record,'filter'=>$personal?PersonalDocumentHandoff::FILTER:'notice:'.$stage,'view'=>[
                    'stage'=>$personal?ExpiryNotice::PERSONAL_LABEL:ExpiryNotice::REVIEW_STAGES[$stage],
                    'comment'=>$personal?PersonalDocumentHandoff::TASK:($notice['review']['reason'] ?? ''),
                    'responsible'=>$owner,'actionNeeded'=>$owner===$role,'cancelled'=>false,'severity'=>$owner===$role?'yellow':'',
                ]];
            }
        }
        $archivedStages=[];
        foreach ($entries as $entry) {
            if ($flag==='all' && self::archivedContract($entry)) {
                $archivedStages[$entry['filter']]=true;
                continue;
            }
            $stages[$entry['filter']]=($entry['kind']==='termination'?'Расторжение · ':'').$entry['view']['stage'];
        }
        if (isset($archivedStages[$filter]) && !isset($stages[$filter])) $filter='all';
        $searched=[];
        foreach ($entries as $entry) {
            if ($filter!=='all' && $filter!==$entry['filter']) continue;
            $record=$entry['record'];$view=$entry['view'];
            if ($entry['kind']==='party') {
                if (WorkRegistry::matches($query,['Карточка клиента',$record['name'],$record['inn'],$view['stage'],$view['comment'],\App\People::workflowName($view['responsible'])]))
                    $searched[]=$entry;
                continue;
            }
            if ($entry['kind']==='notice') {
                if (WorkRegistry::matches($query,['Уведомление',$record['number'],$record['name'],$view['stage'],$view['comment']]))
                    $searched[]=$entry;
                continue;
            }
            $contract=$entry['contract'];
            $searchType=match($entry['kind']){'document'=>'ДС','termination'=>'Соглашение о расторжении',default=>'Договор'};
            if (!WorkRegistry::matches($query,[$searchType,$record['number'],$record['document_date'],RegistryState::date($record['document_date']),
                $contract['number'],$contract['party_name'],$contract['party_inn'],$record['start_date'],$record['end_date'],RegistryState::date($record['start_date']),RegistryState::date($record['end_date']),
                $entry['kind']==='termination'?RegistryState::date($contract['finish_date']):null,
                $entry['objects'],$view['stage'],$view['comment'],$record['amount'],$view['responsible']?\App\People::workflowName($view['responsible']):''])) continue;
            $searched[]=$entry;
        }
        $archivedContracts=count(array_filter($searched,self::archivedContract(...)));
        $tabs=['all'=>['Все',count($searched)-$archivedContracts],'mine'=>['Моё действие',count(array_filter($searched,fn($entry)=>$entry['view']['actionNeeded']))],
            'termination'=>['Расторжения',count(array_filter($searched,fn($entry)=>$entry['kind']==='termination'))],
            'returned'=>['Возвращённые',count(array_filter($searched,self::isReturned(...)))],
            'cancelled'=>['Аннулированные',count(array_filter($searched,fn($entry)=>$entry['view']['cancelled']))]];
        $rows=[];
        foreach ($searched as $entry) {
            $record=$entry['record'];$view=$entry['view'];$kind=$entry['kind'];
            if ($flag==='all' && self::archivedContract($entry)
                || $flag==='mine' && !$view['actionNeeded'] || $flag==='returned' && !self::isReturned($entry)
                || $flag==='cancelled' && !$view['cancelled'] || $flag==='termination' && $kind!=='termination') continue;
            if ($kind==='party') {
                $rows[]=['_attrs'=>'class="'.RegistryState::rowClass($view['severity']).'" data-rental-url="/rental/party?id='.(int)$record['id'].'" tabindex="0"',
                    'Карточка клиента',View::e($record['name']).($record['inn']?'<div class="doc-meta">ИНН '.View::e($record['inn']).'</div>':''),
                    '—','—','—',View::e($view['stage']),View::e($view['comment']),'—',View::e(\App\People::workflowName($view['responsible']))];
                continue;
            }
            if ($kind==='notice') {
                $rows[]=['_attrs'=>'class="'.RegistryState::rowClass($view['severity']).'" data-rental-url="'
                    .View::e(ExpiryNoticeCard::route((int)$record['id'],$record['end_date'])).'" tabindex="0"',
                    'Уведомление · №'.View::e($record['number']),View::e($record['name']),
                    RegistryState::date($record['new_start']),RegistryState::date($record['new_end']),'—',
                    View::e($view['stage']),View::e($view['comment'] ?: '—'),Controller::money($record['amount']),
                    View::e($view['responsible']?\App\People::workflowName($view['responsible']):'—')];
                continue;
            }
            $contract=$entry['contract'];
            if ($kind==='termination') {
                $url='/rental/contract?id='.(int)$contract['id'].'&tab=termination';
                $rows[]=['_attrs'=>'class="'.RegistryState::rowClass($view['severity']).'" data-rental-url="'.View::e($url).'" tabindex="0"',
                    '<strong>Соглашение о расторжении</strong><div class="doc-meta">К договору №'.View::e($contract['number']).'</div>',
                    View::e($contract['party_name']),RegistryState::date($contract['start_date']),RegistryState::date($contract['finish_date']),View::e($entry['objects']),
                    View::e($view['stage']),View::e($view['comment'] ?: '—'),'—',
                    View::e($view['responsible']?\App\People::workflowName($view['responsible']):'—')];
                continue;
            }
            $title=$kind==='document'?($record['number']?'ДС №'.$record['number']:'ДС'):$record['number'];
            if ($kind==='document' && $record['kind']==='termination' && $entry['filter']===PersonalDocumentHandoff::FILTER) {
                $title='Соглашение о расторжении'.($record['number']?' №'.$record['number']:'');
            }
            $comment=($kind==='document'?'<div>К договору №'.View::e($contract['number']).($contract['document_date']?' от '.RegistryState::date($contract['document_date']):'').'</div>':'').View::e($view['comment'] ?: '—');
            $rows[]=['_attrs'=>'class="'.($view['cancelled']?'registry-ui-soft-error':RegistryState::rowClass($view['severity'])).'" data-rental-url="/rental/'.$kind.'?id='.(int)$record['id'].'" tabindex="0"',
                '<strong>'.View::e($title).'</strong>'.($record['document_date']?'<div class="doc-meta">'.RegistryState::date($record['document_date']).'</div>':''),
                View::e($contract['party_name']),RegistryState::date($record['start_date']),RegistryState::date($record['end_date']),View::e($entry['objects']),
                View::e($view['stage']),$comment,Controller::money($record['amount']),View::e($view['responsible']?\App\People::workflowName($view['responsible']):'—')];
        }
        $controls='<input type="hidden" name="flag" value="'.View::e($flag).'">'
            .'<button class="registry-ui-reset" type="submit" name="reset" value="1"'.($query==='' && $filter==='all'?' hidden':'').'>Сбросить фильтры</button>'
            .'<select class="toolbar-select" id="status-filter" name="filter" aria-label="Стадия"><option value="all">Все стадии</option>';
        foreach ($stages as $key=>$label) $controls.='<option value="'.View::e($key).'"'.($filter===$key?' selected':'').'>'.View::e($label).'</option>';
        $controls.='</select>'.DirectoryUi::search($query,true);
        $create=in_array($role,['admin','manager'],true) && PagePolicy::level('rental.contracts',Auth::user())>=2?RentalUI::button('Создать договор','/rental/document-creator',true):'';
        $body=Controller::heading('Согласование документов','Назначенные проверки, ожидание подписания и история решений.',$create)
            .RentalUI::notice()
            .Controller::tabs($tabs,$flag,true,['filter'=>$filter])
            .DirectoryUi::registry('rental-approvals',['Документ','Контрагент','Начало','Окончание','Объекты аренды','Стадия','Комментарий','Аренда с НДС','Ответственный'],$rows,
                ['short','flex','short','code','flex','text','flex','money','text'],$controls,filterForm:true);
        return View::page('Согласование документов',$body,'approvals');
    }

    private static function isReturned(array $entry): bool
    {
        return $entry['filter']==='termination:returned' || ($entry['record']['status']==='returned' && !ManagerPacketReview::pending($entry['record']))
            || !empty($entry['view']['dateCorrectionPending']);
    }

    private static function archivedContract(array $entry): bool
    {
        return $entry['kind']==='contract' && $entry['view']['cancelled'];
    }

    private static function entry(string $kind,array $record,array $contract,string $role,array $tasks,?array $correction=null): array
    {
        $view=RegistryState::approval($kind,$record,$contract,$role,$tasks);
        $filter=$view['source']?'source:'.$view['stage']:($view['edo_filter']??$record['status']);
        if (ManagerPacketReview::pending($record)) $filter=ManagerPacketReview::TARGET;
        if ($view['stage']===PersonalDocumentHandoff::STAGE) $filter=PersonalDocumentHandoff::FILTER;
        if ($correction !== null && AddendumCorrection::eligible($record)) {
            $pending=AddendumCorrection::pending($correction);
            $view['dateCorrectionPending']=$pending;
            $view['stage']=AddendumCorrection::stage($correction);
            $view['comment']=$pending?$correction['reason']:Documents::dateText($correction['approved_date']);
            $view['responsible']=$pending?'lawyer':null;
            $view['actionNeeded']=$pending && $role==='lawyer';
            $view['severity']=$view['actionNeeded']?'yellow':'';
            $filter=$pending?'date-correction:pending':'date-correction:confirmed';
        }
        $objects=Controller::query($kind==='contract'?'SELECT o.name FROM contract_objects co JOIN rental_objects o ON o.id=co.object_id WHERE co.contract_id=? ORDER BY o.id'
            :'SELECT o.name FROM document_terms t JOIN rental_objects o ON o.id=t.object_id WHERE t.document_id=? ORDER BY o.id',[$record['id']]);
        if ($kind==='contract' && ($draft=ContractDraft::input($record)) !== null) $objects=ContractDraft::objects(\App\DB::pdo(),$draft);
        return ['kind'=>$kind,'record'=>$record,'contract'=>$contract,'view'=>$view,'objects'=>implode(', ',array_column($objects,'name')),
            'filter'=>$filter];
    }
}
