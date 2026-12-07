<?php
declare(strict_types=1);

namespace Modules\Integrations;

use PDO;
use RuntimeException;
use Throwable;

final class FeedbackTicketMaxDelivery
{
    private const LOCK = 'ipphp-provider:max';
    private const MAX_ATTEMPTS = 6;

    public static function available(PDO $db): bool
    {
        return (bool)$db->query(
            "SELECT 1 FROM schema_migrations WHERE name='054_feedback_ticket_max.sql'"
        )->fetchColumn();
    }

    public static function repliesAvailable(PDO $db): bool
    {
        return (bool)$db->query(
            "SELECT 1 FROM schema_migrations WHERE name='055_feedback_ticket_max_replies.sql'"
        )->fetchColumn();
    }

    public static function enqueue(PDO $db, int $ticket, string $activation, int $revision = 0): void
    {
        if (!$db->inTransaction()) throw new RuntimeException('TICKET_MAX_ENQUEUE_REQUIRES_TRANSACTION');
        if ($revision === 0) {
            $db->prepare('INSERT INTO feedback_ticket_max_deliveries(ticket_id,activation) VALUES (?,?)')
                ->execute([$ticket,$activation]);
            return;
        }
        $db->prepare('INSERT INTO feedback_ticket_max_deliveries(ticket_id,activation,ticket_revision) VALUES (?,?,?)')
            ->execute([$ticket,$activation,$revision]);
    }

    public static function claimed(PDO $db, int $ticket, string $activation, int $revision, bool $work): bool
    {
        $revisionFilter = $work ? ' AND ticket_revision=?' : '';
        $query = $db->prepare("SELECT 1 FROM feedback_ticket_max_deliveries
            WHERE ticket_id=? AND activation=? AND status='sending'".$revisionFilter);
        $query->execute($work ? [$ticket,$activation,$revision] : [$ticket,$activation]);
        return (bool)$query->fetchColumn();
    }

    /** Dispatch at most one committed ticket under the same lock as other MAX senders. */
    public static function run(PDO $db, string $activation, callable $deliver, bool $work = false): array
    {
        if ($db->inTransaction()) throw new RuntimeException('TICKET_MAX_AFTER_COMMIT_ONLY');
        if ((int)$db->query("SELECT GET_LOCK('".self::LOCK."',0)")->fetchColumn() !== 1) {
            return ['status'=>'busy'];
        }
        try {
            // A previous process lost its receipt. Preserve that attempt for reconciliation.
            $db->prepare("UPDATE feedback_ticket_max_deliveries SET status='uncertain',result_code='TICKET_MAX_INTERRUPTED'
                WHERE activation=? AND status='sending'")->execute([$activation]);
            $revisionColumn = $work ? 'ticket_revision' : '0 AS ticket_revision';
            $revisionFilter = $work ? ' AND ticket_revision=?' : '';
            $order = $work ? ',ticket_revision' : '';
            $query = $db->prepare("SELECT ticket_id,attempts,$revisionColumn FROM feedback_ticket_max_deliveries
                WHERE activation=? AND status='queued' AND available_at<=CURRENT_TIMESTAMP(6)
                ORDER BY available_at,ticket_id".$order." LIMIT 1");
            $query->execute([$activation]);
            $row = $query->fetch();
            if (!$row) return ['status'=>'idle'];

            $ticket = (int)$row['ticket_id'];
            $revision = (int)$row['ticket_revision'];
            $attempt = (int)$row['attempts'] + 1;
            $identity = $work ? [$ticket,$activation,$revision] : [$ticket,$activation];
            $claim = $db->prepare("UPDATE feedback_ticket_max_deliveries SET status='sending',attempts=?
                WHERE ticket_id=? AND activation=? AND status='queued'".$revisionFilter);
            $claim->execute([$attempt,...$identity]);
            if ($claim->rowCount() !== 1) return ['status'=>'busy'];

            try {
                $result = $deliver($ticket,$revision);
            } catch (Throwable) {
                $result = ['status'=>'uncertain','code'=>'TICKET_MAX_DISPATCH_EXCEPTION'];
            }
            $receipt = self::receipt($result, $attempt);
            $db->prepare("UPDATE feedback_ticket_max_deliveries
                SET status=?,remote_id=?,result_code=?,available_at=DATE_ADD(CURRENT_TIMESTAMP(6), INTERVAL ? SECOND)
                WHERE ticket_id=? AND activation=? AND status='sending'".$revisionFilter)
                ->execute([$receipt['status'],$receipt['remote_id'],$receipt['code'],$receipt['delay'],...$identity]);
            return ['status'=>$receipt['status'],'ticket'=>$ticket,'attempt'=>$attempt,'code'=>$receipt['code']]
                + ($work ? ['revision'=>$revision] : []);
        } finally {
            $db->query("SELECT RELEASE_LOCK('".self::LOCK."')")->fetchColumn();
        }
    }

    private static function receipt(array $result, int $attempt): array
    {
        $code = $result['code'] ?? '';
        $code = is_string($code) && preg_match('/^[A-Z_]{1,64}$/D', $code) ? $code : 'TICKET_MAX_UNKNOWN';
        $id = $result['remote_id'] ?? null;
        if (($result['status'] ?? '') === 'accepted' && is_string($id) && $id !== '') {
            return ['status'=>'accepted','remote_id'=>$id,'code'=>$code,'delay'=>0];
        }
        // MAX rate limiting, DNS and connect failures are known to precede delivery.
        $retry = ($result['http_status'] ?? null) === 429
            || (($result['http_status'] ?? null) === null && in_array($result['curl_errno'] ?? null, [6,7], true));
        $status = ($result['status'] ?? null) === 'failed' || $retry ? 'failed' : 'uncertain';
        if ($retry && $attempt < self::MAX_ATTEMPTS) {
            return ['status'=>'queued','remote_id'=>null,'code'=>$code,'delay'=>30 * (2 ** ($attempt - 1))];
        }
        return ['status'=>$status,'remote_id'=>null,'code'=>$code,'delay'=>0];
    }
}
