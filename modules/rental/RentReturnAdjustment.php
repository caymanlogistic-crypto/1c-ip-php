<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\Audit;
use PDO;
use RuntimeException;

/** An explicit credit in a signed agreement changes the financial calculation only. */
final class RentReturnAdjustment
{
    private const FACT='rental_rent_reduction';

    public static function record(PDO $db,array $actor,array $invoice,string $month,array $input): array
    {
        UpdAmountDecision::requireAccess();
        if (PHP_SAPI!=='cli' || !$db->inTransaction()) throw new RuntimeException('Нужна учётная команда перерасчёта.',403);
        $id=(int)$invoice['contract_id'];
        $contract=Service::get($db,'contracts',$id);
        $doc=Service::get($db,'rental_documents',(int)$contract['servicing_document_id']);
        $file=Evidence::findLatest($db,'document',(int)$doc['id'],'signed-addendum',(int)$doc['version']-1);
        $q=$db->prepare('SELECT o.name,h.object_id FROM rental_object_holds h JOIN rental_objects o ON o.id=h.object_id
            WHERE h.document_id=? AND h.contract_id=? FOR UPDATE');
        $q->execute([$doc['id'],$id]);
        $holds=$q->fetchAll();
        $proof=$input['signed_reduction'];
        $required=['number','agreement_date','document_id','contract_id','signed_sha256','space','original',
            'rate_from','credit','net','vat','monthly'];
        if (!is_array($proof) || array_diff($required,array_keys($proof))) {
            throw new RuntimeException('Укажите подтверждённые реквизиты перерасчёта.',422);
        }
        if (!$file || $doc['status']!=='signed' || !$doc['applied'] || (int)$doc['contract_id']!==$id
            || $doc['number']!==$proof['number'] || $doc['document_date']!==$proof['agreement_date']
            || $doc['effective_date']!==$contract['servicing_effective_date']
            || (int)$doc['id']!==$proof['document_id'] || $id!==$proof['contract_id']
            || !hash_equals($file['sha256'],$proof['signed_sha256']) || count($holds)!==1
            || $holds[0]['name']!==$proof['space'] || $invoice['status']!=='active'
            || (int)$invoice['version']!==(int)$input['version'] || $invoice['amount']!==$proof['original']
            || $invoice['paid']!==$invoice['amount'] || $invoice['period']!==$month
            || UpdClosing::hasReservedInvoice($db,$month,(int)$invoice['id'])) {
            throw new RuntimeException('Сверьте подписанное ДС, исключённое место и исходный счёт.',409);
        }
        $fact=array_replace($proof,['month'=>$month,'effective'=>$doc['effective_date'],'object_id'=>(int)$holds[0]['object_id'],
            'invoice_id'=>(int)$invoice['id'],'invoice_number'=>$invoice['number'],'actor_id'=>(int)$actor['id'],
            'remaining'=>$doc['amount']]);
        self::periods($fact);
        $key=$id.':'.$month;
        if (UpdEvidence::fact($db,self::FACT,$key)) throw new RuntimeException('Перерасчёт за этот месяц уже учтён.',409);
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
            ->execute([self::FACT,$key,Importer::json($fact)]);
        Audit::record('rent.signed-credit','contract',$id,null,$fact);
        return ['message'=>'Начисление за месяц сверено с подписанным ДС.'];
    }

    public static function forMonth(PDO $db,array $contract,string $month): ?array
    {
        if (substr($contract['servicing_effective_date'] ?? '',0,7)!==$month || empty($contract['servicing_document_id'])) return null;
        $fact=UpdEvidence::fact($db,self::FACT,$contract['id'].':'.$month);
        if (!$fact) return null;
        $q=$db->prepare("SELECT 1 FROM rental_documents d JOIN rental_files f ON f.entity_type='document'
            AND f.entity_id=d.id AND f.kind='signed-addendum'
            WHERE d.id=? AND d.contract_id=? AND d.number=? AND d.applied=1 AND d.status='signed'
            AND d.document_date=? AND d.effective_date=? AND d.amount=? AND f.sha256=?");
        $q->execute([$contract['servicing_document_id'],$contract['id'],$fact['number'],$fact['agreement_date'],
            $fact['effective'],$fact['remaining'],$fact['signed_sha256']]);
        if (!$q->fetchColumn() || $fact['document_id']!==(int)$contract['servicing_document_id']
            || $fact['month']!==$month || $fact['contract_id']!==(int)$contract['id']
            || $fact['effective']!==$contract['servicing_effective_date'] || $fact['remaining']!==$contract['amount']) {
            throw new RuntimeException('Основание перерасчёта изменилось. Сверьте подписанное ДС.',409);
        }
        return $fact;
    }

    public static function forBilling(array $terms,array $fact): array
    {
        $prior=(new \DateTimeImmutable($fact['effective']))->modify('-1 day')->format('Y-m-d');
        $found=0;
        foreach ($terms as &$term) {
            if ((int)($term['object_id'] ?? 0)!==$fact['object_id'] || $term['superseded_on']!==$prior
                || bccomp($term['amount'],$fact['monthly'],2)!==0 || $term['end_date']<$fact['rate_from']) continue;
            $term['superseded_on']=(new \DateTimeImmutable($fact['rate_from']))->modify('-1 day')->format('Y-m-d');
            ++$found;
        }
        unset($term);
        if ($found!==1) throw new RuntimeException('Проверьте ставку исключённого места по ДС.',409);
        return $terms;
    }

    public static function applyToBasis(array $basis,array $reduction): array
    {
        $place=preg_quote($reduction['space'],'/');
        $matching=array_filter($basis['lines'],static fn(array $line): bool=>
            preg_match('/(?:машино[- ]?место|парковочное место)\s*'.$place.'(?!\d)(?![.,]\d)/iu',$line['description'])===1);
        $key=array_key_first($matching);
        $line=$matching[$key] ?? null;
        if ($basis['amount']!==$reduction['original'] || count($matching)!==1 || $line['gross']!==$reduction['monthly']
            || bccomp($line['quantity'],'1',8)!==0 || bccomp($line['net'],$reduction['net'],2)<=0
            || bccomp($line['tax'],$reduction['vat'],2)<0) {
            throw new RuntimeException('Строка возвращаемого места расходится с подписанным ДС.',409);
        }
        [$period]=self::periods($reduction);
        $line['net']=bcsub($line['net'],$reduction['net'],2);
        $line['tax']=bcsub($line['tax'],$reduction['vat'],2);
        $line['gross']=bcadd($line['net'],$line['tax'],2);
        $line['price']=$basis['includesTax'] ? $line['gross'] : $line['net'];
        $line['description']='Аренда машино-места '.$reduction['space'].' с '.Documents::dateText($period[0])
            .' по '.Documents::dateText($period[1]).' по ДС № '.$reduction['number'];
        $basis['lines'][$key]=$line;
        $basis['tax']=bcsub($basis['tax'],$reduction['vat'],2);
        $basis['amount']=bcsub($basis['amount'],$reduction['credit'],2);
        return $basis;
    }

    public static function periods(array $fact): array
    {
        [$first,$last]=InvoicePeriods::bounds($fact['month']);
        $from=Service::date($fact['rate_from']);
        $before=(new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        if ($from<=$first || $from>$last || $from<$fact['effective'] || $from<$fact['agreement_date']
            || !str_starts_with($fact['effective'],$fact['month'].'-') || bccomp($fact['monthly'],'0',2)<=0
            || bccomp($fact['vat'],'0',2)<0 || bccomp($fact['net'],'0',2)<=0
            || bcadd($fact['net'],$fact['vat'],2)!==$fact['credit'] || bccomp($fact['credit'],'0',2)<=0
            || bcadd($fact['remaining'],$fact['monthly'],2)!==$fact['original']) {
            throw new RuntimeException('Проверьте период и сумму уменьшения по ДС с НДС.',409);
        }
        $days=(int)substr($last,-2);
        $afterDays=$days-(int)substr($from,-2)+1;
        $reduction=bcadd(bcdiv(bcmul($fact['monthly'],(string)$afterDays,2),(string)$days,8),'0.005',2);
        if ($reduction!==$fact['credit']) throw new RuntimeException('Сумма по ДС расходится с периодом возврата.',409);
        $after=bcadd(bcdiv(bcmul($fact['remaining'],(string)$afterDays,2),(string)$days,8),'0.005',2);
        $total=bcsub($fact['original'],$fact['credit'],2);
        return [[$first,$before,bcsub($total,$after,2)],[$from,$last,$after]];
    }
}
