<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\DB;
use Modules\Integrations\Config;
use PDO;
use RuntimeException;

/** ERP cost allocation with the current 1C invoice, payment and closing evidence. */
final class VariableExpenseAnalytics
{
    private const ZERO='0.00';
    private const PARTS=[
        'variable-expenses-part-one'=>VariableExpenseScope::First,
        'variable-expenses-part-two'=>VariableExpenseScope::Second,
    ];
    private const ALLOCATION_FIELDS=['reimbursable','noncompensated','allocated_charges','without_compensation'];

    public function __construct(private PDO $db,private OnecReports $onec) {}

    public static function parameters(): array
    {
        return ['month'=>['default'=>VariableExpenses::MONTH,'values'=>[VariableExpenses::MONTH]],
            'source_basis'=>['default'=>'erp','values'=>['erp']],
            'amount_basis'=>['default'=>'net','values'=>['gross','net']]];
    }

    public static function generatePart(string $today,array $parameters,VariableExpenseScope $scope): array
    {
        $db=DB::pdo();
        $report=new self($db,new OnecReports($db,Config::store()));
        return $report->part($parameters['month'],$today,$parameters['amount_basis']??'gross',$scope)['data'];
    }

    public static function generateCombined(string $today,array $parameters,array $actor): array
    {
        $db=DB::pdo();
        $report=new self($db,new OnecReports($db,Config::store()));
        $month=$parameters['month'];
        $basis=$parameters['amount_basis'];
        self::assertMonth($month);
        $invoices=$report->onec->expenseParts($month,$today,$basis,[1,2]);
        $parts=[];
        foreach (self::PARTS as $id=>$scope) {
            $parts[$id]=$report->part($month,$today,$basis,$scope,$invoices[self::partNumber($scope)]);
        }
        return self::combine($parts)+['available_months'=>self::parameters()['month']['values']];
    }

    private static function assertMonth(string $month): void
    {
        if ($month!==VariableExpenses::MONTH) throw new RuntimeException('Расчёт ERP пока доступен только за ноябрь 2026 года.',422);
    }

    private static function partNumber(VariableExpenseScope $scope): int
    {
        return $scope===VariableExpenseScope::First?1:2;
    }

    private function part(string $month,string $today,string $basis,VariableExpenseScope $scope,?array $data=null): array
    {
        self::assertMonth($month);
        $part=self::partNumber($scope);
        $data??=$this->onec->expenses($month,$today,$basis,$part);
        $registry=VariableExpenses::registry($this->db,$month,$scope);
        $erp=VariableExpenseReport::read($this->db,$registry,VariableExpenseIssue::current($this->db,$scope),$today,readBank:false);
        $receipts=$registry['supplierSources']??array_merge(...array_map(static fn(array $room): array=>array_values($room['sources']),array_values($registry['rooms'])));
        $missing=array_values(array_filter($data['missing_sources'],static fn(string $note):bool=>
            !str_starts_with($note,'В 1С не подтверждены первичные начисления поставщиков')
            && !str_starts_with($note,'В документах счета 1С нет подтверждённой индивидуальной даты оплаты.')));
        $posted=[];
        foreach ($data['rows'] as $row) $posted[$row['invoice']['reference']]=$row;
        $rows=[];
        foreach ($erp['rows'] as $entry) {
            $candidate=$entry['invoice'];
            $ref=$candidate['reference']??null;
            $confirmed=$candidate['state']==='posted' && $ref!==null && isset($posted[$ref]);
            $toBill=$entry['to_bill'];
            if ($candidate['state']==='posted' && !$confirmed) $toBill=null;
            $calculation=[
                'expense_part'=>$part,'contract_number'=>$entry['contract']['number'],'tenant'=>$entry['contract']['tenant'],
                'rooms'=>array_map(static fn(string $name,array $room): array=>['name'=>$name,'rented_days'=>array_values($room['days']??[])],
                    array_keys($entry['rooms']),array_values($entry['rooms'])),
                'reimbursable'=>$entry['reimbursable'],'to_bill'=>$basis==='net' && $toBill!==self::ZERO?null:$toBill,
                'difference'=>$confirmed?$entry['difference']:null,
            ];
            if ($confirmed) {
                $row=array_replace($posted[$ref],$calculation);
                $row['invoice']['delivery']=$candidate['delivery'];
                unset($posted[$ref]);
            } else {
                $state=$candidate['state']==='posted'?'review':$candidate['state'];
                $row=$calculation+['invoice'=>['number'=>$candidate['number'],'date'=>$candidate['date'],'state'=>$state,
                    'reference'=>null,'delivery'=>$candidate['delivery'],'amount'=>null,'vat'=>null,'amount_before_vat'=>null],
                    'paid'=>null,'balance'=>null,'collection_status'=>null,'payment_status'=>null,'overdue_from'=>null,
                    'amounts_with_vat'=>['paid'=>null,'balance'=>null],'closing_documents'=>null];
                if ($state==='review') $missing[]='Есть позиция ERP без однозначно подтверждённого действующего счёта этой части в 1С.';
            }
            $rows[]=$row;
        }
        if ($posted) $missing[]='Есть действующий счёт 1С без подтверждённой привязки к расчёту ERP.';
        foreach ($posted as $row) $rows[]=$row+['expense_part'=>$part];
        $data['rows']=$rows;
        $data['source_basis']='erp';
        $data['missing_sources']=$missing;
        $data['suppliers']=$erp['providers'];
        $data['supplier_totals']=self::supplierSummary($data['suppliers']);
        $data['incomplete']['suppliers']=$erp['incomplete']['suppliers'];
        $data['incomplete']['reimbursable']=$erp['incomplete']['reimbursable'];
        $data['known']['reimbursable']=$erp['known']['reimbursable'];
        $data['totals']['reimbursable']=$erp['incomplete']['reimbursable']?null:$erp['totals']['reimbursable'];
        $data['totals']['noncompensated']=$erp['noncompensated'];
        $data['totals']['allocated_charges']=self::add($data['totals']['reimbursable'],$data['totals']['noncompensated']);
        self::calculationTotals($data);
        self::refreshCollections($data,applyDates:true);
        $data['missing_sources']=array_values(array_unique($data['missing_sources']));
        return ['data'=>$data,'receipts'=>$receipts];
    }

    private static function add(?string $a,?string $b): ?string
    {
        return $a===null || $b===null?null:bcadd($a,$b,2);
    }

    private static function supplierSummary(array $suppliers): array
    {
        $summary=VariableExpenseReport::supplierSummary($suppliers);
        if (!$summary['expected'] || $summary['missing']) foreach (['charged','adjustment','net','positive_adjustments','negative_adjustments'] as $key) $summary[$key]=null;
        if (!$summary['expected'] || $summary['payable_missing']) $summary['payable']=null;
        return $summary;
    }

    private static function calculationTotals(array &$data): void
    {
        $totals=&$data['totals'];
        $supplier=$data['supplier_totals'];
        $totals['current_charges']=$supplier['charged'];
        $totals['positive_adjustments']=$supplier['positive_adjustments'];
        $totals['negative_adjustments']=$supplier['negative_adjustments'];
        $totals['without_compensation']=$totals['allocated_charges']!==null && $totals['posted_before_vat']!==null
            ? bcsub($totals['allocated_charges'],$totals['posted_before_vat'],2):null;
        $values=array_column($data['rows'],'to_bill');
        $data['known']['to_bill']=count(array_filter($values,static fn(?string $value):bool=>$value!==null));
        $data['incomplete']['to_bill']=count($values)-$data['known']['to_bill'];
        $totals['to_bill']=array_reduce($values,self::add(...),self::ZERO);
        if ($data['incomplete']['suppliers']) $data['missing_sources'][]='Начисления поставщиков ERP доступны частично.';
        if ($data['incomplete']['to_bill']) $data['missing_sources'][]='Часть сумм к выставлению в выбранном представлении требует подтверждения ERP.';
    }

    private static function refreshCollections(array &$data,bool $applyDates=false): void
    {
        $data['overdue_business_days']=VariableExpenseReport::OVERDUE_WORKDAYS;
        $paidAmount=$data['totals']['paid'];
        $collections=['paid'=>['invoice_count'=>0,'amount'=>$paidAmount,'fully_paid_amount'=>self::ZERO],
            'waiting'=>['invoice_count'=>0,'amount'=>self::ZERO],'overdue'=>['invoice_count'=>0,'amount'=>self::ZERO],
            'review'=>['invoice_count'=>0,'known_balance'=>self::ZERO,'unknown_balance_count'=>0]];
        $issued=0;
        $dates=[];
        foreach ($data['rows'] as &$row) {
            if ($row['invoice']['state']!=='posted') continue;
            $issued++;
            if ($applyDates) {
                $date=$row['invoice']['date'];
                if (!array_key_exists($date,$dates)) $dates[$date]=PaymentDayCalendar::reportingAfter($date,$data['overdue_business_days']);
                $row['overdue_from']=$dates[$date];
                if ($row['collection_status']==='waiting' && $data['payment_as_of']!==null) {
                    if ($row['overdue_from']===null) $row['collection_status']='review';
                    elseif ($data['payment_as_of']>=$row['overdue_from']) $row['collection_status']='overdue';
                }
            }
            $state=$row['collection_status'];
            $collections[$state]['invoice_count']++;
            if ($state==='paid') $collections[$state]['fully_paid_amount']=self::add($collections[$state]['fully_paid_amount'],$row['paid']);
            elseif ($state==='review') {
                if ($row['balance']===null) $collections[$state]['unknown_balance_count']++;
                else $collections[$state]['known_balance']=self::add($collections[$state]['known_balance'],$row['balance']);
            } else {
                $collections[$state]['amount']=self::add($collections[$state]['amount'],$row['balance']);
            }
        }
        unset($row);
        if (in_array(null,$dates,true)) $data['missing_sources'][]='Производственный календарь не покрывает срок части выставленных счетов.';
        if (!$data['invoices_complete']) foreach ($collections as &$section) $section=array_fill_keys(array_keys($section),null);
        $data['collections']=$collections;
        $data['invoice_count']=$data['invoices_complete']?$issued:null;
    }

    /** The caller reads both parts in the same API transaction. */
    public static function combine(array $parts): array
    {
        $a=$parts['variable-expenses-part-one']['data'];
        $b=$parts['variable-expenses-part-two']['data'];
        $data=$a;
        $data['parts']=[];
        foreach ($parts as $id=>$part) $data['parts'][$id]=array_intersect_key($part['data'],array_fill_keys(
            ['totals','collections','invoices_complete','invoice_count','closing_documents'],true));
        $data['rows']=[];
        $seen=[];
        $duplicate=false;
        foreach (array_merge($a['rows'],$b['rows']) as $row) {
            $ref=$row['invoice']['reference'];
            if ($ref!==null && isset($seen[$ref])) {
                $duplicate=true;
                continue;
            }
            if ($ref!==null) $seen[$ref]=true;
            $data['rows'][]=$row;
        }
        $data['invoices_complete']=$a['invoices_complete'] && $b['invoices_complete'] && !$duplicate;
        $data['ambiguous_part_count']=max($a['ambiguous_part_count'],$b['ambiguous_part_count']);
        $data['missing_sources']=array_merge($a['missing_sources'],$b['missing_sources']);
        foreach ($a['totals'] as $key=>$value) {
            if (is_array($value)) {
                foreach ($value as $field=>$amount) $data['totals'][$key][$field]=self::add($amount,$b['totals'][$key][$field]);
            } else $data['totals'][$key]=self::add($value,$b['totals'][$key]);
        }
        foreach (['known','incomplete'] as $group) foreach ($a[$group] as $key=>$value) $data[$group][$key]=$value+$b[$group][$key];
        $receipts=[];
        $documents=[];
        $overlap=$inconsistent=false;
        foreach ($parts as $part) foreach ($part['receipts'] as $receipt) {
            $identity=$receipt['document']??null;
            if ($identity!==null && isset($documents[$identity])) {
                $overlap=true;
                $previous=$documents[$identity];
                foreach (['provider','amount','adjustment','payable'] as $key) {
                    if ($previous[$key]!==$receipt[$key]) $inconsistent=true;
                }
                continue;
            }
            if ($identity!==null) $documents[$identity]=$receipt;
            $receipts[]=$receipt;
        }
        $data['suppliers']=VariableExpenseReport::supplierTotals([['sources'=>$receipts]]);
        $data['supplier_totals']=self::supplierSummary($data['suppliers']);
        if ($inconsistent) {
            foreach (['charged','adjustment','net','payable','positive_adjustments','negative_adjustments'] as $key) $data['supplier_totals'][$key]=null;
            $data['suppliers']=[];
        }
        if ($overlap) {
            foreach (self::ALLOCATION_FIELDS as $key) $data['totals'][$key]=null;
            $data['missing_sources'][]='Части используют общую квитанцию. Она учтена один раз, общее распределение требует сверки.';
        }
        if ($duplicate) {
            foreach (['posted','posted_before_vat','posted_vat','paid','balance'] as $key) $data['totals'][$key]=null;
            $data['totals']['amounts_with_vat']=array_fill_keys(['posted','paid','balance'],null);
            $data['missing_sources'][]='Счёт связан с обеими частями. Общий денежный итог счетов требует уточнения.';
        }
        self::calculationTotals($data);
        self::refreshCollections($data);
        $postedRows=array_values(array_filter($data['rows'],static fn(array $row):bool=>$row['invoice']['state']==='posted'));
        $closingComplete=$data['invoices_complete'] && $a['closing_documents']['confirmed_count']!==null && $b['closing_documents']['confirmed_count']!==null;
        $data['closing_documents']=OnecClosingDocuments::summary($postedRows,$closingComplete);
        $data['missing_sources']=array_values(array_unique($data['missing_sources']));
        return $data;
    }
}
