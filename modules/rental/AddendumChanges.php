<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;

final class AddendumChanges
{
    public static function baseline(PDO $db,array $contract): array
    {
        $read = $db->prepare('SELECT o.id object_id,o.name,o.type,t.start_date,t.end_date,t.amount
            FROM contract_objects co JOIN rental_objects o ON o.id=co.object_id
            LEFT JOIN contract_terms t ON t.id=(SELECT MAX(prev.id) FROM contract_terms prev
                WHERE prev.contract_id=co.contract_id AND prev.object_id=co.object_id)
            WHERE co.contract_id=? ORDER BY o.id');
        $read->execute([$contract['id']]);
        $terms = $read->fetchAll();
        return [
            'start_date'=>$contract['start_date'],
            'end_date'=>$contract['end_date'],
            'terms'=>self::indexed($terms,$db,'contract',(int)$contract['id']),
        ];
    }

    private static function indexed(array $terms,PDO $db,string $entity,int $id): array
    {
        $result = array_column($terms,null,'object_id');
        foreach (\App\BillingParts::terms($db,$entity,$id) as $part) {
            $part['name'] = PartTerms::label($part);
            $result[$part['target_key']] = $part;
        }
        return $result;
    }

    private static function predecessor(PDO $db,array $document,array $contract,array $source): ?array
    {
        if (isset($source['change_baseline'])) return $source['change_baseline'];
        if (!empty($document['base_hash']) && hash_equals($document['base_hash'],Evidence::documentBase($db,(int)$contract['id']))) {
            return self::baseline($db,$contract);
        }
        if (empty($document['applied']) || empty($document['effective_date'])) return null;

        // Applying a native addendum closes the outgoing term revision the day before it takes effect.
        // Imported rows or ambiguous predecessors do not prove a comparison.
        if (($source['entryMode'] ?? '')!=='current') return null;
        $read = $db->prepare('SELECT o.id object_id,o.name,o.type,t.start_date,t.end_date,t.amount
            FROM contract_terms t JOIN rental_objects o ON o.id=t.object_id
            WHERE t.contract_id=? AND t.superseded_on=DATE_SUB(?, INTERVAL 1 DAY)
                AND (t.effective_date IS NULL OR t.effective_date<?)
            ORDER BY o.id,t.id');
        $read->execute([$contract['id'],$document['effective_date'],$document['effective_date']]);
        $terms = $read->fetchAll();
        $indexed = array_column($terms,null,'object_id');
        if (!$terms || count($terms)!==count($indexed)) return null;
        return ['start_date'=>null,'end_date'=>null,'terms'=>$indexed,'physical_only'=>true];
    }

    public static function describe(PDO $db,array $document,array $contract): array
    {
        $source = Importer::decodeExact($document['source_json']);
        $before = self::predecessor($db,$document,$contract,$source);
        if ($before===null) return ['Прежние условия не подтверждены.'];
        $id = (int)$document['id'];
        $read = $db->prepare('SELECT o.id object_id,o.name,o.type,t.start_date,t.end_date,t.amount
            FROM document_terms t JOIN rental_objects o ON o.id=t.object_id WHERE t.document_id=? ORDER BY o.id');
        $read->execute([$id]);
        $terms = $read->fetchAll();
        $after = empty($before['physical_only'])
            ? self::indexed($terms,$db,'document',$id) : array_column($terms,null,'object_id');
        if (!$after) return ['Состав условий ДС не сохранён.'];

        $lines = [];
        if ($before['end_date'] && $document['end_date'] && $before['end_date']!==$document['end_date']) {
            $lines[] = ($document['end_date']>$before['end_date'] ? 'Срок продлён до ' : 'Новый срок до ')
                .Documents::dateText($document['end_date']);
        } elseif ($before['start_date'] && $document['start_date'] && $before['start_date']!==$document['start_date']) {
            $lines[] = 'Начало срока перенесено на '.Documents::dateText($document['start_date']);
        }
        foreach (array_diff_key($after,$before['terms']) as $row) $lines[] = 'Добавлено: '.$row['name'];
        foreach (array_diff_key($before['terms'],$after) as $row) $lines[] = 'Исключено: '.$row['name'];
        foreach (array_intersect_key($after,$before['terms']) as $key=>$row) {
            $prior = $before['terms'][$key];
            if ($prior['amount']!==null && $row['amount']!==null && bccomp($prior['amount'],$row['amount'],2)!==0) {
                $percent = $source['addendum_choice']['percent'] ?? '';
                $lines[] = $row['name'].' · '.Controller::money($prior['amount']).' → '.Controller::money($row['amount'])
                    .($percent!=='' && bccomp($row['amount'],$prior['amount'],2)>0 ? ' (+'.str_replace('.',',',(string)$percent).'%)' : '');
            }
            $usesGeneralTerm = $prior['start_date']===$before['start_date'] && $prior['end_date']===$before['end_date']
                && $row['start_date']===$document['start_date'] && $row['end_date']===$document['end_date'];
            if (!$usesGeneralTerm && ($prior['start_date']!==$row['start_date'] || $prior['end_date']!==$row['end_date'])) {
                $lines[] = $row['name'].' · срок '.Documents::dateText($row['start_date']).' — '.Documents::dateText($row['end_date']);
            }
        }
        return $lines ?: ['Срок, состав и ставки без изменений.'];
    }
}
