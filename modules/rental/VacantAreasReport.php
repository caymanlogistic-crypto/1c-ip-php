<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{DB, PagePolicy};

final class VacantAreasReport
{
    public static function authorize(array $actor): void
    {
        Access::pagesFor(['objects'],1,$actor);
    }

    public static function generate(string $today,array $parameters,array $actor): array
    {
        if (($parameters['source_basis'] ?? 'legacy') === 'onec') {
            return OnecReports::vacant($today);
        }
        $read = new ObjectReadModel($today);
        [$items] = ObjectDirectory::listing($read);
        $visible = array_filter($items,self::isVacant(...));
        $groups = self::grouped(self::withPreviousRent($visible,$read,$actor));
        $rows = $subtotals = [];
        foreach ($groups as $label=>$group) {
            $type = match($label) {'Офис'=>'office','Машино-место'=>'parking',default=>'other'};
            $subtotals[] = ['type'=>$type,'type_label'=>$label]+self::totals($group);
            foreach ($group as $item) {
                $object = $item['object'];
                $rows[] = [
                    'object_id'=>(int)$object['id'],
                    'object'=>(string)$object['name'],
                    'type'=>$type,
                    'type_label'=>$label,
                    'floor'=>$object['floor'] === null ? null : (string)$object['floor'],
                    'area_m2'=>$object['area'] === null ? null : bcadd($object['area'],'0',4),
                    'previous_monthly_rent'=>isset($item['previous_rent']) ? bcadd($item['previous_rent'],'0',2) : null,
                    'vacant_days'=>$item['facts']['days'],
                    'previous_tenant'=>$item['previous_tenant'] ?? null,
                    'previous_start'=>$item['previous_start'] ?? null,
                    'previous_end'=>$item['previous_end'] ?? null,
                ];
            }
        }
        return ['as_of'=>$today,'currency'=>'RUB','rows'=>$rows,'subtotals'=>$subtotals,
            'totals'=>self::totals(array_merge(...array_values($groups)))];
    }

    public static function isVacant(array $item): bool
    {
        return $item['facts']['eligible'] && $item['facts']['free'];
    }

    public static function withPreviousRent(array $items,ObjectReadModel $read,array $actor): array
    {
        $previousByObject = [];
        foreach ($items as $item) {
            $id = (int)$item['object']['id'];
            $previousByObject[$id] = $read->previousRental($id);
        }
        $ids = array_values(array_unique(array_filter(array_column($previousByObject,'contract_id'))));
        $readable = Access::readableContractIdsFor($ids,$actor);
        $canReadArchive = empty($actor['grants_configured']) || $actor['role'] === 'admin'
            || PagePolicy::level('rental.contracts-completed',$actor) >= 1
            || PagePolicy::level('rental.reconciliation',$actor) >= 1;
        $archive = $canReadArchive ? VacantAreasHistory::read(DB::pdo()) : [];
        foreach ($items as &$item) {
            $id = (int)$item['object']['id'];
            $previous = $previousByObject[$id];
            $tenant = trim($previous['tenant'] ?? '') !== '' ? $previous['tenant'] : null;
            if (isset($readable[$previous['contract_id']])) {
                $item['previous_tenant'] = $tenant;
                $item['previous_rent'] = $previous['amount'];
                $item['previous_start'] = $previous['start_date'];
                $item['previous_end'] = $previous['end_date'] ?: null;
            } elseif ($canReadArchive && $previous['archive_hash'] !== null) {
                $item['previous_tenant'] = $tenant;
                $item['previous_end'] = $previous['end_date'] ?: null;
                if (($archive[$id]['occupant_sha256'] ?? null) === $previous['archive_hash']) {
                    $item['previous_rent'] = $archive[$id]['monthly_rent'];
                    $item['previous_start'] = $archive[$id]['start_date'];
                }
            }
        }
        unset($item);
        return $items;
    }

    public static function grouped(array $items): array
    {
        $items = array_values(array_filter($items,static fn(array $item): bool =>
            !str_starts_with(mb_strtoupper(ltrim($item['object']['name'])),'УЧЕБНЫЙ ')));
        usort($items,static function(array $a,array $b): int {
            $left = $a['object'];
            $right = $b['object'];
            return ($left['type'] !== 'Офис') <=> ($right['type'] !== 'Офис')
                ?: self::floorOrder($left['floor']) <=> self::floorOrder($right['floor'])
                ?: strnatcasecmp($left['name'],$right['name']);
        });
        $groups = [];
        foreach ($items as $item) {
            $groups[self::typeLabel($item['object']['type'])][] = $item;
        }
        return $groups;
    }

    public static function totals(array $items): array
    {
        $priced = $withArea = 0;
        $rent = $area = '0';
        foreach ($items as $item) {
            if ($item['object']['area'] !== null) {
                $withArea++;
                $area = bcadd($area,$item['object']['area'],4);
            }
            if (isset($item['previous_rent'])) {
                $priced++;
                $rent = bcadd($rent,$item['previous_rent'],2);
            }
        }
        return ['count'=>count($items),'with_area'=>$withArea,'with_rent'=>$priced,
            'area_m2'=>$withArea ? $area : null,'previous_monthly_rent'=>$priced ? $rent : null];
    }

    public static function typeLabel(string $type): string
    {
        return $type === 'Машиноместо' ? 'Машино-место' : $type;
    }

    private static function floorOrder(mixed $floor): float
    {
        return is_numeric($floor) ? (float)$floor : INF;
    }
}
