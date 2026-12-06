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

    public static function enqueue(PDO $db, int $ticket, string $activation): void
    {
        if (!$db->inTransaction()) throw new RuntimeException('TICKET_MAX_ENQUEUE_REQUIRES_TRANSACTION');
        $db->prepare('INSERT INTO feedback_ticket_max_deliveries(ticket_id,activation) VALUES (?,?)')
            ->execute([$ticket,$activation]);
    }

    /** Dispatch at most one committed ticket under the same lock as other MAX senders. */
    public static function run(PDO $db, string $activation, callable $deliver): array
    {
        if ($db->inTransaction()) throw new RuntimeException('TICKET_MAX_AFTER_COMMIT_ONLY');
        if ((int)$db->query("SELECT GET_LOCK('".self::LOCK."',0)")->fetchColumn() !== 1) {
            return ['status'=>'busy'];
        }
        try {
            // A previous process lost its receipt. Preserve that attempt for reconciliation.
            $db->prepare("UPDATE feedback_ticket_max_deliveries SET status='uncertain',result_code='TICKET_MAX_INTERRUPTED'
                WHERE activation=? AND status='sending'")->execute([$activation]);
            $query = $db->prepare("SELECT ticket_id,attempts FROM feedback_ticket_max_deliveries
                WHERE activation=? AND status='queued' AND available_at<=CURRENT_TIMESTAMP(6)
                ORDER BY available_at,ticket_id LIMIT 1");
            $query->execute([$activation]);
            $row = $query->fetch();
            if (!$row) return ['status'=>'idle'];

            $ticket = (int)$row['ticket_id'];
            $attempt = (int)$row['attempts'] + 1;
            $claim = $db->prepare("UPDATE feedback_ticket_max_deliveries SET status='sending',attempts=?
                WHERE ticket_id=? AND activation=? AND status='queued'");
            $claim->execute([$attempt,$ticket,$activation]);
            if ($claim->rowCount() !== 1) return ['status'=>'busy'];

            try {
                $result = $deliver($ticket);
            } catch (Throwable) {
                $result = ['status'=>'uncertain','code'=>'TICKET_MAX_DISPATCH_EXCEPTION'];
            }
            $receipt = self::receipt($result, $attempt);
            $db->prepare("UPDATE feedback_ticket_max_deliveries
                SET status=?,remote_id=?,result_code=?,available_at=DATE_ADD(CURRENT_TIMESTAMP(6), INTERVAL ? SECOND)
                WHERE ticket_id=? AND activation=? AND status='sending'")
                ->execute([$receipt['status'],$receipt['remote_id'],$receipt['code'],$receipt['delay'],$ticket,$activation]);
            return ['status'=>$receipt['status'],'ticket'=>$ticket,'attempt'=>$attempt,'code'=>$receipt['code']];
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
