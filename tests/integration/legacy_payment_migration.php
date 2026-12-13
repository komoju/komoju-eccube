<?php

// Run from the EC-CUBE root with the plugin installed. Only touches in-memory SQLite.
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Plugin\Komoju42\DoctrineMigrations\Version20260415120000;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Psr\Log\NullLogger;

require getcwd() . '/vendor/autoload.php';

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$db->executeStatement('CREATE TABLE plg_komoju_multi_pays (
    id INTEGER PRIMARY KEY, name TEXT, sort_no INTEGER, disp_name TEXT, enabled INTEGER, payment_id INTEGER
)');
$db->executeStatement('CREATE TABLE plg_komoju_payments (
    id INTEGER PRIMARY KEY, name TEXT, sort_no INTEGER, disp_name TEXT, enabled INTEGER,
    visibility_before_disable BOOLEAN, payment_id INTEGER
)');
$db->executeStatement('CREATE TABLE dtb_payment (id INTEGER PRIMARY KEY, method_class TEXT, visible BOOLEAN)');
$db->insert('dtb_payment', ['id' => 27, 'method_class' => 'Plugin\Komoju42\Service\Method\KomojuMultiPay', 'visible' => 0]);
$db->executeStatement("INSERT INTO plg_komoju_multi_pays VALUES (8, 'paypay', 3, 'Shop wallet', 1, 27)");

$migration = new Version20260415120000($db, new NullLogger());
$migration->up(new Schema());
foreach ($migration->getSql() as $query) {
    $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
}

$matched = $db->fetchOne('SELECT COUNT(*) FROM plg_komoju_payments kp JOIN dtb_payment p ON p.id = kp.payment_id
    WHERE kp.id = 8 AND kp.name = ? AND kp.sort_no = 3 AND kp.disp_name = ? AND kp.enabled = 1
    AND kp.visibility_before_disable IS NULL AND p.visible = 0 AND p.method_class = ?',
    ['paypay', 'Shop wallet', KomojuPayment::class]);
if ((int) $matched !== 1 || $db->createSchemaManager()->tablesExist(['plg_komoju_multi_pays'])) {
    throw new RuntimeException('Legacy payment migration did not preserve the shop payment mapping.');
}
echo "Legacy payment migration passed.\n";
