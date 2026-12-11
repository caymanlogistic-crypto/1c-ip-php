<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth, PagePolicy};
use PDO;
use RuntimeException;

final class AddendumCorrection
{
    public const REQUEST = 'document.correction-request';
    public const CONFIRM = 'document.correction-confirm';
    public const ACTIONS = [self::REQUEST, self::CONFIRM];
    private const NS = 'addendum_correction';

    private static function keyPrefix(PDO $db): string
    {
        return hash('sha256', (string)$db->query('SELECT epoch FROM rental_runtime_context WHERE id=1')->fetchColumn()).':';
    }

    public static function read(PDO $db, int $id): ?array
    {
        $query = $db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? AND operative=1');
        $query->execute([self::NS, self::keyPrefix($db).$id]);
        $json = $query->fetchColumn();
        return $json === false ? null : Importer::decodeExact($json);
    }

    public static function all(PDO $db): array
    {
        $prefix = self::keyPrefix($db);
        $query = $db->prepare('SELECT source_key,fact_json FROM rental_facts WHERE namespace=? AND source_key LIKE ? AND operative=1');
        $query->execute([self::NS, $prefix.'%']);
        $cases = [];
        foreach ($query as $row) {
            $id = (int)substr($row['source_key'], strlen($prefix));
            $cases[$id] = Importer::decodeExact($row['fact_json']);
        }
        return $cases;
    }

    public static function pending(?array $case): bool
    {
        return $case !== null && !isset($case['approved_date']);
    }

    public static function stage(array $case): string
    {
        return self::pending($case) ? 'Исправление даты ДС у юриста' : 'Дата для исправленной редакции подтверждена';
    }

    public static function eligible(array $document): bool
    {
        return !ManualAddendum::isManual($document)
            && in_array($document['status'], ['approved', 'sent', 'signed', 'applied'], true);
    }

    public static function can(string $action, array $actor): bool
    {
        $role = $action === self::REQUEST ? 'accountant' : 'lawyer';
        return in_array($actor['role'], [$role, 'admin'], true)
            && Auth::canFor($actor, Service::commandGrant($action, $actor))
            && (empty($actor['grants_configured']) || $actor['role']==='admin'
                || PagePolicy::level(PagePolicy::commandPage($action), $actor)>=2);
    }

    public static function available(string $action, array $document, ?array $case): bool
    {
        if (!self::eligible($document)) return false;
        return $action === self::REQUEST ? $case === null : self::pending($case);
    }

    public static function assertCanProcess(PDO $db, array $document): void
    {
        if (empty($document['applied']) && self::read($db, (int)$document['id']) !== null) {
            throw new RuntimeException('Для уже переданной редакции ДС открыто исправление. Применение условий и повторная подготовка этой редакции приостановлены.', 409);
        }
    }

    public static function execute(PDO $db, array $actor, string $action, array $document, array $input): array
    {
        if (!self::can($action, $actor)) throw new RuntimeException('Действие недоступно для этой роли.', 403);
        $id = (int)$document['id'];
        Access::document($id);
        $case = self::read($db, $id);
        if (!self::available($action, $document, $case)) {
            throw new RuntimeException('Состояние исправления изменилось. Откройте карточку заново.', 409);
        }
        if ($action === self::REQUEST) {
            $reason = trim((string)($input['reason'] ?? ''));
            if ($reason === '' || mb_strlen($reason)>1000 || ($input['already_in_edo'] ?? '')!=='1') {
                throw new RuntimeException('Укажите причину и подтвердите, что эта редакция уже передана через Диадок.', 422);
            }
            $case = [
                'key'=>$input['command_key'], 'reason'=>$reason, 'version'=>(int)$document['version'],
                'date_in_erp'=>$document['document_date'], 'requested_by'=>(int)$actor['id'],
            ];
            $event = 'Передано юристу для исправления ДС №'.$document['number'].'. Причина: '.$reason;
            $message = 'Запрос на исправление передан юристу.';
        } else {
            if ($case['key']!==($input['correction_key'] ?? '')) {
                throw new RuntimeException('Запрос изменился. Откройте карточку заново.', 409);
            }
            try {
                $date = Service::date(trim((string)($input['corrected_document_date'] ?? '')));
            } catch (RuntimeException) {
                throw new RuntimeException('Укажите корректную дату ДС.', 422);
            }
            $case['approved_date'] = $date;
            $case['approved_by'] = (int)$actor['id'];
            $event = 'Юрист подтвердил исправленную дату ДС №'.$document['number'].' — '.Documents::dateText($date).'.';
            $message = 'Дата для исправленной редакции сохранена.';
        }
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)')
            ->execute([self::NS, self::keyPrefix($db).$id, Importer::json($case)]);
        Service::event($db, $actor, $action, $event, (int)$document['contract_id'], [
            'document_id'=>$id, 'document_version'=>$case['version'], 'correction'=>$case,
        ]);
        return ['id'=>$id, 'message'=>$message];
    }
}
