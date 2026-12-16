<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\VariableExpensesPage;

function expectProgress(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

$progress=new ReflectionMethod(VariableExpensesPage::class,'operationProgress');
$clock=time()-20;
$batch=[
    'key'=>'current','requested'=>$clock,'rollback'=>false,'targets'=>[1,2,3],
    'jobs'=>[
        1=>['number'=>'127','state'=>'complete','progress'=>['batch'=>'current',
            'started_at'=>1000*$clock+1500,'events'=>[['type'=>'step-end','elapsedMs'=>3800]]]],
        2=>['number'=>'142','state'=>'running','progress'=>['batch'=>'current',
            'started_at'=>1000*$clock+5400,'events'=>[['type'=>'step','elapsedMs'=>400]]]],
        3=>['number'=>'143','state'=>'complete','progress'=>['batch'=>'previous',
            'started_at'=>1000*$clock-5000,'events'=>[['type'=>'step-end','elapsedMs'=>800]]]],
    ],
];
$live=$progress->invoke(null,$batch,true);
expectProgress($live['summary'] && $live['running'] && $live['elapsedMs']>=20000
    && $live['message']==='Обработано 1 из 3 · в работе договор № 142','The timer includes the full queue and ignores old receipts.');
expectProgress(count($live['events'])===3 && $live['events'][1]['durationMs']===3800
    && $live['events'][2]['elapsedMs']===5400,'The queue shows a timed row for each started contract.');

$batch['jobs'][2]['state']='failed';
$batch['jobs'][2]['progress']['events'][]=['type'=>'step-end','elapsedMs'=>9000];
$batch['jobs'][3]['state']='queued';
$stopped=$progress->invoke(null,$batch,false);
expectProgress(!$stopped['running'] && $stopped['failed'] && $stopped['elapsedMs']===14400
    && $stopped['events'][3]['failed'] && $stopped['message']==='Обработано 2 из 3 · ошибок 1',
    'The timer freezes at the last recorded step and distinguishes failures and pending contracts.');

$single=$progress->invoke(null,['key'=>'upd','requested'=>$clock,'targets'=>['invoice'],
    'jobs'=>['invoice'=>['contract_number'=>'142','state'=>'failed','error'=>'Сбой 1С',
        'progress'=>['batch'=>'upd','started_at'=>1000*$clock,'events'=>[['elapsedMs'=>24011]]]]]],false,true);
expectProgress($single['title']==='Выпуск УПД · договор № 142' && $single['message']==='Сбой 1С'
    && $single['elapsedMs']===24011 && $single['failed'],
    'A single UPD retains its exact timing and error.');
echo "Variable expense progress OK\n";
