<?php
declare(strict_types=1);

use App\DB;
use Modules\Rental\VacantAreasHistory;

if (PHP_SAPI !== 'cli' || !getenv('APP_DB_CONFIG_FILE')) exit(2);
require dirname(__DIR__).'/app/bootstrap.php';

try {
    [, $mode, $file, $sha] = array_pad($argv,4,'');
    if (!in_array($mode,['plan','apply'],true) || $argc !== 4 || !is_file($file) || filesize($file)>262144) {
        throw new RuntimeException('Использование: plan|apply <история.json> <sha256>');
    }
    $bytes = file_get_contents($file);
    if ($bytes === false || !hash_equals(hash('sha256',$bytes),$sha)) {
        throw new RuntimeException('SHA-256 не совпадает с проверенным файлом ставок.');
    }
    $document = json_decode($bytes,true,16,JSON_THROW_ON_ERROR);
    $rows = $document['rows'] ?? null;
    if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
        throw new RuntimeException('В файле нет проверенных строк.');
    }
    $apply = $mode === 'apply';
    $result = DB::transaction(static fn(): array => VacantAreasHistory::import(DB::pdo(),$rows,$apply));
    echo json_encode($result,JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $failure) {
    fwrite(STDERR,$failure->getMessage().PHP_EOL);
    exit(1);
}
