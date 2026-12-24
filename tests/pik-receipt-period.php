<?php
declare(strict_types=1);

require dirname(__DIR__).'/modules/integrations/Support.php';
require dirname(__DIR__).'/modules/integrations/native/php/pik/Client.php';

$GLOBALS['IPPHP_EMBEDDED_NATIVE'] = true;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

foreach (['2026-12-01'=>'2026-12-01', '2026-12-24'=>'2026-12-01', '2024-02-29'=>'2024-02-01'] as $period => $firstDay) {
    $pdfUrl = 'https://storage.pik-software.ru/fixture.pdf';
    $client = new PikComfort\Client('fixture-token', 0, 3,
        static function(string $url, ?string $account, ?string $body, bool $binary) use ($firstDay, $pdfUrl): array {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            verify(parse_url($url, PHP_URL_PATH) === '/request-bill/', 'Unexpected PIK receipt endpoint');
            verify($query === ['account_id'=>'account-1', 'end_date'=>$firstDay], 'Send the first day of the PIK receipt period');
            verify($account === 'account-1' && $body === null && !$binary, 'Keep the original GET and exact account binding');
            return ['status'=>200, 'body'=>json_encode(['status'=>'SUCCESS','receipt_url'=>$pdfUrl], JSON_THROW_ON_ERROR)];
        });
    $result = PikComfort\receiptPdf($client, 'account-1', ['_uid'=>'receipt-1', 'period'=>$period], '', 0,
        static function(string $url, string $filename) use ($pdfUrl, $firstDay): array {
            verify($url === $pdfUrl && $filename === substr($firstDay, 0, 7).'_receipt-1.pdf',
                'Keep the link bound to the period and receipt identifier');
            return ['status'=>'downloaded'];
        });
    verify($result === ['status'=>'downloaded'] && $client->requestCount === 1, 'Expected one request and the ready PDF link');
}

$client = new PikComfort\Client('fixture-token', 0, 3,
    static function(): never { throw new RuntimeException('An invalid period must not cause a network request'); });
try {
    PikComfort\receiptPdf($client, 'account-1', ['_uid'=>'receipt-1', 'period'=>'2026-02-31'], '');
    throw new RuntimeException('Expected an invalid-calendar-date error');
} catch (PikComfort\ExportError $error) {
    verify($error->getMessage() === 'Invalid receipt date' && $client->requestCount === 0,
        'An invalid period must stop before transport');
}

echo "PIK receipt period checks passed\n";
