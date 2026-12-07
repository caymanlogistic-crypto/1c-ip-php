<?php
declare(strict_types=1);

namespace App;

use Modules\Integrations\ServerFeedbackTicketMax;
use PDO;
use PDOException;
use RuntimeException;

final class FeedbackTickets
{
    private const AUTHOR_PRIORITY = "status IN ('review','awaiting_reply')";

    public static function available(): bool
    {
        static $available;
        return $available ??= (bool)DB::pdo()->query(
            "SELECT 1 FROM schema_migrations WHERE name='053_feedback_tickets.sql'"
        )->fetchColumn();
    }

    public static function manages(array $user): bool
    {
        return $user['role_id'] === 'admin';
    }

    public static function counts(int $author): array
    {
        $pending = ['review'=>0, 'awaiting_reply'=>0];
        return array_intersect_key(self::statusCounts($author), $pending) + $pending;
    }

    public static function mine(int $author, ?array $before): array
    {
        $params = [$author];
        $cursor = '';
        if ($before !== null) {
            $cursor = ' WHERE (pending,id)<(?,?)';
            array_push($params, $before['pending'], $before['id']);
        }
        $rows = self::query(
            'SELECT * FROM (
                SELECT id,status,LEFT(description,120) AS preview,'.self::AUTHOR_PRIORITY.' AS pending
                FROM feedback_tickets WHERE author_id=?
             ) t'.$cursor.' ORDER BY pending DESC,id DESC LIMIT 6', $params
        )->fetchAll();
        $more = count($rows) > 5;
        if ($more) array_pop($rows);
        $items = array_map(static fn(array $row): array => [
            'id'=>(int)$row['id'], 'preview'=>$row['preview'] !== '' ? $row['preview'] : 'Файлы к тикету',
            'label'=>FeedbackTicketWorkflow::label($row['status'], false),
            'tone'=>FeedbackTicketWorkflow::tone($row['status']),
        ], $rows);
        $last = end($rows);
        return ['tickets'=>$items, 'next'=>$more ? $last['id'].':'.$last['pending'] : null,
            'counts'=>self::counts($author)];
    }

    public static function statusCounts(?int $author): array
    {
        $where = $author === null ? '' : ' WHERE author_id=?';
        return self::query('SELECT status,COUNT(*) FROM feedback_tickets'.$where.' GROUP BY status',
            $author === null ? [] : [$author])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function queue(?int $author, array $statuses, ?array $before): array
    {
        $where = [];
        $params = [];
        if ($author !== null) {
            $where[] = 't.author_id=?';
            $params[] = $author;
        }
        if ($statuses !== []) {
            $where[] = 't.status IN ('.implode(',', array_fill(0, count($statuses), '?')).')';
            array_push($params, ...$statuses);
        }
        if ($before !== null) {
            $where[] = '(t.updated_at,t.id)<(?,?)';
            array_push($params, ...$before);
        }
        return self::query(
            'SELECT t.id,t.status,t.author_id,t.author_name,u.username,t.updated_at,LEFT(t.description,160) AS preview,
                (SELECT COUNT(*) FROM feedback_ticket_files f WHERE f.ticket_id=t.id) AS file_count,
                (SELECT LEFT(e.message,160) FROM feedback_ticket_events e WHERE e.ticket_id=t.id
                    AND e.revision=t.revision) AS latest_message
             FROM feedback_tickets t LEFT JOIN users u ON u.id=t.author_id'.
             ($where === [] ? '' : ' WHERE '.implode(' AND ', $where)).'
             ORDER BY t.updated_at DESC,t.id DESC LIMIT 41', $params
        )->fetchAll();
    }

    public static function author(int $id): array
    {
        $row = self::query(
            'SELECT t.author_id,t.author_name,u.username FROM feedback_tickets t LEFT JOIN users u ON u.id=t.author_id
             WHERE t.author_id=? ORDER BY t.id DESC LIMIT 1', [$id]
        )->fetch();
        if (!$row) throw new RuntimeException('Тикеты этого автора не найдены.', 404);
        return $row;
    }

    public static function detail(int $id, ?int $author, bool $admin): array
    {
        $ticket = self::find($id, $author);
        $events = self::query(
            'SELECT actor_name,operation,message,created_at FROM feedback_ticket_events
             WHERE ticket_id=? AND revision<=? ORDER BY revision', [$id,$ticket['revision']]
        )->fetchAll();
        $files = self::query('SELECT position,filename,mime FROM feedback_ticket_files WHERE ticket_id=? ORDER BY position', [$id])->fetchAll();
        $result = [
            'id'=>$id, 'revision'=>(int)$ticket['revision'], 'description'=>$ticket['description'],
            'label'=>FeedbackTicketWorkflow::label($ticket['status'], $admin),
            'tone'=>FeedbackTicketWorkflow::tone($ticket['status']),
            'actions'=>FeedbackTicketWorkflow::actions($ticket['status'], $admin),
            'events'=>array_map(static fn(array $event): array => [
                'author'=>$event['actor_name'], 'label'=>FeedbackTicketWorkflow::ACTIONS[$event['operation']]['event'],
                'message'=>$event['message'], 'time'=>self::displayTime($event['created_at']),
            ], $events),
            'files'=>array_map(static fn(array $file): array => [
                'name'=>$file['filename'], 'image'=>str_starts_with($file['mime'], 'image/'),
                'url'=>'/tickets/file?ticket='.$id.'&position='.$file['position'],
            ], $files),
        ];
        return $admin ? $result + ['context'=>$ticket['source_path'],
            'author'=>array_intersect_key($ticket, array_flip(['author_id','author_name','username'])),
            'created'=>self::displayTime($ticket['created_at'])] : $result;
    }

    public static function file(int $id, int $position, array $user): array
    {
        $file = self::query(
            'SELECT f.filename,f.mime,f.contents_base64 FROM feedback_ticket_files f
             JOIN feedback_tickets t ON t.id=f.ticket_id
             WHERE f.ticket_id=? AND f.position=? AND (t.author_id=? OR ?=1)',
            [$id,$position,$user['id'],self::manages($user) ? 1 : 0]
        )->fetch();
        if (!$file) throw new RuntimeException('Вложение не найдено.', 404);
        $contents = base64_decode($file['contents_base64'], true);
        if ($contents === false) throw new RuntimeException('Содержимое вложения повреждено.');
        return ['filename'=>$file['filename'], 'mime'=>$file['mime'], 'contents'=>$contents];
    }

    public static function create(array $user, array $input, array $files): int
    {
        $description = self::text($input['description'] ?? '', 'Описание');
        if ($description === '' && $files === []) {
            throw new RuntimeException('Введите описание или прикрепите файл.', 422);
        }
        $key = self::key($input['key'] ?? null);
        $source = $input['source'] ?? '';
        if (!is_string($source) || !preg_match('~^/(?:[a-z][a-z0-9-]{0,40})(?:/[a-z][a-z0-9-]{0,40}){0,2}$~D', $source)) {
            $source = '';
        }
        $hash = hash('sha256', json_encode([$description, $source, array_map(
            static fn(array $file): array => [$file['filename'],hash('sha256', $file['contents'])], $files
        )], JSON_THROW_ON_ERROR));
        return DB::transaction(static function(PDO $db) use ($user, $description, $source, $key, $hash, $files): int {
            try {
                self::query(
                    'INSERT INTO feedback_tickets (author_id,author_name,description,source_path,request_key,request_hash)
                     VALUES (?,?,?,?,?,?)', [$user['id'],$user['name'],$description,$source,$key,$hash]
                );
            } catch (PDOException $error) {
                if ((int)($error->errorInfo[1] ?? 0) !== 1062) throw $error;
                $old = self::query('SELECT id,request_hash FROM feedback_tickets WHERE author_id=? AND request_key=? FOR UPDATE',
                    [$user['id'],$key])->fetch();
                if (!$old || !hash_equals($old['request_hash'], $hash)) {
                    throw new RuntimeException('Описание или вложения изменились. Повторите отправку.', 409);
                }
                return (int)$old['id'];
            }
            $id = (int)$db->lastInsertId();
            $insert = $db->prepare('INSERT INTO feedback_ticket_files(ticket_id,position,filename,mime,contents_base64) VALUES (?,?,?,?,?)');
            foreach ($files as $index => $file) {
                $insert->bindValue(1, $id, PDO::PARAM_INT);
                $insert->bindValue(2, $index + 1, PDO::PARAM_INT);
                $insert->bindValue(3, $file['filename']);
                $insert->bindValue(4, $file['mime']);
                $insert->bindValue(5, base64_encode($file['contents']));
                $insert->execute();
            }
            ServerFeedbackTicketMax::enqueue($db, $id);
            return $id;
        });
    }

    public static function change(int $id, array $user, array $input): void
    {
        $code = $input['operation'] ?? null;
        $action = is_string($code) ? (FeedbackTicketWorkflow::ACTIONS[$code] ?? null) : null;
        if ($action === null) throw new RuntimeException('Неизвестное действие с тикетом.', 422);
        if ($action['admin'] && !self::manages($user)) throw new RuntimeException('Недостаточно прав.', 403);
        $revision = filter_var($input['revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if ($revision === false) throw new RuntimeException('Некорректная версия тикета.', 422);
        $key = self::key($input['key'] ?? null);
        $message = isset($action['prompt']) ? self::text($input['message'] ?? '', 'Комментарий') : '';
        if (isset($action['prompt']) && !($action['messageOptional'] ?? false) && $message === '') {
            throw new RuntimeException('Введите комментарий.', 422);
        }

        DB::transaction(static function(PDO $db) use ($id, $user, $code, $action, $revision, $key, $message): void {
            $ticket = self::find($id, $action['admin'] ? null : (int)$user['id'], true);
            $previous = self::query(
                'SELECT actor_id,operation,message FROM feedback_ticket_events WHERE ticket_id=? AND request_key=?',
                [$id,$key]
            )->fetch();
            if ($previous) {
                if ((int)$previous['actor_id'] !== (int)$user['id'] || $previous['operation'] !== $code
                    || $previous['message'] !== $message) {
                    throw new RuntimeException('Данные запроса изменились. Повторите действие.', 409);
                }
                return;
            }
            if ((int)$ticket['revision'] !== $revision || !in_array($ticket['status'], $action['from'], true)) {
                throw new RuntimeException('Тикет изменился. Откройте его заново. Черновик сохранён.', 409);
            }
            self::query(
                'INSERT INTO feedback_ticket_events(ticket_id,revision,request_key,actor_id,actor_name,operation,message)
                 VALUES (?,?,?,?,?,?,?)', [$id,$revision+1,$key,$user['id'],$user['name'],$code,$message]
            );
            self::query('UPDATE feedback_tickets SET status=?,revision=?,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?',
                [$action['to'],$revision+1,$id]);
            if (FeedbackTicketWorkflow::notifiesReply($code, $message)) {
                ServerFeedbackTicketMax::enqueue($db, $id, $revision+1);
            }
        });
    }

    public static function displayTime(string $value): string
    {
        return (new \DateTimeImmutable($value))->format('d.m.Y H:i');
    }

    private static function find(int $id, ?int $author, bool $lock = false): array
    {
        $args = $author === null ? [$id] : [$id,$author];
        $ticket = self::query(
            'SELECT t.*,u.username FROM feedback_tickets t LEFT JOIN users u ON u.id=t.author_id WHERE t.id=?'.
            ($author === null ? '' : ' AND t.author_id=?').($lock ? ' FOR UPDATE OF t' : ''), $args
        )->fetch();
        if (!$ticket) throw new RuntimeException('Тикет не найден.', 404);
        return $ticket;
    }

    private static function key(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value)) {
            throw new RuntimeException('Обновите страницу и повторите отправку.', 422);
        }
        return $value;
    }

    private static function text(mixed $value, string $label): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 4000) {
            throw new RuntimeException($label.' должно содержать не больше 4000 символов.', 422);
        }
        return preg_match('/^\s*$/uD', $value) ? '' : trim($value);
    }

    private static function query(string $sql, array $params): \PDOStatement
    {
        $query = DB::pdo()->prepare($sql);
        $query->execute($params);
        return $query;
    }
}
