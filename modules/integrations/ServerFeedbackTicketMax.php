<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\{FeedbackTicketPage, SafeErrors};
use Modules\Rental\WorkflowEvents;
use PDO;
use RuntimeException;
use Throwable;

final class ServerFeedbackTicketMax
{
    private const MARKER = 'feedback-ticket-max.json';
    private const ORIGIN = 'https://ui.89.208.213.14.sslip.io';
    private const GROUP = 'ТЕСТОВАЯ';
    private const BINDING_FIELDS = ['group_id'=>true, 'chat_id'=>true, 'vault_sha256'=>true, 'revision'=>true];

    private int $ticket = 0;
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
        if (($marker['schema'] ?? null) !== 1 || ($marker['scope'] ?? null) !== 'feedback-tickets'
            || ($marker['project_id'] ?? null) !== WorkflowEvents::PROJECT
            || ($marker['group_name'] ?? null) !== self::GROUP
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

    private static function assertSite(PDO $db): void
    {
        if (!self::runtime() || $db->query('SELECT DATABASE()')->fetchColumn() !== 'ipphp_ui'
            || !FeedbackTicketMaxDelivery::available($db)) {
            throw new RuntimeException('TICKET_MAX_SCOPE_NOT_READY');
        }
    }

    public static function prepare(PDO $db): array
    {
        self::assertSite($db);
        if (self::marker() !== null) throw new RuntimeException('TICKET_MAX_ALREADY_CONFIGURED');
        $profile = ServerWorkflowMax::settings();
        if ($profile === null || $profile['group_name'] !== self::GROUP) {
            throw new RuntimeException('TICKET_MAX_TEST_PROFILE_REQUIRED');
        }
        ServerWorkflowMax::assertProfile($db, $profile);
        (new ServerWorkflowMax($db))->caFile();
        return ['schema'=>1,'scope'=>'feedback-tickets','project_id'=>WorkflowEvents::PROJECT,
            'group_name'=>self::GROUP,'activation'=>bin2hex(random_bytes(16))] + array_intersect_key($profile, self::BINDING_FIELDS);
    }

    public static function enqueue(PDO $db, int $ticket): void
    {
        try {
            $marker = self::marker();
        } catch (Throwable $error) {
            SafeErrors::record($error);
            return;
        }
        if ($marker !== null && $db->query('SELECT DATABASE()')->fetchColumn() === 'ipphp_ui'
            && FeedbackTicketMaxDelivery::available($db)) {
            FeedbackTicketMaxDelivery::enqueue($db, $ticket, $marker['activation']);
        }
    }

    public static function run(PDO $db): array
    {
        $marker = self::marker();
        if ($marker === null) return ['status'=>'disabled'];
        $sender = new self($db, $marker);
        $sender->assertBinding();
        return FeedbackTicketMaxDelivery::run($db, $marker['activation'], $sender->send(...));
    }

    public static function text(int $ticket): string
    {
        return 'Новый тикет 1С-ИП №'.$ticket."\n".self::ORIGIN.FeedbackTicketPage::url(['ticket'=>$ticket]);
    }

    private function send(int $ticket): array
    {
        $this->assertBinding();
        $this->ticket = $ticket;
        $chat = $this->marker['chat_id'];
        return (new MessageTransport(null, null, null, $this))->execute(
            'max', 'send', [], Config::secrets('max'), $chat, $this->payload(), '', [$chat]
        );
    }

    public function assertOperation(string $provider, string $operation, string $target, string $body, array $groups): void
    {
        $this->assertBinding();
        if ($provider !== 'max' || $operation !== 'send' || $target !== $this->marker['chat_id']
            || $groups !== [$target] || $this->ticket < 1 || $body !== $this->payload() || $this->sent) {
            throw new RuntimeException('TICKET_MAX_REQUEST_REJECTED');
        }
        $query = $this->db->prepare("SELECT 1 FROM feedback_ticket_max_deliveries
            WHERE ticket_id=? AND activation=? AND status='sending'");
        $query->execute([$this->ticket,$this->marker['activation']]);
        if (!$query->fetchColumn()) throw new RuntimeException('TICKET_MAX_COMMITTED_CLAIM_REQUIRED');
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
        ServerObjectMax::assertPath((int)$this->sent, $method, $url, $body, $chat, self::text($this->ticket));
        $this->assertOperation('max', 'send', $chat, (string)$body, [$chat]);
    }

    private function assertBinding(): void
    {
        self::assertSite($this->db);
        if ($this->db->inTransaction() || self::marker() !== $this->marker) {
            throw new RuntimeException('TICKET_MAX_SCOPE_CHANGED');
        }
        ServerWorkflowMax::assertProfile($this->db, $this->marker);
    }

    private function payload(): string
    {
        return MessageTransport::maxPayload(self::text($this->ticket));
    }
}
