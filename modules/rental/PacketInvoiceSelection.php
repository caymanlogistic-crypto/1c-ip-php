<?php
declare(strict_types=1);

namespace Modules\Rental;

use RuntimeException;

final class PacketInvoiceSelection
{
    public static function forCommand(array $packet, ?array $input): array
    {
        if ($input === null) return $packet;
        $sha = $input['send_packet_sha'] ?? null;
        if (!is_string($sha) || !hash_equals($packet['b_packet']['sha256'], $sha)) {
            throw new RuntimeException('Состав пакета изменился. Откройте окно отправки и проверьте вложения заново.', 409);
        }
        $rawIds = $input['send_invoice_ids'] ?? [];
        if (!is_array($rawIds) || !array_is_list($rawIds)) self::invalid();
        $ids = [];
        foreach ($rawIds as $id) {
            if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]*$/D', (string)$id)
                || (string)(int)$id !== (string)$id) self::invalid();
            $ids[] = (int)$id;
        }
        return self::select($packet, $ids);
    }

    public static function forStored(array $packet, array $payload): array
    {
        $ids = $payload['invoice_ids'] ?? null;
        if (array_key_exists('invoice_selection', $payload)) {
            if ($payload['invoice_selection'] !== true) self::invalid();
            $selected = self::select($packet, $ids);
            if ($selected['invoice_ids'] !== $ids || empty($selected['invoice_selection'])) self::invalid();
            return $selected;
        }
        if (array_map('intval', $packet['invoice_ids']) !== $ids) self::invalid();
        return $packet;
    }

    private static function select(array $packet, mixed $ids): array
    {
        $approved = array_map('intval', $packet['invoice_ids']);
        if (!is_array($ids) || !array_is_list($ids)
            || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) self::invalid();
        foreach ($ids as $id) {
            if (!is_int($id) || !in_array($id, $approved, true)) self::invalid();
        }
        if (count($ids) === count($approved)) return $packet;
        $packet['invoice_selection'] = true;
        $packet['invoice_ids'] = array_values(array_intersect($approved, $ids));
        $packet['invoices'] = array_values(array_filter($packet['invoices'],
            static fn(array $invoice): bool => in_array((int)$invoice['id'], $ids, true)));
        return $packet;
    }

    private static function invalid(): never
    {
        throw new RuntimeException('Выберите счета из подтверждённого пакета.', 409);
    }
}
