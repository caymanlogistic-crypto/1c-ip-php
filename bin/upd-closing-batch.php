<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/app/bootstrap.php';

if (getenv('APP_STAND')!=='ui' || $argc!==3 || !preg_match('/\A[0-9a-f-]{36}\z/D',$argv[2])) exit(1);
try {
    \Modules\Rental\UpdClosingBatch::work(\Modules\Rental\UpdRegister::month($argv[1]),$argv[2]);
} catch (Throwable $error) {
    \App\SafeErrors::record($error);
    exit(1);
}
