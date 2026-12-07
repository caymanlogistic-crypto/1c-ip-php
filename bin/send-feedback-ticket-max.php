<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\DB;
use Modules\Integrations\ServerFeedbackTicketMax;

try {
    if (PHP_SAPI !== 'cli' || !in_array(array_slice($argv, 1), [[], ['--prepare'], ['--prepare-work']], true)) {
        throw new RuntimeException('Использование: php bin/send-feedback-ticket-max.php [--prepare|--prepare-work]');
    }
    $result = isset($argv[1])
        ? ServerFeedbackTicketMax::prepare(DB::pdo(), $argv[1] === '--prepare-work')
        : ServerFeedbackTicketMax::run(DB::pdo());
    if (isset($argv[1]) || isset($result['ticket'])) {
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    }
} catch (Throwable $error) {
    $reference = App\SafeErrors::record($error);
    $code = $error->getMessage();
    $safeCode = preg_match('/^(TICKET_MAX_|WORKFLOW_MAX_)[A-Z_]{1,50}$/D', $code) ? ' '.$code : '';
    fwrite(STDERR, 'Очередь тикетов MAX. Код обращения '.$reference.$safeCode.PHP_EOL);
    exit(1);
}
