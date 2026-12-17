<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Http, View};
use PDO;
use RuntimeException;

final class ArchivedAddendumFile
{
    public const KIND = 'archived-addendum';

    public static function references(PDO $db, array $contract, array $recorded): array
    {
        if ($contract['status'] !== 'active') return [];
        $labels = LeaseCalculationAddenda::byContract($db, [$contract], date('Y-m-d'));
        return array_diff($labels[$contract['id']] ?? [], $recorded);
    }

    public static function all(PDO $db, int $contractId): array
    {
        $query = $db->prepare("SELECT
            JSON_UNQUOTE(JSON_EXTRACT(a.fact_json,'$.label')) label, f.*
            FROM rental_facts a JOIN rental_files f
            ON f.id=JSON_UNQUOTE(JSON_EXTRACT(a.fact_json,'$.file_id'))
            AND f.entity_type='contract' AND f.entity_id=? AND f.kind=?
            WHERE a.namespace='archived_addendum_file' AND a.source_key LIKE ?
            ORDER BY f.upload_order");
        $query->execute([$contractId, self::KIND, $contractId.':%']);
        return array_column($query->fetchAll(), null, 'label');
    }

    public static function accept(PDO $db, array $contract, string $label, string $sha): bool
    {
        $file = self::all($db, (int)$contract['id'])[$label] ?? null;
        if ($file && hash_equals($file['sha256'], $sha)) {
            Evidence::integrity($file);
            return false;
        }
        if ($file) throw new RuntimeException('Архивный PDF этого допсоглашения уже сохранён.', 409);

        $query = $db->prepare('SELECT d.number FROM rental_documents d WHERE d.contract_id=? AND '.WorkspaceReset::visibleSql('d'));
        $query->execute([$contract['id']]);
        $recorded = array_map(LeaseCalculationAddenda::label(...), $query->fetchAll(PDO::FETCH_COLUMN));
        if (!in_array($label, self::references($db, $contract, $recorded), true)) {
            throw new RuntimeException('Выберите допсоглашение, указанное в истории исходного реестра.', 409);
        }
        return true;
    }

    public static function pin(PDO $db, int $contractId, string $label, string $id): void
    {
        $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative)
            VALUES('archived_addendum_file',?,?,0)")
            ->execute([$contractId.':'.hash('sha256', $label), Importer::json(['label'=>$label, 'file_id'=>$id])]);
    }

    public static function form(array $contract, string $label): string
    {
        $caption = 'Прикрепить подписанный PDF к ДС №'.substr($label, strlen('ДС'));
        return '<form method="post" action="/rental/upload" enctype="multipart/form-data" class="registry-ui-modal-grid">'
            .'<input type="hidden" name="_csrf" value="'.View::e(Http::csrf()).'">'
            .'<input type="hidden" name="entity_type" value="contract">'
            .'<input type="hidden" name="id" value="'.(int)$contract['id'].'">'
            .'<input type="hidden" name="version" value="'.(int)$contract['version'].'">'
            .'<input type="hidden" name="kind" value="'.self::KIND.'">'
            .'<input type="hidden" name="archive_addendum" value="'.View::e($label).'">'
            .'<label class="field"><span class="field-label">'.View::e($caption).'</span>'
            .'<input type="file" name="file" accept=".pdf" required></label>'
            .'<div class="demo-row"><button type="submit" class="btn btn-secondary">Сохранить в истории</button></div></form>';
    }
}
