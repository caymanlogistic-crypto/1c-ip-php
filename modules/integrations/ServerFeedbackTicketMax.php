<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\{FeedbackTicketPage, FeedbackTicketWorkflow, SafeErrors};
use Modules\Rental\WorkflowEvents;
use PDO;
use RuntimeException;
use Throwable;

final class ServerFeedbackTicketMax
{
    private const MARKER = 'feedback-ticket-max.json';
    private const ORIGIN = 'https://ui.89.208.213.14.sslip.io';
    private const TEST_GROUP = 'ТЕСТОВАЯ';
    private const WORK_GROUP = 'БОЕВАЯ';
    private const BINDING_FIELDS = ['group_id'=>true, 'chat_id'=>true, 'vault_sha256'=>true, 'revision'=>true];

    private int $ticket = 0;
    private int $revision = 0;
    private string $notice = '';
    private bool $armed = false;
    private bool $sent = false;

    private function __construct(private PDO $db, private array $marker) {}

    private static function runtime(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && getenv('APP_STAND') === 'ui' && !Config::liveAllowed();
    }

    private static function marker(): ?array
    {
        if (!self::runtime()) return null;
        $path = Config::root().'/.local/'.self::MARKER;
        if (!file_exists($path)) return null;
        if (is_link($path) || !is_readable($path) || filesize($path) > 2048) {
            throw new RuntimeException('TICKET_MAX_MARKER_INVALID');
        }
        $marker = Support::decode(file_get_contents($path));
        $group = match ($marker['schema'] ?? null) {1=>self::TEST_GROUP, 2=>self::WORK_GROUP, default=>null};
        if ($group === null || ($marker['scope'] ?? null) !== 'feedback-tickets'
            || ($marker['project_id'] ?? null) !== WorkflowEvents::PROJECT
            || ($marker['group_name'] ?? null) !== $group
            || !is_string($marker['activation'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $marker['activation'])
            || !is_string($marker['group_id'] ?? null) || !ContractWorkflowRelay::isUuid($marker['group_id'])
            || !is_string($marker['chat_id'] ?? null) || !is_int($marker['revision'] ?? null) || $marker['revision'] < 1
            || !is_string($marker['vault_sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $marker['vault_sha256'])
            || count($marker) !== 9) {
            throw new RuntimeException('TICKET_MAX_MARKER_INVALID');
        }
        Support::chatId($marker['chat_id']);
        return $marker;
    }

    private static function assertSite(PDO $db, bool $work): void
    {
        if (!self::runtime() || $db->query('SELECT DATABASE()')->fetchColumn() !== 'ipphp_ui'
            || !FeedbackTicketMaxDelivery::available($db)
            || ($work && !FeedbackTicketMaxDelivery::repliesAvailable($db))) {
            throw new RuntimeException('TICKET_MAX_SCOPE_NOT_READY');
        }
    }

    private static function destination(PDO $db, bool $work): array
    {
        $base = ServerWorkflowMax::settings();
        if ($base === null || $base['group_name'] !== self::TEST_GROUP) {
            throw new RuntimeException('TICKET_MAX_TEST_PROFILE_REQUIRED');
        }
        if (!$work) {
            ServerWorkflowMax::assertProfile($db, $base);
            return $base;
        }

        $profile = MaxWorkingDestination::admission($db, $base);
        if (!$profile || !$profile['group_enabled'] || $profile['group_name'] !== self::WORK_GROUP) {
            throw new RuntimeException('TICKET_MAX_WORK_PROFILE_REQUIRED');
        }
        return $profile;
    }

    public static function prepare(PDO $db, bool $work = false): array
    {
        self::assertSite($db, $work);
        $current = self::marker();
        if ($current !== null && (!$work || $current['schema'] === 2)) {
            throw new RuntimeException('TICKET_MAX_ALREADY_CONFIGURED');
        }
        $profile = self::destination($db, $work);
        (new ServerWorkflowMax($db))->caFile();
        return ['schema'=>$work ? 2 : 1,'scope'=>'feedback-tickets','project_id'=>WorkflowEvents::PROJECT,
            'group_name'=>$profile['group_name'],'activation'=>bin2hex(random_bytes(16))] + array_intersect_key($profile, self::BINDING_FIELDS);
    }

    public static function enqueue(PDO $db, int $ticket, int $revision = 0): void
    {
        try {
            $marker = self::marker();
        } catch (Throwable $error) {
            SafeErrors::record($error);
            return;
        }
        if ($marker === null || $db->query('SELECT DATABASE()')->fetchColumn() !== 'ipphp_ui') return;
        $work = $marker['schema'] === 2;
        if ((!$work && $revision > 0) || !FeedbackTicketMaxDelivery::available($db)
            || ($work && !FeedbackTicketMaxDelivery::repliesAvailable($db))) return;
        FeedbackTicketMaxDelivery::enqueue($db, $ticket, $marker['activation'], $revision);
    }

    public static function run(PDO $db): array
    {
        $marker = self::marker();
        if ($marker === null) return ['status'=>'disabled'];
        $sender = new self($db, $marker);
        $sender->assertBinding();
        return FeedbackTicketMaxDelivery::run($db, $marker['activation'], $sender->send(...), $marker['schema'] === 2);
    }

    public static function text(int $ticket): string
    {
        return 'Новый тикет 1С-ИП №'.$ticket."\n".self::ORIGIN.FeedbackTicketPage::url(['ticket'=>$ticket]);
    }

    public static function workText(PDO $db, int $ticket, int $revision): string
    {
        if ($revision === 0) {
            $query = $db->prepare('SELECT author_name AS account FROM feedback_tickets WHERE id=?');
            $query->execute([$ticket]);
        } else {
            $query = $db->prepare("SELECT actor_name AS account,operation,message
                FROM feedback_ticket_events WHERE ticket_id=? AND revision=?");
            $query->execute([$ticket,$revision]);
        }
        $event = $query->fetch();
        if (!$event || ($revision !== 0 && !FeedbackTicketWorkflow::notifiesReply($event['operation'], $event['message']))) {
            throw new RuntimeException('TICKET_MAX_NOTICE_NOT_FOUND');
        }
        $account = mb_substr(trim(preg_replace('/\s+/u', ' ', $event['account'])), 0, 100);
        $title = $revision === 0 ? 'Новый тикет 1С-ИП №' : 'Ответ на тикет 1С-ИП №';
        return $title.$ticket."\nУчётная запись: ".$account."\n".self::ORIGIN.FeedbackTicketPage::url(['ticket'=>$ticket]);
    }

    private function send(int $ticket, int $revision): array
    {
        $this->assertBinding();
        $this->ticket = $ticket;
        $this->revision = $revision;
        $work = $this->marker['schema'] === 2;
        $this->notice = $work ? self::workText($this->db, $ticket, $revision) : self::text($ticket);
        $chat = $this->marker['chat_id'];
        $secret = Config::secrets('max');
        if ($work) $secret = MaxWorkingDestination::recipientSecret($secret, $chat, $this->marker, [$chat]);
        return (new MessageTransport(null, null, null, $this))->execute(
            'max', 'send', [], $secret, $chat, $this->payload(), '', [$chat]
        );
    }

    public function assertOperation(string $provider, string $operation, string $target, string $body, array $groups): void
    {
        $this->assertBinding();
        if ($provider !== 'max' || $operation !== 'send' || $target !== $this->marker['chat_id']
            || $groups !== [$target] || $this->ticket < 1 || $body !== $this->payload() || $this->sent) {
            throw new RuntimeException('TICKET_MAX_REQUEST_REJECTED');
        }
        if (!FeedbackTicketMaxDelivery::claimed(
            $this->db, $this->ticket, $this->marker['activation'], $this->revision, $this->marker['schema'] === 2
        )) throw new RuntimeException('TICKET_MAX_COMMITTED_CLAIM_REQUIRED');
    }

    public function beforeRequest(string $method, string $path, ?string $body): void
    {
        $this->assertPath($method, 'https://platform-api2.max.ru'.$path, $body);
        $this->armed = true;
    }

    public function assertHttpRequest(string $method, string $url, ?string $body): void
    {
        if (!$this->armed) throw new RuntimeException('TICKET_MAX_REQUEST_REJECTED');
        $this->assertPath($method, $url, $body);
        $this->sent = true;
        $this->armed = false;
    }

    public function caFile(): string
    {
        return (new ServerWorkflowMax($this->db))->caFile();
    }

    private function assertPath(string $method, string $url, ?string $body): void
    {
        $chat = $this->marker['chat_id'];
        ServerObjectMax::assertPath((int)$this->sent, $method, $url, $body, $chat, $this->notice);
        $this->assertOperation('max', 'send', $chat, (string)$body, [$chat]);
    }

    private function assertBinding(): void
    {
        $work = $this->marker['schema'] === 2;
        self::assertSite($this->db, $work);
        if ($this->db->inTransaction() || self::marker() !== $this->marker) {
            throw new RuntimeException('TICKET_MAX_SCOPE_CHANGED');
        }
        if (!$work) {
            ServerWorkflowMax::assertProfile($this->db, $this->marker);
            return;
        }
        $profile = self::destination($this->db, true);
        foreach (array_keys(self::BINDING_FIELDS) as $field) {
            if ($profile[$field] !== $this->marker[$field]) throw new RuntimeException('TICKET_MAX_SCOPE_CHANGED');
        }
    }

    private function payload(): string
    {
        return MessageTransport::maxPayload($this->notice);
    }
}
