<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\Config;
use PDO;
use RuntimeException;

final class VariableExpensePrimary
{
    public const SAVE='invoice.variable-primary-save';
    public const FACT='rental_variable_expense_part_two_evidence';

    public static function archive(PDO $db,array $rule,string $month): array
    {
        if ($month!==VariableExpenses::MONTH || !in_array($rule['provider'],['mosenergo','ecotechprom'],true)) return [];
        $electricity=$rule['provider']==='mosenergo';
        $filter=$electricity?'x.account_display=?':"LOWER(CONCAT_WS(' ',x.sender,d.title)) LIKE ?";
        $query=$db->prepare("SELECT f.id,f.sha256,f.private_path,d.number,d.document_date,d.title
            FROM external_files f JOIN external_documents d ON d.id=f.document_id
            LEFT JOIN external_document_details x ON x.document_id=d.id
            WHERE f.mime='application/pdf' AND f.provenance IN ('native','original') AND d.provider=? AND $filter
              AND d.document_date BETWEEN ? AND ?
            ORDER BY d.document_date DESC,d.number,f.id LIMIT 100");
        $query->execute([$electricity?'mosenergo':'diadoc',$electricity?$rule['key']:'%экотехпром%',
            $month.'-01',(new \DateTimeImmutable($month.'-01'))->modify('+2 months -1 day')->format('Y-m-d')]);
        return array_column($query->fetchAll(),null,'id');
    }

    public static function save(PDO $db,array $actor,array $input): array
    {
        VariableExpenseRules::requireManage($actor);
        $month=(string)($input['month'] ?? '');
        if ($month!==VariableExpenses::MONTH || ($input['type'] ?? null)!==VariableExpenseScope::Second->value) {
            throw new RuntimeException('Выберите ноябрьский расчёт второй части.',422);
        }
        $id=(string)($input['rule'] ?? '');
        $current=VariableExpenseRules::read($db,$month);
        $rule=$current['rules'][$id] ?? [];
        if (!$rule || $rule['mode']==='excluded' || (string)$current['version']!==($input['version'] ?? null)) {
            throw new RuntimeException('Правило изменилось. Откройте настройки заново.',409);
        }
        $pdf=(string)($input['pdf'] ?? '');
        $file=self::archive($db,$rule,$month)[$pdf] ?? null;
        $reference=DirectoryDetails::text($input,'primary_reference',600);
        if (!$file || !$reference || ($input['confirmed_period'] ?? '')!=='1') {
            throw new RuntimeException('Выберите оригинал и подтвердите расчётный период по документу.',422);
        }
        Config::store()->verifiedPath($file['private_path'],$file['sha256']);
        $source=VariableExpensePartTwo::sourceId($rule);
        $state=UpdEvidence::fact($db,self::FACT,$month);
        $previous=$state['documents'][$source] ?? [];
        if ((string)($previous['version'] ?? 0)!==($input['source_version'] ?? null)) {
            throw new RuntimeException('Основание уже изменилось. Обновите правило.',409);
        }
        $rows=self::rows(DirectoryDetails::text($input,'primary_rows',3500),$rule['provider']==='mosenergo'?6:2);
        $payable=DirectoryDetails::text($input,'primary_payable',24);
        if ($payable!=='') $payable=self::decimal($payable,2);
        $proof=['period'=>$month,'pdf'=>$pdf,'sha256'=>$file['sha256'],'reference'=>$reference,'rows'=>$rows,
            'payable'=>$payable!==''?$payable:null,'version'=>(int)($previous['version'] ?? 0)+1,
            'actor'=>(int)$actor['id'],'saved_at'=>date(DATE_ATOM)];
        $state['documents'][$source]=$proof;
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json),operative=1')->execute([self::FACT,$month,Importer::json($state)]);
        $message='Первичный документ за ноябрь подтверждён.';
        Service::event($db,$actor,self::SAVE,$message,metadata:['month'=>$month,'source'=>$source,'before'=>$previous,'after'=>$proof]);
        return ['message'=>$message];
    }

    private static function rows(string $text,int $rateScale): array
    {
        $parts=preg_split('/\R/u',trim($text),-1,PREG_SPLIT_NO_EMPTY);
        if (!$parts || count($parts)>20) throw new RuntimeException('Укажите строки начислений из первичного документа.',422);
        $rows=[];
        foreach ($parts as $part) {
            $columns=preg_split('/\h+/u',trim($part));
            if (count($columns)!==4) throw new RuntimeException('В каждой строке укажите объём, тариф, начисление и корректировку.',422);
            $quantity=self::decimal($columns[0],6);
            $rate=self::decimal($columns[1],$rateScale);
            $amount=self::decimal($columns[2],2);
            $correction=self::decimal($columns[3],2,true);
            if (bccomp($rate,'0',$rateScale)<=0 || bccomp($quantity,'0',6)<=0
                || bcadd(bcmul($quantity,$rate,6+$rateScale),'0.005',2)!==$amount) {
                throw new RuntimeException('Объём, тариф и начисление строки должны сходиться до копейки.',422);
            }
            $rows[]=compact('quantity','rate','amount','correction');
        }
        return $rows;
    }

    private static function decimal(string $value,int $scale,bool $signed=false): string
    {
        $value=str_replace(',','.',$value);
        if (!preg_match('/^'.($signed?'-?':'').'\d{1,12}(?:\.\d{1,'.$scale.'})?$/D',$value)) {
            throw new RuntimeException('Проверьте точность числа в первичном документе.',422);
        }
        return bcadd($value,'0',$scale);
    }
}
