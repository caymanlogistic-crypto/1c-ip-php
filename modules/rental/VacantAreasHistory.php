<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;
use RuntimeException;

final class VacantAreasHistory
{
    private const NAMESPACE = 'vacant_areas_history';

    public static function read(PDO $db): array
    {
        $statement = $db->prepare('SELECT source_key,fact_json FROM rental_facts WHERE namespace=?');
        $statement->execute([self::NAMESPACE]);
        $history = [];
        foreach ($statement as $row) {
            $history[(int) $row['source_key']] = json_decode($row['fact_json'], true, 16, JSON_THROW_ON_ERROR);
        }
        return $history;
    }

    /** Verifies the pinned original facts before staging rates in a separate namespace. */
    public static function import(PDO $db, array $rows, bool $apply): array
    {
        $lock = $apply ? ' FOR UPDATE' : '';
        $occupant = $db->prepare("SELECT fact_json FROM rental_facts WHERE namespace='zero_point_data' AND source_key=?".$lock);
        $existing = $db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=?'.$lock);
        $save = $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,0)');
        $changes = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['object_id'] ?? null;
            if (!is_int($id) || $id <= 0 || isset($seen[$id])) {
                throw new RuntimeException('Некорректный объект или повтор в файле исторических ставок.');
            }
            $seen[$id] = true;
            $occupant->execute(['last_occupant:'.$id]);
            $original = $occupant->fetchColumn();
            if ($original === false) {
                throw new RuntimeException('Не найдена архивная запись об арендаторе объекта '.$id.'.');
            }
            $basis = json_decode($original, true, 16, JSON_THROW_ON_ERROR);
            $fact = self::verify($row, $basis);
            $existing->execute([self::NAMESPACE,(string) $id]);
            $stored = $existing->fetchColumn();
            if ($stored !== false) {
                if (ZeroPoint::digest(json_decode($stored, true, 16, JSON_THROW_ON_ERROR)) !== ZeroPoint::digest($fact)) {
                    throw new RuntimeException('Для объекта '.$id.' уже записана другая подтверждённая ставка.');
                }
                continue;
            }
            $changes[$id] = $fact;
        }
        if ($apply) {
            foreach ($changes as $id=>$fact) {
                $save->execute([self::NAMESPACE,(string) $id,ZeroPoint::json($fact)]);
            }
        }
        return ['checked'=>count($seen),'new'=>count($changes),'already_saved'=>count($seen)-count($changes),'applied'=>$apply];
    }

    private static function verify(array $row, array $basis): array
    {
        $occupantHash = ZeroPoint::digest($basis);
        $source = $basis['selection_report_sha256'] ?? $basis['source_sha256'] ?? null;
        $amount = $row['monthly_rent'] ?? null;
        $start = $row['start_date'] ?? null;
        if ($occupantHash !== ($row['occupant_sha256'] ?? null) || !is_string($source)
            || $source !== ($row['source_sha256'] ?? null)
            || !is_int($row['source_row'] ?? null) || $row['source_row'] < 1
            || !is_string($amount) || !preg_match('/^\d{1,15}\.\d{2}$/D',$amount)
            || !is_string($basis['end_date'] ?? null) || $basis['end_date'] === '') {
            throw new RuntimeException('Исходная запись аренды изменилась или ставка не подтверждена.');
        }
        if (isset($basis['source_row']) && $row['source_row'] !== (int) $basis['source_row']) {
            throw new RuntimeException('Строка не совпала с подтверждённым источником.');
        }
        if ($start !== null) {
            Service::date($start);
            if ($start > $basis['end_date']) {
                throw new RuntimeException('Начало аренды позже окончания.');
            }
        }
        return [
            'occupant_sha256'=>$occupantHash,'source_sha256'=>$source,'source_row'=>$row['source_row'],
            'start_date'=>$start,'monthly_rent'=>$amount,
        ];
    }
}
