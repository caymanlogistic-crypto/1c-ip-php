<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\RentalUI;

$_SESSION=['rental_notice'=>'Выпуск счетов запущен.'];
if (RentalUI::notice()!=='' || isset($_SESSION['rental_notice'])) {
    throw new RuntimeException('An old pending invoice-start notice must be consumed without rendering.');
}

$_SESSION=['rental_notice'=>'Не удалось получить ответ от 1С.'];
if (!str_contains(RentalUI::notice(),'Не удалось получить ответ от 1С.') || isset($_SESSION['rental_notice'])) {
    throw new RuntimeException('An error must still be shown once.');
}

$_SESSION=['rental_notice'=>'Откат счетов запущен.'];
if (RentalUI::takeNotice()!=='Откат счетов запущен.' || RentalUI::takeNotice()!==null) {
    throw new RuntimeException('The old registry must still show a pending rollback notice once.');
}

echo "Variable expense notices OK\n";
