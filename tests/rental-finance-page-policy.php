<?php
declare(strict_types=1);

use App\{DB, Menu, PagePolicy};
use Modules\Rental\{DocumentSchedulePage, MonthlyRentReconciliationPage, UpdCard};

require dirname(__DIR__).'/app/bootstrap.php';

if (getenv('APP_STAND')) throw new RuntimeException('Run this test in an isolated local database.');
$db = DB::pdo();
if (!preg_match('/\Aip_ya_php_scratch_[a-z0-9_]+\z/D', (string)$db->query('SELECT DATABASE()')->fetchColumn())) {
    throw new RuntimeException('An isolated scratch database is required.');
}

$db->beginTransaction();
try {
    $addUser = $db->prepare('INSERT INTO users (username,name,role,password_hash,active) VALUES (?,?,?,?,1)');
    $users = [];
    foreach (['accountant','manager'] as $role) {
        $addUser->execute(['finance-policy-'.bin2hex(random_bytes(6)), 'Finance policy fixture', $role, 'unused']);
        $users[$role] = (int)$db->lastInsertId();
    }

    $db->exec("UPDATE roles SET grants_configured=1 WHERE id IN ('accountant','manager')");
    $db->exec("DELETE FROM role_page_grants WHERE role_id IN ('accountant','manager')
        AND page_key IN ('rental.invoice-list','rental.invoices')");
    $writeGrant = $db->prepare('INSERT INTO role_page_grants (role_id,page_key,level) VALUES (?,?,?)');
    $writeGrant->execute(['accountant','rental.invoice-list',2]);
    $writeGrant->execute(['manager','rental.invoice-list',2]);
    $accountant = ['role'=>'accountant','role_id'=>'accountant','workflow_role'=>'accountant','grants_configured'=>1];

    $_SESSION=['user_id'=>$users['accountant'],'auth_version'=>1];
    if (!Menu::allowed(DocumentSchedulePage::MENU_KEY,$accountant)
        || !Menu::allowed(MonthlyRentReconciliationPage::MENU_KEY,$accountant)) {
        throw new RuntimeException('The fixtures must represent visible menu routes.');
    }
    PagePolicy::guard(DocumentSchedulePage::ROUTE,'GET');
    PagePolicy::guard(MonthlyRentReconciliationPage::ROUTE,'GET');
    PagePolicy::guard(UpdCard::ROUTE,'GET');

    $denied = static function(string $route,string $method='GET'): void {
        try {
            PagePolicy::guard($route,$method);
        } catch (RuntimeException $error) {
            if ($error->getCode()===403) return;
            throw $error;
        }
        throw new RuntimeException("Expected 403 for $method $route");
    };
    $denied(DocumentSchedulePage::ROUTE,'POST');
    $denied(MonthlyRentReconciliationPage::ROUTE,'POST');
    $denied('/rental/unregistered-finance-page');

    $db->exec("UPDATE role_page_grants SET page_key='rental.invoices',level=1
        WHERE role_id='accountant' AND page_key='rental.invoice-list'");
    PagePolicy::guard(DocumentSchedulePage::ROUTE,'GET');
    PagePolicy::guard(UpdCard::ROUTE,'GET');
    $denied(MonthlyRentReconciliationPage::ROUTE);
    $db->exec("DELETE FROM role_page_grants WHERE role_id='accountant' AND page_key='rental.invoices'");
    $denied(DocumentSchedulePage::ROUTE);

    $_SESSION=['user_id'=>$users['manager'],'auth_version'=>1];
    $denied(DocumentSchedulePage::ROUTE);
    $denied(MonthlyRentReconciliationPage::ROUTE);
    echo "Finance menu routes honor configured page access\n";
} finally {
    $db->rollBack();
}
