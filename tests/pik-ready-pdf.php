<?php
declare(strict_types=1);

require dirname(__DIR__).'/modules/integrations/Support.php';
require dirname(__DIR__).'/modules/integrations/native/php/pik/Client.php';

$GLOBALS['IPPHP_EMBEDDED_NATIVE'] = true;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function client(array $steps): PikComfort\Client
{
    return new PikComfort\Client('fixture-token',0,3,static function(string $url,?string $account,?string $body,bool $binary) use (&$steps): array {
        $step = array_shift($steps);
        verify(is_array($step), 'Unexpected repeated PIK request');
        verify($binary === $step['binary'] && $body === null && $url === $step['url'], 'Expected the planned GET only');
        verify($binary ? $account === null : $account === 'account-1', 'Keep the receipt account binding');
        return $step['response'];
    });
}

function source(string $status, ?string $url = null): array
{
    return ['binary'=>false,'url'=>PikComfort\API.'request-bill/?account_id=account-1&end_date=2026-12-01',
        'response'=>['status'=>200,'body'=>json_encode(['status'=>$status,'receipt_url'=>$url],JSON_THROW_ON_ERROR)]];
}

function storage(string $url, string $body, int $status = 200, string $mime = 'application/pdf', int $errno = 0): array
{
    return ['binary'=>true,'url'=>$url,'response'=>['body'=>$body,'status'=>$status,'content_type'=>$mime,'errno'=>$errno]];
}

function expectStop(PikComfort\Client $client,array $receipt,string $message,int $requests,bool $statusOnly=false): void
{
    try {
        PikComfort\receiptPdf($client,'account-1',$receipt,'',25,
            static fn(string $url, string $file): array => ['hash'=>hash('sha256',$client->pdfBytes($url))],$statusOnly);
        throw new RuntimeException('Expected PIK to stop');
    } catch (PikComfort\ExportError $error) {
        verify($error->getMessage()===$message && $client->requestCount===$requests, 'Unexpected PIK stop or network retry');
    }
}

$receipt = ['_uid'=>'receipt-1','period'=>'2026-12-01'];
$oldLink = 'https://storage.pik-software.ru/old-test.pdf';
$newLink = 'https://storage.pik-software.ru/fresh-test.pdf';
$original = "%PDF-1.7\nSynthetic transport fixture\n%%EOF";

// The registered worker callback must preserve the bytes when the fresh link becomes usable.
$worker = client([source('SUCCESS',$oldLink),storage($oldLink,''),source('SUCCESS',$newLink),storage($newLink,$original)]);
$workerDeadline = hrtime(true)/1e9+25;
$GLOBALS['ONLINE_DEADLINE'] = $workerDeadline;
$result = PikComfort\receiptPdf($worker,'account-1',$receipt,'',30,
    static fn(string $url, string $file): array => ['body_base64'=>base64_encode($worker->pdfBytes($url)),'name'=>$file]);
verify($worker->requestCount===4 && $GLOBALS['ONLINE_DEADLINE']===$workerDeadline
    && $result===['body_base64'=>base64_encode($original),'name'=>'2026-12_receipt-1.pdf'],
    'Empty storage must allow one bounded fresh status and one fresh download');
unset($GLOBALS['ONLINE_DEADLINE']);

// The portal path writes the same original through Client::pdf() and retains its hash contract.
$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pik-ready-test-'.bin2hex(random_bytes(6));
verify(mkdir($directory,0700),'Cannot create the test PDF directory');
$file = $directory.DIRECTORY_SEPARATOR.'2026-12_receipt-1.pdf';
try {
    $portal = client([source('SUCCESS',$oldLink),storage($oldLink,''),source('SUCCESS',$newLink),storage($newLink,$original)]);
    $result = PikComfort\receiptPdf($portal,'account-1',$receipt,$directory,25);
    verify($portal->requestCount===4 && file_get_contents($file)===$original && $result['sha256']===hash('sha256',$original),
        'The portal must write the original PDF once, after a fresh ready link');
} finally {
    if (is_file($file)) unlink($file);
    rmdir($directory);
}

foreach ([
    [storage($oldLink,'<html>login</html>',200,'text/html'),'Downloaded response is not PDF'],
    [storage($oldLink,'',200,'text/html'),'Downloaded response is not PDF'],
    [storage($oldLink,'',200,'application/octet-stream'),'Downloaded response is not PDF'],
    [storage($oldLink,'',204),'Downloaded response is not PDF'],
    [storage($oldLink,'',401),'HTTP 401: sign in again'],
    [storage($oldLink,'',429),'HTTP 429'],
    [storage($oldLink,'',0,'application/pdf',28),'Network/TLS error (cURL 28)'],
] as [$failure,$message]) {
    expectStop(client([source('SUCCESS',$oldLink),$failure]),$receipt,$message,2);
}

$GLOBALS['ONLINE_DEADLINE'] = hrtime(true)/1e9+3;
expectStop(client([source('SUCCESS',$oldLink),storage($oldLink,'')]),$receipt,'PIK_PDF_STORAGE_EMPTY',2);
unset($GLOBALS['ONLINE_DEADLINE']);
expectStop(client([source('PENDING')]),$receipt,'PIK_RECEIPT_NOT_READY',1,true);
expectStop(client([source('SUCCESS',$oldLink),storage($oldLink,''),source('PENDING')]),$receipt,'PIK_RECEIPT_NOT_READY',3,true);
expectStop(client([source('SUCCESS',$oldLink),storage($oldLink,''),source('SUCCESS',$newLink),storage($newLink,'')]),
    $receipt,'PIK_PDF_STORAGE_EMPTY',4);

echo "PIK ready PDF storage checks passed\n";
