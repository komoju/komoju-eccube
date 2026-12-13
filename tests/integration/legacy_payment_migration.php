<?php

// Run from the EC-CUBE root with the plugin installed. Only touches in-memory SQLite.
use Doctrine\DBAL\DriverManager;
use Eccube\Exception\PluginException;
use Plugin\Komoju42\PluginManager;
use Plugin\Komoju42\Service\Method\KomojuPayment;

require getcwd() . '/vendor/autoload.php';

function shop(bool $withDestination)
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $columns = 'id INTEGER PRIMARY KEY, name TEXT, sort_no INTEGER, disp_name TEXT, enabled INTEGER, payment_id INTEGER';
    $db->executeStatement("CREATE TABLE plg_komoju_multi_pays ($columns)");
    if ($withDestination) {
        $db->executeStatement("CREATE TABLE plg_komoju_payments ($columns, visibility_before_disable BOOLEAN)");
    }
    $db->executeStatement('CREATE TABLE dtb_payment (id INTEGER PRIMARY KEY, method_class TEXT, visible BOOLEAN)');
    $db->insert('dtb_payment', ['id' => 27, 'method_class' => 'Plugin\Komoju42\Service\Method\KomojuMultiPay', 'visible' => 0]);
    $db->insert('dtb_payment', ['id' => 28, 'method_class' => 'OtherProvider', 'visible' => 1]);
    $db->executeStatement("INSERT INTO plg_komoju_multi_pays VALUES (8, 'paypay', 3, 'Shop wallet', 1, 27)");
    return $db;
}

$manager = new PluginManager();
foreach (['rename', 'copy', 'retry', 'already migrated'] as $scenario) {
    $db = shop($scenario !== 'rename');
    if ($scenario === 'retry' || $scenario === 'already migrated') {
        $db->executeStatement('INSERT INTO plg_komoju_payments SELECT *, NULL FROM plg_komoju_multi_pays');
    }
    if ($scenario === 'already migrated') {
        $db->executeStatement('DROP TABLE plg_komoju_multi_pays');
    }
    $manager->migration($db, 'Komoju42');
    $manager->migration($db, 'Komoju42');
    $matched = $db->fetchOne('SELECT COUNT(*) FROM plg_komoju_payments kp JOIN dtb_payment p ON p.id = kp.payment_id
        WHERE kp.id = 8 AND kp.name = ? AND kp.sort_no = 3 AND kp.disp_name = ? AND kp.enabled = 1
        AND kp.visibility_before_disable IS NULL AND p.visible = 0 AND p.method_class = ?',
        ['paypay', 'Shop wallet', KomojuPayment::class]);
    if ((int) $matched !== 1 || $db->createSchemaManager()->tablesExist(['plg_komoju_multi_pays'])
        || $db->fetchOne('SELECT method_class FROM dtb_payment WHERE id = 28') !== 'OtherProvider') {
        throw new RuntimeException("Payment migration failed: $scenario");
    }
}

foreach ([[8, 'card', null], [9, 'paypay', null], [9, 'card', 27], [9, 'card', 28]] as [$id, $name, $payment]) {
    $db = shop(true);
    $db->insert('plg_komoju_payments', ['id' => $id, 'name' => $name, 'payment_id' => $payment]);
    try {
        $manager->migration($db, 'Komoju42');
        throw new RuntimeException('Conflicting or foreign payment accepted');
    } catch (PluginException $e) {
        if ($db->fetchOne('SELECT name FROM plg_komoju_multi_pays') !== 'paypay'
            || $db->fetchFirstColumn('SELECT name FROM plg_komoju_payments') !== [$name]) {
            throw new RuntimeException('Conflict changed the source or destination');
        }
    }
}
echo "Legacy payment migration passed.\n";
