<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth,DB};
use Modules\Integrations\{OnecMapping,Support,YakovlevClosingDocuments,YakovlevDiadocApi,YakovlevSandbox,YakovlevTestProgress};
use PDO;
use RuntimeException;

final class VariableExpenseUpd
{
    public const START='invoice.variable-upd-start';
    public const RESUME='invoice.variable-upd-resume';
    public const ROLLBACK='invoice.variable-upd-rollback';
    public const ACTIONS=[self::START,self::RESUME,self::ROLLBACK];
    private const FACT='rental_variable_expense_upd';
    private const INDIVIDUALS=['113','154-Ф'];

    public static function current(PDO $db,VariableExpenseScope $scope=VariableExpenseScope::First): array
    {
        return UpdEvidence::fact($db,$scope->namespace(self::FACT),VariableExpenses::MONTH);
    }

    public static function eligible(array $invoice): bool
    {
        return isset($invoice['invoice']['number'],$invoice['data'],$invoice['key'])
            && ($invoice['state'] ?? '')!=='rolled_back'
            && !self::individualContract((string)$invoice['number'])
            && ($invoice['payer']['party_type'] ?? '')!=='person';
    }

    public static function individualContract(string $number): bool
    {
        return in_array($number,self::INDIVIDUALS,true);
    }

    public static function selection(array $invoices,array $jobs,string $mode,int $party=0): array
    {
        $ready=array_filter($invoices,static fn(array $invoice): bool=>
            self::eligible($invoice) && (!isset($jobs[$invoice['key']]) || $jobs[$invoice['key']]['state']==='rolled_back'));
        if ($mode==='mass') return $ready;
        if ($mode==='one') return array_filter($ready,static fn(array $invoice): bool=>(int)$invoice['party']===$party);
        if ($mode!=='five') throw new RuntimeException('Выберите способ выпуска УПД.',422);
        $parties=array_slice(array_unique(array_column($ready,'party')),0,5);
        return count($parties)===5 ? array_filter($ready,static fn(array $invoice): bool=>in_array($invoice['party'],$parties,true)) : [];
    }

    public static function rollbackOptions(array $batch): array
    {
        return array_filter($batch['jobs'] ?? [],static fn(array $job): bool=>
            isset($job['case']) && $job['state']!=='rolled_back');
    }

    public static function resumeTargets(array $invoices,array $jobs): array
    {
        $targets=[];
        foreach ($invoices as $invoice) {
            $key=$invoice['key'] ?? '';
            $job=$jobs[$key] ?? [];
            if (self::eligible($invoice) && $job && empty($job['rollback'])
                && !in_array($job['state'],['complete','rolled_back'],true)) $targets[]=$key;
        }
        return $targets;
    }

    public static function assertCanUndoInvoices(PDO $db,array $invoices,array $targets,VariableExpenseScope $scope=VariableExpenseScope::First): void
    {
        $jobs=self::current($db,$scope)['jobs'] ?? [];
        foreach ($targets as $id) {
            $job=$jobs[$invoices[$id]['key'] ?? ''] ?? [];
            if (isset($job['case']) && $job['state']!=='rolled_back') {
                throw new RuntimeException('К счёту привязан УПД. Сначала откатите его в окне «Выпуск УПД».',409);
            }
        }
    }

    public static function reserve(PDO $db,array $actor,string $action,array $input): array
    {
        $scope=VariableExpenseScope::fromInput($input['type'] ?? null);
        $settings=YakovlevSandbox::expenseSettings($scope);
        if (($input['month'] ?? null)!==VariableExpenses::MONTH || !$settings || isset($settings['trial_contract'])) {
            throw new RuntimeException('Выпуск УПД за этот месяц пока недоступен.',409);
        }
        $source=VariableExpenseIssue::current($db,$scope);
        $batch=self::current($db,$scope);
        if (VariableExpenseIssue::operationsBusy($db)) {
            throw new RuntimeException('Выпуск или откат уже выполняется.',409);
        }
        if (($input['batch'] ?? '')!==($batch['key'] ?? '')) {
            throw new RuntimeException('Очередь уже изменилась. Откройте выпуск УПД заново.',409);
        }
        $invoices=array_intersect_key($source['jobs'] ?? [],$settings['billing']);
        $jobs=$batch['jobs'] ?? [];
        $targets=[];
        if ($action===self::START) {
            foreach (self::selection($invoices,$jobs,(string)($input['mode'] ?? ''),(int)($input['party'] ?? 0)) as $id=>$invoice) {
                $key=$invoice['key'];
                if (isset($jobs[$key])) {
                    $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
                        ->execute([$scope->namespace(self::FACT.'_history'),$jobs[$key]['operation'],Importer::json($jobs[$key]+['source'=>$key])]);
                }
                $jobs[$key]=['state'=>'queued','contract_number'=>$invoice['number'],'expense_contract'=>$id,
                    'date'=>self::closingDate($invoice['room_days'] ?? []),'month'=>VariableExpenses::MONTH,
                    'sale'=>Support::uuid(),'upd'=>Support::uuid(),'operation'=>Support::uuid(),
                    'manual_pdf'=>($invoice['manual_pdf'] ?? false) || (string)$invoice['number']==='164','type'=>$scope->value];
                $targets[]=$key;
            }
        } elseif ($action===self::ROLLBACK) {
            $options=self::rollbackOptions($batch);
            $selected=$input['upd_targets'] ?? [];
            if (!is_array($selected) || !$selected) throw new RuntimeException('Выберите УПД для отката.',422);
            foreach ($selected as $target) {
                if (!is_string($target) || !isset($options[$target])) {
                    throw new RuntimeException('Список УПД изменился. Откройте откат заново.',409);
                }
                $jobs[$target]['rollback']=true;
            }
            $targets=array_values(array_unique($selected));
        } else {
            $targets=self::resumeTargets($invoices,$jobs);
        }
        if (!$targets) throw new RuntimeException('Для выбранного режима нет выставленных счетов с доступным выпуском УПД.',409);
        $key=Support::uuid();
        self::write($db,['key'=>$key,'state'=>'starting','requested'=>time(),'requested_ms'=>(int)(microtime(true)*1000),
            'actor'=>(int)$actor['id'],
            'auth_version'=>(int)$actor['auth_version'],'jobs'=>$jobs,'targets'=>$targets,'rollback'=>$action===self::ROLLBACK,'type'=>$scope->value]);
        $message=$action===self::ROLLBACK ? 'Откат УПД запущен.' : 'Выпуск УПД запущен.';
        Service::event($db,$actor,$action,$message,metadata:['batch'=>$key,'type'=>$scope->value,'month'=>VariableExpenses::MONTH,'contracts'=>array_column(
            array_intersect_key($jobs,array_fill_keys($targets,true)),'expense_contract')]);
        return ['batch'=>$key,'message'=>$message];
    }

    public static function closingDate(array $roomDays): string
    {
        $day=max([0,...array_merge(...array_values($roomDays))]);
        if (!is_int($day) || $day<1 || $day>30) throw new RuntimeException('В выпущенном счёте не подтверждён период аренды.',409);
        return sprintf('%s-%02d',VariableExpenses::MONTH,$day);
    }

    public static function basis(array $source,?array $saved=null): array
    {
        if (($source['СуммаВключаетНДС'] ?? null)!==false || empty($source['Товары'])) {
            throw new RuntimeException('1С не подтвердила состав услуг и режим НДС в счёте.',409);
        }
        $tax='0.00';
        $gross='0.00';
        $lines=[];
        foreach ($source['Товары'] as $row) {
            if (($row['СтавкаНДС'] ?? null)!=='НДС5') throw new RuntimeException('Проверьте ставку НДС в счёте 1С.',409);
            $net=bcadd((string)$row['Сумма'],'0',2);
            $vat=bcadd((string)$row['СуммаНДС'],'0',2);
            $amount=bcadd($net,$vat,2);
            $tax=bcadd($tax,$vat,2);
            $gross=bcadd($gross,$amount,2);
            $lines[]=['item'=>OnecMapping::guid($row['Номенклатура']),'description'=>$row['Содержание'],
                'quantity'=>(string)$row['Количество'],'price'=>(string)$row['Цена'],'net'=>$net,'tax'=>$vat,'gross'=>$amount];
        }
        if (bccomp($gross,(string)$source['СуммаДокумента'],2)!==0) throw new RuntimeException('Итог строк не совпал с итогом счёта 1С.',409);
        $basis=['ref'=>OnecMapping::guid($source['Ref_Key']),'party'=>OnecMapping::guid($source['Контрагент_Key']),
            'contract'=>OnecMapping::guid($source['ДоговорКонтрагента_Key']),'month'=>VariableExpenses::MONTH,
            'includesTax'=>false,'amount'=>$gross,'tax'=>$tax,'lines'=>$lines];
        if ($saved!==null && Importer::canonicalJson($saved)!==Importer::canonicalJson($basis)) {
            throw new RuntimeException('Строки счёта изменились. Сверьте УПД.',409);
        }
        return $basis;
    }

    public static function work(string $key,VariableExpenseScope $scope=VariableExpenseScope::First): void
    {
        $db=DB::pdo();
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([VariableExpenseIssue::LOCK]);
        if (!(int)$lock->fetchColumn()) return;
        try {
            $batch=self::current($db,$scope);
            if (($batch['key'] ?? '')!==$key || !in_array($batch['state'],['starting','running'],true)) return;
            $_SESSION=['user_id'=>$batch['actor'],'auth_version'=>$batch['auth_version']];
            $batch['state']='running';
            self::write($db,$batch);
            try {
                $settings=YakovlevSandbox::expenseSettings($scope);
                if (!$settings || isset($settings['trial_contract'])) throw new RuntimeException('Выпуск УПД пока недоступен.',409);
                $invoices=array_intersect_key(VariableExpenseIssue::current($db,$scope)['jobs'] ?? [],$settings['billing']);
                $transport=empty($batch['rollback']) ? new VariableExpenseInvoice($db,$settings,$batch['actor']) : null;
                foreach ($batch['targets'] as $source) {
                    RegularInvoice::requireAccess(2);
                    Auth::requirePermission('rental.read');
                    self::process($db,$batch,$source,$invoices,$settings,$transport);
                }
                $batch['state']='finished';
            } catch (\Throwable $error) {
                $batch['state']='paused';
                $batch['notice']=VariableExpenseIssue::error($error,true);
            }
            $batch['finished_ms']=(int)(microtime(true)*1000);
            self::write($db,$batch);
        } finally {
            unset($_SESSION);
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([VariableExpenseIssue::LOCK]);
        }
    }

    private static function process(PDO $db,array &$batch,string $source,array $invoices,array $settings,?VariableExpenseInvoice $transport): void
    {
        $job=$batch['jobs'][$source];
        $rollback=!empty($batch['rollback']);
        if ($job['state']===($rollback ? 'rolled_back' : 'complete')) return;
        $invoice=$invoices[$job['expense_contract']] ?? [];
        $save=static function()use($db,&$batch,&$job,$source):void {
            $batch['jobs'][$source]=$job;
            self::write($db,$batch);
        };
        $job['state']='running';
        $job['progress']=['batch'=>$batch['key'],'started_at'=>(int)(microtime(true)*1000),'events'=>[]];
        unset($job['error'],$job['stage']);
        $save();
        $progress=YakovlevTestProgress::recording(static function(array $event)use(&$job,$save):void {
            if ($event['type']==='heartbeat') return;
            $job['progress']['events'][]=$event;
            $save();
        });
        try {
            $job['actor']=$batch['actor'];
            $persist=static function(array $state)use(&$job,$save):void {
                $job=$state;
                $save();
            };
            if ($rollback) {
                self::documents($job,$progress)->rollback($job,$persist);
                return;
            }
            if (!self::eligible($invoice) || $invoice['key']!==$source
                || (DirectoryDetails::read($db,'parties',(int)$invoice['party'])['party_type'] ?? '')==='person') {
                throw new RuntimeException('УПД требует действующего счёта 1С на организацию.',409);
            }
            $transport->reportProgress($progress);
            $row=$progress->measure('Сверка проведённого счёта № '.$invoice['invoice']['number'].' в 1С',
                fn()=>$transport->updSource($invoice));
            $job['basis']=self::basis($row,$job['basis'] ?? null);
            $documents=self::documents($job,$progress);
            if (!isset($job['case'])) {
                $contracts=array_values($settings['contracts'] ?? []);
                foreach ($invoices as $other) {
                    if (self::eligible($other)) $contracts[]=$other['data']['contract']['key'];
                }
                $job['case']=$documents->prepareExpense($job,$row,(int)$invoice['party'],$invoice['payee'],$contracts);
                $save();
            }
            $documents->issue($job,[],$persist);
            $job['result']=$job['state'];
            $job['state']='complete';
        } catch (\Throwable $error) {
            $job['state']='failed';
            $job['error']=VariableExpenseIssue::error($error,true);
        }
        $save();
    }

    private static function documents(array $job,YakovlevTestProgress $progress): YakovlevClosingDocuments
    {
        $client=YakovlevSandbox::configuredExpenseUpd($job);
        $client->reportProgress($progress);
        return new YakovlevClosingDocuments($client,
            fn(string $month,\Closure $work)=>YakovlevDiadocApi::expenseUpd($job['expense_contract'],$month,$work,$progress,VariableExpenseScope::fromInput($job['type'] ?? null)),$progress);
    }

    private static function write(PDO $db,array $batch): void
    {
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')
            ->execute([VariableExpenseScope::fromInput($batch['type'] ?? null)->namespace(self::FACT),VariableExpenses::MONTH,Importer::json($batch)]);
    }
}
