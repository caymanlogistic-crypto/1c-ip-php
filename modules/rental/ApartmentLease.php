<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;
use RuntimeException;

final class ApartmentLease
{
    private const FIELD='apartment_lease';

    public static function marked(?array $contract): bool
    {
        return self::form($contract) ?? false;
    }

    public static function form(?array $contract): ?bool
    {
        $source=Importer::decodeExact($contract['source_json'] ?? '{}');
        $form=$source['draft_input'][self::FIELD] ?? $source[self::FIELD] ?? null;
        return $form===null ? null : (bool)$form;
    }

    public static function applies(array $contract,array $types): bool
    {
        if (!$types) return false;
        $recognized=self::marked($contract);
        foreach ($types as $type) {
            if (preg_match('/^(?:апартамент|apartment)/iu',$type)) continue;
            if (!$recognized || !preg_match('/^(?:офис|office)/iu',$type)) return false;
        }
        return true;
    }

    public static function validate(PDO $db,bool $selected,int $party,array $types,bool $onlyPhysical): void
    {
        if (!$selected) return;
        $details=DirectoryDetails::read($db,'parties',$party);
        if (($details['party_type'] ?? '')!=='person') {
            throw new RuntimeException('Для договора аренды апартаментов выберите физическое лицо.',422);
        }
        if (!$onlyPhysical || !self::applies(['source_json'=>'{"apartment_lease":true}'],$types)) {
            throw new RuntimeException('Для договора аренды апартаментов выберите целое помещение без машино-мест и расчётных частей.',422);
        }
    }
}
