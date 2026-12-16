<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevSandbox,YakovlevTestProgress};
use Modules\Rental\{VariableExpenseInvoice,VariableExpensesPage};

function expectProgress(bool $condition,string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

$progress=new ReflectionMethod(VariableExpensesPage::class,'operationProgress');
$clock=time()-20;
$batch=[
    'key'=>'current','requested'=>$clock,'requested_ms'=>1000*$clock+120,'rollback'=>false,'targets'=>[1,2,3],
    'jobs'=>[
        1=>['number'=>'127','invoice'=>['number'=>'TEST-127'],'edo'=>'draft','state'=>'complete','progress'=>['batch'=>'current',
            'started_at'=>1000*$clock+1500,'events'=>[['type'=>'step','label'=>'Проведение счёта в 1С','elapsedMs'=>100],
                ['type'=>'step-end','elapsedMs'=>3800,'durationMs'=>3700]]]],
        2=>['number'=>'142','state'=>'running','progress'=>['batch'=>'current',
            'started_at'=>1000*$clock+5400,'events'=>[['type'=>'step','label'=>'Формирование PDF счёта','elapsedMs'=>400]]]],
        3=>['number'=>'143','state'=>'complete','progress'=>['batch'=>'previous',
            'started_at'=>1000*$clock-5000,'events'=>[['type'=>'step-end','elapsedMs'=>800]]]],
    ],
];
$live=$progress->invoke(null,$batch,true);
expectProgress($live['summary']==='Готово 1 из 3 · в работе 1 · в очереди 1' && $live['running']
    && $live['message']==='Текущий шаг — Договор № 142 · Формирование PDF счёта',
    'Current contract, completed count and pending count use only the active batch.');
expectProgress(count($live['events'])===4 && $live['events'][1]['durationMs']===3700
    && $live['events'][3]['elapsedMs']===5680 && $live['events'][2]['type']==='note',
    'A mass operation includes the actual steps and outcome for each started contract.');

$batch['jobs'][2]['state']='failed';
$batch['jobs'][2]['error']='1С не ответила вовремя.';
$batch['jobs'][2]['progress']['events'][]=['type'=>'step-end','elapsedMs'=>9000,'durationMs'=>8600,'failed'=>true];
$batch['finished_ms']=$batch['requested_ms']+14600;
$stopped=$progress->invoke(null,$batch,false);
expectProgress(!$stopped['running'] && $stopped['failed'] && $stopped['elapsedMs']===14600
    && $stopped['events'][5]['failed'] && $stopped['events'][5]['result']===$batch['jobs'][2]['error']
    && $stopped['summary']==='Готово 1 из 3 · ошибок 1 · не завершено 1',
    'Terminal time uses the worker receipt and a failed item never counts as completed.');

$upd=['key'=>'upd','requested'=>$clock,'targets'=>['invoice'],
    'jobs'=>['invoice'=>['contract_number'=>'142','number'=>'УПД-142','state'=>'complete','edo_reason'=>'PDF передать вручную.',
        'progress'=>['batch'=>'previous','started_at'=>1000*$clock,'events'=>[['type'=>'step-end','elapsedMs'=>24011]]]]]];
$waiting=$progress->invoke(null,$upd,true,true);
expectProgress($waiting['title']==='Выпуск УПД · договор № 142' && $waiting['events']===[]
    && $waiting['summary']==='Готово 0 из 1 · в работе 0 · в очереди 1',
    'Starting a new operation ignores previous events, outcome and counters.');
$upd['jobs']['invoice']['progress']['batch']='upd';
$needsAction=$progress->invoke(null,$upd,false,true);
expectProgress($needsAction['elapsedMs']===24011 && $needsAction['attention'] && !$needsAction['failed'],
    'Previous receipts use the last recorded step and manual delivery keeps its instruction.');
$upd['rollback']=true;
$upd['jobs']['invoice']['state']='rolled_back';
$rollback=$progress->invoke(null,$upd,false,true);
expectProgress($rollback['title']==='Откат УПД · договор № 142'
    && $rollback['message']==='УПД откачен. Счёт на оплату сохранён в реестре.' && !$rollback['attention'] && !$rollback['failed'],
    'A successful UPD rollback reports the retained payment invoice.');
$show=new ReflectionMethod(VariableExpensesPage::class,'showProgress');
$_GET=['progress'=>'old'];
expectProgress(!$show->invoke(null,$upd,true),'A different batch cannot take over a result link.');
$_GET=['progress'=>'upd'];
expectProgress($show->invoke(null,$upd,false),'A fast operation remains visible when the command requests its batch.');

$key=Support::uuid();
$currency=Support::uuid();
$buyer=Support::uuid();
$ref=static fn(string $kind,string $id): array=>['key'=>$id,'version'=>'READ1','type'=>OnecMapping::REFS[$kind]];
$job=['key'=>$key,'amount'=>'16.43','header'=>Support::uuid(),'data'=>[
    'organization'=>$ref('organization',OnecMapping::ORGANIZATION),'counterparty'=>$ref('counterparty',$buyer),
    'contract'=>$ref('contract',Support::uuid())+['organization_key'=>OnecMapping::ORGANIZATION,'counterparty_key'=>$buyer],
    'currency'=>$ref('currency',$currency),'date'=>'2026-12-17','prices_include_vat'=>false,'comment'=>'TEST-142',
    'lines'=>[['item'=>$ref('item',Support::uuid()),'description'=>'Учебная услуга','quantity'=>'1','price'=>'15.65','vat_code'=>'НДС5']],
    'total'=>'16.43',
],'invoice'=>['number'=>'TEST-142','version'=>'READ1']];
$exchanges=[];
$events=[];
$stored=null;
$allowDelete=false;
$client=new YakovlevSandbox([],Support::uuid(),1,closing:['invoice'=>$key],
    exchange:static function(string $method,string $url) use (&$stored,&$exchanges,&$allowDelete): array {
        $exchanges[]=$method;
        if ($method==='GET') return $stored===null ? [404,[]] : [200,$stored];
        if ($method==='POST' && str_contains($url,'/Unpost?')) {
            $stored['Posted']=false;
            $stored['DataVersion']='READ2';
            return [204,[]];
        }
        if ($method==='DELETE') {
            if ($allowDelete) $stored=null;
            return [204,[]]; // The acknowledgement alone does not prove deletion.
        }
        throw new LogicException('Unexpected fixture request.');
    });
$db=new class extends PDO {public function __construct() {}};
$transport=new class($db,$client) extends VariableExpenseInvoice {
    public function __construct(PDO $db,private YakovlevSandbox $testClient) {parent::__construct($db,[],1);}
    protected function client(array $job): YakovlevSandbox {return $this->testClient;}
};
$body=(new ReflectionMethod(VariableExpenseInvoice::class,'body'))->invoke($transport,$job);
$stored=Support::decode(OnecMapping::json($body))+[
    'Number'=>'TEST-142','DataVersion'=>'READ1','Posted'=>true,'DeletionMark'=>false,'СуммаДокумента'=>'16.43',
];
$transport->reportProgress(YakovlevTestProgress::recording(static function(array $event) use (&$events): void {
    $events[]=$event;
}));
try {
    $transport->rollback($job);
    throw new LogicException('Rollback must wait for readback.');
} catch (RuntimeException $error) {
    $last=end($events);
    expectProgress($error->getMessage()==='ONEC_SANDBOX_DELETE_READBACK' && $last['type']==='step-end' && $last['failed'],
        'An acknowledged deletion followed by a live document is a failed timed step.');
}
expectProgress($exchanges===['GET','POST','GET','DELETE','GET'],'Original invoice is checked, unposted, deleted and checked again.');
$events=$exchanges=[];
$allowDelete=true;
$transport->rollback($job);
expectProgress($exchanges===['GET','DELETE','GET'] && $stored===null
    && end($events)['result']==='1С подтвердила отсутствие счёта после удаления.',
    'A retry skips unposting and reports absence only after successful readback.');
$events=$exchanges=[];
$transport->rollback($job);
expectProgress($exchanges===['GET'] && end($events)['result']==='В 1С уже отсутствует.',
    'An absent invoice is distinguished from a new deletion.');
echo "Variable expense progress, counters, retry and confirmed invoice rollback OK\n";
