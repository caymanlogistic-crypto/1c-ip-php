<?php
declare(strict_types=1);

namespace NativeOnec {
    function hrtime(bool $asNumber = false): int|array
    {
        return $asNumber ? $GLOBALS['yakovlevTestClock'] : [0, $GLOBALS['yakovlevTestClock']];
    }
}

namespace {
    use Modules\Integrations\YakovlevImport;
    use NativeOnec\Reader;

    require dirname(__DIR__).'/app/bootstrap.php';
    require APP_ROOT.'/modules/integrations/native/php/onec/ReadOnly.php';

    function assertBudget(bool $condition, string $message): void
    {
        if (!$condition) {
            fwrite(STDERR, $message.PHP_EOL);
            exit(1);
        }
    }

    function expectTimeLimit(callable $run): void
    {
        try {
            $run();
        } catch (RuntimeException $error) {
            assertBudget($error->getMessage() === 'TIME_LIMIT', 'Unexpected code '.$error->getMessage());
            return;
        }
        assertBudget(false, 'The read exceeded its allotted time without stopping');
    }

    function testReader(bool $partyImport): Reader
    {
        $GLOBALS['yakovlevTestClock'] = 1_000_000_000;
        $reader = Reader::yakovlev('fixture', 'fixture', partyImport: $partyImport);
        $fixture = new ReflectionProperty(Reader::class, 'fixture');
        $fixture->setValue($reader, static function (string $method, string $resource, array $query,
            array $headers, float $seconds, int $cap): array {
            assertBudget($method === 'GET' && $resource === 'Catalog_Контрагенты', 'Unexpected read route');
            assertBudget($seconds > 0 && $seconds <= 30, 'Invalid per-request time limit');
            assertBudget($cap === 8*1024*1024, 'Invalid response size limit');
            $GLOBALS['yakovlevTestClock'] += (int)round(min(2.5, $seconds)*1e9);
            $total = 1937;
            $offset = (int)$query['$skip'];
            $rows = [];
            for ($i = $offset; $i < min($total, $offset + (int)$query['$top']); $i++) {
                $rows[] = ['Ref_Key'=>sprintf('00000000-0000-0000-0000-%012x',$i + 1),
                    'DeletionMark'=>false, 'IsFolder'=>false];
            }
            return ['status'=>200, 'body'=>json_encode(['odata.count'=>$total,'value'=>$rows], JSON_THROW_ON_ERROR)];
        });
        return $reader;
    }

    $collect = new ReflectionMethod(YakovlevImport::class, 'collect');
    $default = testReader(false);
    expectTimeLimit(fn() => $collect->invoke(null, $default, 'parties', '', ''));
    assertBudget(count($default->requests) === 36, 'The default 90-second limit changed');

    $parties = testReader(true);
    $rows = $collect->invoke(null, $parties, 'parties', '', '');
    assertBudget(count($rows) === 1937 && count($parties->requests) === 39, 'The full catalog was not read');
    assertBudget($GLOBALS['yakovlevTestClock'] > 91_000_000_000, 'The fixture did not cross the previous deadline');
    $GLOBALS['yakovlevTestClock'] = 181_000_000_000;
    expectTimeLimit(fn() => $parties->yakovlevPage('parties', []));
    echo "Yakovlev catalog completed across 39 pages with the bounded party deadline\n";
}
