<?php
declare(strict_types=1);

namespace App;

use RuntimeException;
use Throwable;

final class FeedbackTicketPage
{
    public const URL = '/administration/tickets';
    public const API = '/api/tickets';
    public const FILE = '/tickets/file';

    public static function api(): never
    {
        header('Cache-Control: no-store');
        try {
            $user = Auth::user();
            if (!$user) throw new RuntimeException('Войдите в систему заново.', 401);
            self::requireAvailable();
            $author = (int)$user['id'];
            $method = $_SERVER['REQUEST_METHOD'];
            if ($method === 'GET') {
                if (isset($_GET['summary'])) Http::json(['counts'=>FeedbackTickets::counts($author)]);
                if (isset($_GET['ticket'])) Http::json(FeedbackTickets::detail(self::id($_GET['ticket']), $author, false));
                $cursor = $_GET['before'] ?? null;
                if ($cursor === null) Http::json(FeedbackTickets::mine($author, null));
                if (!is_string($cursor) || !preg_match('/^([1-9][0-9]{0,18}):([01])$/D', $cursor, $parts)) {
                    throw new RuntimeException('Некорректная страница списка.', 400);
                }
                Http::json(FeedbackTickets::mine($author, ['id'=>self::id($parts[1]),'pending'=>(int)$parts[2]]));
            }
            if ($method !== 'POST') throw new RuntimeException('Метод не поддерживается.', 405);
            if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2000000) {
                throw new RuntimeException('Общий размер файлов должен быть не больше 1,8 МБ.', 413);
            }
            Http::checkCsrf();
            if (isset($_POST['operation'])) {
                $id = self::id($_POST['ticket'] ?? null);
                FeedbackTickets::change($id, $user, $_POST);
                Http::json(['id'=>$id]);
            }
            $files = FeedbackTicketFiles::uploaded($_FILES['attachments'] ?? []);
            if ((string)count($files) !== ($_POST['files_count'] ?? null)) {
                throw new RuntimeException('Получены не все файлы. Повторите отправку.', 422);
            }
            Http::json(['id'=>FeedbackTickets::create($user, $_POST, $files)]);
        } catch (Throwable $error) {
            $code = $error instanceof RuntimeException && in_array($error->getCode(), [400,401,403,404,405,409,413,422,503], true)
                ? $error->getCode() : 500;
            $message = $code === 500
                ? 'Не удалось сохранить или прочитать тикет. Код обращения: '.SafeErrors::record($error)
                : $error->getMessage();
            Http::json(['error'=>$message], $code);
        }
    }

    public static function file(): never
    {
        self::requireGet();
        self::requireAvailable();
        $user = Auth::user() ?? throw new RuntimeException('Требуется вход.', 401);
        $file = FeedbackTickets::file(self::id($_GET['ticket'] ?? null), self::id($_GET['position'] ?? null), $user);
        $inline = str_starts_with($file['mime'], 'image/') && ($_GET['download'] ?? null) !== '1';
        header("Content-Security-Policy: sandbox; default-src 'none'");
        header('Cache-Control: private, no-store');
        header('Content-Type: '.($inline ? $file['mime'] : 'application/octet-stream'));
        header('Content-Disposition: '.($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($file['filename']));
        header('Content-Length: '.strlen($file['contents']));
        echo $file['contents'];
        exit;
    }

    public static function queue(): string
    {
        self::requireGet();
        $user = Auth::user() ?? throw new RuntimeException('Требуется вход.', 401);
        if (!FeedbackTickets::manages($user)) throw new RuntimeException('Недостаточно прав.', 403);
        self::requireAvailable();
        $authorId = isset($_GET['author']) ? self::id($_GET['author']) : null;
        $groups = FeedbackTicketWorkflow::GROUPS;
        if ($authorId !== null) $groups = ['all'=>['Все статусы', []]] + $groups;
        $status = $_GET['status'] ?? null;
        if (!is_string($status) || !isset($groups[$status])) $status = array_key_first($groups);
        $filter = ['status'=>$status];
        if ($authorId !== null) $filter['author'] = $authorId;
        $page = $filter;
        $before = null;
        if (isset($_GET['beforeAt'], $_GET['before']) && is_string($_GET['beforeAt'])
            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', $_GET['beforeAt'])) {
            $before = [$_GET['beforeAt'],self::id($_GET['before'])];
            $page += ['beforeAt'=>$before[0], 'before'=>$before[1]];
        }

        $ticket = isset($_GET['ticket']) ? FeedbackTickets::detail(self::id($_GET['ticket']), $authorId, true) : null;
        if ($ticket === null) {
            $author = $authorId === null ? null : FeedbackTickets::author($authorId);
            $counts = FeedbackTickets::statusCounts($authorId);
            $rows = FeedbackTickets::queue($authorId, $groups[$status][1], $before);
            $next = null;
            if (count($rows) > 40) {
                array_pop($rows);
                $last = end($rows);
                $next = $filter + ['beforeAt'=>$last['updated_at'], 'before'=>$last['id']];
            }
        }
        header('Cache-Control: private, no-store');
        ob_start();
        require APP_ROOT.'/app/views/feedback-tickets-queue.php';
        return View::page('Тикеты', ob_get_clean());
    }

    public static function rememberLink(mixed $value): void
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id === false) unset($_SESSION['feedback_ticket_after_login']);
        else $_SESSION['feedback_ticket_after_login'] = $id;
    }

    public static function afterLogin(): ?string
    {
        $ticket = $_SESSION['feedback_ticket_after_login'] ?? null;
        unset($_SESSION['feedback_ticket_after_login']);
        if (!is_int($ticket)) return null;
        $user = Auth::user();
        return $user && FeedbackTickets::manages($user) ? self::url(['ticket'=>$ticket]) : null;
    }

    public static function url(array $query = []): string
    {
        return self::URL.($query === [] ? '' : '?'.http_build_query($query));
    }

    public static function authorLabel(array $row): string
    {
        $login = $row['username'] ?? 'учётная запись №'.$row['author_id'];
        return $row['author_name'] === $login ? $login : $row['author_name'].' ('.$login.')';
    }

    private static function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id === false) throw new RuntimeException('Некорректный номер.', 400);
        return $id;
    }

    private static function requireGet(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new RuntimeException('Метод не поддерживается.', 405);
    }

    private static function requireAvailable(): void
    {
        if (!FeedbackTickets::available()) throw new RuntimeException('Раздел тикетов ещё не подключён.', 503);
    }
}
