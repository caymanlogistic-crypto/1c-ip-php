<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';
require APP_ROOT.'/modules/integrations/native/php/onec/ReadOnly.php';

use Modules\Integrations\{YakovlevCorporateEndpoint as Endpoint, YakovlevSandbox as Client};
use NativeOnec\Reader;

function check(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

function rejected(callable $run, string $code): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        check($error->getMessage() === $code, 'Unexpected failure '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected refusal '.$code);
}

$id = '11111111-1111-1111-1111-111111111111';
$requests = [];
$exchange = static function (string $method, string $url) use ($id, &$requests): array {
    check($method === 'GET', 'A write reached transport');
    $requests[] = $url;
    return [200, ['Ref_Key' => $id]];
};

putenv('IPPHP_YAKOVLEV_ODATA');
$legacy = new Client([], $id, 1, exchange: $exchange, production: true);
check($legacy->get('invoice', $id) === ['Ref_Key' => $id], 'Legacy read failed');
check(str_starts_with($requests[0], Client::PRODUCTION_BASE), 'Legacy production address changed');

putenv('IPPHP_YAKOVLEV_ODATA=corporate-read');
putenv('IPPHP_YAKOVLEV_ODATA_BASE=https://ONEC.example.invalid:443/yakovlev');
$caPath = '/etc/onec-test-'.bin2hex(random_bytes(6)).'/trusted.pem';
putenv('IPPHP_YAKOVLEV_ODATA_CA='.$caPath);
putenv('APP_STAND=task');
rejected(Endpoint::configured(...), 'YAKOVLEV_CORPORATE_CONFIG');
putenv('APP_STAND=ui');

$corporateBase = 'https://onec.example.invalid/yakovlev/odata/standard.odata/';
$endpointType = new ReflectionClass(Endpoint::class);
$readOnlyFixture = $endpointType->newInstanceWithoutConstructor();
$endpointType->getConstructor()->invoke($readOnlyFixture,$corporateBase,$caPath,false);
$admission = ['base'=>$corporateBase,'rental_upd_month'=>'2026-12'];
$rentalWriter = $readOnlyFixture->rentalClosing('2026-12',$admission);
$rentalWriter->requireMethod('POST','sale');
$rentalWriter->requireMethod('POST','upd');
foreach (['invoice','party','contract'] as $group) {
    rejected(fn() => $rentalWriter->requireMethod('POST',$group), 'YAKOVLEV_CORPORATE_WRITE_NOT_ENABLED');
}
rejected(fn() => $readOnlyFixture->requireMethod('POST','sale'), 'YAKOVLEV_CORPORATE_WRITE_NOT_ENABLED');
rejected(fn() => $readOnlyFixture->rentalClosing('2026-11',$admission), 'YAKOVLEV_RENT_UPD_ADMISSION');
rejected(fn() => $readOnlyFixture->rentalClosing('2026-12',array_replace($admission,['base'=>Client::PRODUCTION_BASE])),
    'YAKOVLEV_RENT_UPD_ADMISSION');
$sent = [];
$approvedClient = new Client([],$id,1,exchange:static function(string $method,string $url,array $headers,array $body) use (&$sent,$corporateBase): array {
    check($method==='POST' && str_starts_with($url,$corporateBase), 'Write was routed outside the approved transport');
    $sent[]=$url;
    return [201,['Ref_Key'=>$body['Ref_Key']]];
},closing:['sale'=>$id]);
(new ReflectionProperty(Client::class,'corporateEndpoint'))->setValue($approvedClient,$rentalWriter);
$approvedClient->create('sale',['Ref_Key'=>$id]);
rejected(fn() => $approvedClient->create('sale',['Ref_Key'=>'22222222-2222-2222-2222-222222222222']),
    'ONEC_MONTHLY_SCOPE');
check(count($sent)===1,'The monthly writer dispatched an unreserved document');
echo "Monthly rental release admission is limited to the approved month, endpoint and document types\n";

if (PHP_OS_FAMILY !== 'Linux') {
    rejected(Endpoint::configured(...), 'YAKOVLEV_CORPORATE_CONFIG');
    echo "Yakovlev legacy endpoint and platform guard OK\n";
    exit;
}

$endpoint = Endpoint::configured();
check($endpoint->base === $corporateBase, 'Configured publication was not canonicalized');
$client = new Client([], $id, 1, exchange: $exchange, production: true);
check($client->get('invoice', $id) === ['Ref_Key' => $id], 'Corporate read failed');
check(str_starts_with($requests[1], $corporateBase), 'Corporate address differs from the configured publication');
rejected(fn() => $client->create('invoice', ['Ref_Key' => $id]), 'YAKOVLEV_CORPORATE_WRITE_NOT_ENABLED');
check(count($requests) === 2, 'The blocked action reached transport');

$demo = new Client([], $id, 1, exchange: $exchange);
$demo->get('invoice', $id);
check(str_starts_with($requests[2], Client::BASE), 'Corporate configuration changed the demo address');

$settingsFile = tempnam(APP_ROOT.'/runtime', 'yakovlev-endpoint-');
check($settingsFile !== false, 'Could not create an isolated settings fixture');
try {
    $rentSettings = new ReflectionMethod(Client::class, 'readRentInvoiceSettings');
    $settings = ['scope' => 'yakovlev-fixed-rent-invoice-draft', 'period' => '2027-01',
        'profile' => 'fixture', 'contracts' => []];
    file_put_contents($settingsFile, json_encode($settings + ['base' => Client::PRODUCTION_BASE], JSON_THROW_ON_ERROR));
    check($rentSettings->invoke(null, $settingsFile, '2027-01') === [], 'Legacy admission was accepted on the corporate origin');
    $settings['base'] = $corporateBase;
    file_put_contents($settingsFile, json_encode($settings, JSON_THROW_ON_ERROR));
    check($rentSettings->invoke(null, $settingsFile, '2027-01') === $settings, 'Corporate admission did not preserve the profile');
} finally {
    unlink($settingsFile);
}

if (!file_exists($caPath)) {
    rejected($endpoint->curlOptions(...), 'YAKOVLEV_CORPORATE_CA_UNAVAILABLE');
    $reader = Reader::yakovlev('fixture', 'fixture', corporateEndpoint: $endpoint);
    rejected(fn() => $reader->yakovlevReportPage('contracts', []), 'YAKOVLEV_CORPORATE_CA_UNAVAILABLE');
    check($reader->diagnostics[0]['failure_code'] === 'YAKOVLEV_CORPORATE_CA_UNAVAILABLE', 'CA failure was lost');
}

foreach (['', 'http://onec.example.invalid/yakovlev', 'https://user@onec.example.invalid/yakovlev',
          'https://onec.example.invalid/yakovlev?format=json', 'https://onec.example.invalid/yakovlev#fragment',
          'https://onec.example.invalid/yakovlev_odata/odata/standard.odata/',
          'https://onec.example.invalid/../yakovlev', 'https://onec.example.invalid:444/yakovlev'] as $unsafeBase) {
    putenv('IPPHP_YAKOVLEV_ODATA_BASE='.$unsafeBase);
    rejected(Endpoint::configured(...), 'YAKOVLEV_CORPORATE_CONFIG');
}
putenv('IPPHP_YAKOVLEV_ODATA_BASE='.$corporateBase);
putenv('IPPHP_YAKOVLEV_ODATA_CA=../relative.pem');
rejected(Endpoint::configured(...), 'YAKOVLEV_CORPORATE_CONFIG');
putenv('IPPHP_YAKOVLEV_ODATA_CA='.$caPath);

putenv('IPPHP_YAKOVLEV_ODATA=corporate-read-write');
Endpoint::configured()->requireMethod('POST');
$scoped = new Client([], $id, 1, exchange: $exchange, production: true,
    closing: ['invoice' => '22222222-2222-2222-2222-222222222222', 'rent_invoice' => true]);
rejected(fn() => $scoped->create('invoice', ['Ref_Key' => $id]), 'ONEC_MONTHLY_SCOPE');
check(count($requests) === 3, 'A write escaped the existing scoped check');

putenv('IPPHP_YAKOVLEV_ODATA=https://other.invalid');
rejected(Endpoint::configured(...), 'YAKOVLEV_CORPORATE_CONFIG');
echo "Yakovlev corporate read routing, CA and write guards OK\n";
