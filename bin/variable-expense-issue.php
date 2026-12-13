<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/app/bootstrap.php';

if (getenv('APP_STAND')!=='ui' || $argc<2 || $argc>3 || !preg_match('/\A[0-9a-f-]{36}\z/D',$argv[1])
    || !in_array($argv[2] ?? 'invoice',['invoice','upd'],true)) exit(1);
try {
    $scope=\Modules\Rental\VariableExpenseScope::fromInput($argv[3] ?? null);
    if (($argv[2] ?? 'invoice')==='upd') \Modules\Rental\VariableExpenseUpd::work($argv[1],$scope);
    else \Modules\Rental\VariableExpenseIssue::work($argv[1],$scope);
} catch (Throwable $error) {
    \App\SafeErrors::record($error);
    exit(1);
}
