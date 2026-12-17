<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli' || getenv('APP_STAND')!=='ui' || $argc!==2
    || !preg_match('/\A[a-zA-Z0-9-]{16,100}\z/D',$argv[1])) exit(1);
require dirname(__DIR__).'/app/bootstrap.php';

try {
    \Modules\Rental\RentInvoiceRelease::work($argv[1]);
} catch (Throwable $error) {
    \App\SafeErrors::record($error);
    exit(1);
}
