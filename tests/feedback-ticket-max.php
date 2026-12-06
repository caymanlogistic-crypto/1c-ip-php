<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

set_exception_handler(static function(Throwable $error): never {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
});

use App\{DB, FeedbackTickets};
use Modules\Integrations\{FeedbackTicketMaxDelivery, ServerFeedbackTicketMax};

function checkTicketMax(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

$db = DB::pdo();
checkTicketMax(!getenv('APP_STAND') && $db->query('SELECT DATABASE()')->fetchColumn() === 'ipphp_task_ticketmax',
    'Use the isolated ticket/MAX test database');
checkTicketMax(FeedbackTicketMaxDelivery::available($db), 'Delivery migration is present');
checkTicketMax(ServerFeedbackTicketMax::run($db) === ['status'=>'disabled'], 'Local delivery must be disabled');
$user = $db->query("SELECT id,name FROM users WHERE username='feedback-manager@example.test'")->fetch();
checkTicketMax(is_array($user), 'Synthetic manager exists');

$activation = bin2hex(random_bytes(16));
$otherActivation = bin2hex(random_bytes(16));
$create = static function(string $suffix, ?string $binding = null) use ($db, $user): array {
    $request = ['description'=>'Проверка MAX '.$suffix,'key'=>bin2hex(random_bytes(16))];
    $ticket = DB::transaction(static function() use ($db,$user,$request,$binding): int {
        $id = FeedbackTickets::create($user,$request,[]);
        if ($binding !== null) FeedbackTicketMaxDelivery::enqueue($db,$id,$binding);
        return $id;
    });
    return [$ticket,$request];
};
$find = static function(int $ticket) use ($db): array|false {
    $query = $db->prepare('SELECT status,attempts,remote_id,result_code,available_at>CURRENT_TIMESTAMP(6) AS retry_waiting
        FROM feedback_ticket_max_deliveries WHERE ticket_id=?');
    $query->execute([$ticket]);
    return $query->fetch();
};

[$disabled] = $create('без допуска');
checkTicketMax($find($disabled) === false, 'A saved ticket without admission never enters the queue');
[$accepted,$request] = $create('accepted',$activation);
checkTicketMax(FeedbackTickets::create($user,$request,[]) === $accepted, 'Ticket replay returns the same committed ID');
checkTicketMax((int)$db->query('SELECT COUNT(*) FROM feedback_ticket_max_deliveries WHERE ticket_id='.(int)$accepted)->fetchColumn() === 1,
    'Only one delivery per ticket');

$sent = [];
$send = static function(int $id) use ($db,$find,&$sent): array {
    checkTicketMax(!$db->inTransaction() && $find($id)['status'] === 'sending', 'Sender sees only the committed claim');
    checkTicketMax((bool)$db->query("SELECT IS_USED_LOCK('ipphp-provider:max')=CONNECTION_ID()")->fetchColumn(),
        'The common provider lock covers delivery');
    $sent[] = $id;
    return ['status'=>'accepted','code'=>'MAX_ACCEPTED','remote_id'=>'test-receipt'];
};
$receipt = FeedbackTicketMaxDelivery::run($db,$activation,$send);
checkTicketMax($receipt['status'] === 'accepted' && $find($accepted)['remote_id'] === 'test-receipt', 'Acceptance receipt is saved');
checkTicketMax(FeedbackTicketMaxDelivery::run($db,$activation,$send)['status'] === 'idle' && $sent === [$accepted],
    'Accepted ticket is never sent twice');
checkTicketMax(ServerFeedbackTicketMax::text($accepted) === "Новый тикет 1С-ИП №".$accepted.
    "\nhttps://ui.89.208.213.14.sslip.io/administration/tickets?ticket=".$accepted, 'Notice contains a ticket number and an admin deep link only');

[$failed] = $create('rate-limit',$activation);
$rateLimited = static fn(int $id): array => ['status'=>'failed','code'=>'MAX_REJECTED','http_status'=>429];
checkTicketMax(FeedbackTicketMaxDelivery::run($db,$activation,$rateLimited)['status'] === 'queued'
    && (int)$find($failed)['retry_waiting'] === 1 && (int)$find($failed)['attempts'] === 1, '429 schedules safe retry');
checkTicketMax(FeedbackTicketMaxDelivery::run($db,$activation,$send)['status'] === 'idle', 'The retry interval is respected');
$db->prepare('UPDATE feedback_ticket_max_deliveries SET available_at=CURRENT_TIMESTAMP(6) WHERE ticket_id=?')->execute([$failed]);
$unknown = static fn(int $id): array => ['status'=>'uncertain','code'=>'MAX_ACCEPTANCE_UNKNOWN','curl_errno'=>28];
checkTicketMax(FeedbackTicketMaxDelivery::run($db,$activation,$unknown)['status'] === 'uncertain', 'Timeout has unknown acceptance');

[$interrupted] = $create('interrupted',$activation);
$db->prepare("UPDATE feedback_ticket_max_deliveries SET status='sending' WHERE ticket_id=?")->execute([$interrupted]);
[$outside] = $create('outside',$otherActivation);
checkTicketMax(FeedbackTicketMaxDelivery::run($db,$activation,$send)['status'] === 'idle', 'Unknown and old activations are not replayed');
checkTicketMax($find($interrupted)['result_code'] === 'TICKET_MAX_INTERRUPTED'
    && $find($outside)['status'] === 'queued' && $sent === [$accepted], 'Interrupted and other-activation receipts are preserved');

echo "PASS: local sends disabled, committed-only singleton delivery, rate-limit retry, unknown outcome and activation isolation.\n";
