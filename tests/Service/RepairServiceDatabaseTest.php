<?php

namespace Tests\Komoju42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use PDO;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Plugin\Komoju42\Service\RepairService;

class RepairServiceDatabaseTest extends TestCase
{
    private $db;
    private $service;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE dtb_payment (id INTEGER PRIMARY KEY, visible INTEGER NOT NULL DEFAULT 0,
            method_class TEXT DEFAULT ' . $this->db->quote(KomojuPayment::class) . ')');
        $this->db->exec('CREATE TABLE dtb_order (id INTEGER PRIMARY KEY, payment_id INTEGER REFERENCES dtb_payment(id))');
        $this->db->exec('CREATE TABLE dtb_payment_option (payment_id INTEGER REFERENCES dtb_payment(id), delivery_id INTEGER)');
        $this->db->exec('CREATE TABLE plg_komoju_payments (name TEXT, payment_id INTEGER REFERENCES dtb_payment(id))');
        $this->db->exec('CREATE TABLE plg_komoju_payments_backup (name TEXT PRIMARY KEY, payment_id INTEGER)');
        $this->db->exec('INSERT INTO dtb_payment (id) VALUES (1), (2), (3), (11)');
        $this->db->exec('INSERT INTO dtb_order VALUES (1, 1), (2, 2)');
        $this->db->exec('INSERT INTO dtb_payment_option VALUES (1, 1), (2, 1), (3, 1)');
        $this->db->exec("INSERT INTO plg_komoju_payments_backup VALUES ('credit_card', 1), ('paypay', 2), ('unused', 3)");

        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->method('tablesExist')->willReturnCallback(function ($tables) {
            foreach ((array)$tables as $table) {
                if (!$this->statement("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])->fetchColumn()) {
                    return false;
                }
            }
            return true;
        });
        $connection = $this->createMock(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schema);
        $connection->method('beginTransaction')->willReturnCallback([$this->db, 'beginTransaction']);
        $connection->method('isTransactionActive')->willReturnCallback([$this->db, 'inTransaction']);
        $connection->method('commit')->willReturnCallback([$this->db, 'commit']);
        $connection->method('rollBack')->willReturnCallback([$this->db, 'rollBack']);
        $connection->method('fetchOne')->willReturnCallback(function ($sql, $params = []) {
            return $this->statement($sql, $params)->fetchColumn();
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(function ($sql, $params = []) {
            return $this->statement($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        });
        $connection->method('executeStatement')->willReturnCallback(function ($sql, $params = []) {
            if (strpos($sql, 'DROP TABLE') === 0) {
                $this->assertFalse($this->db->inTransaction(), 'DDL would implicitly commit on MySQL.');
            }
            return $this->statement($sql, $params)->rowCount();
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $this->service = new RepairService($em, $this->createMock(EccubeConfig::class));
    }

    public function testRepairBeforeSyncKeepsReferencedPaymentsAndRecoveryMappings(): void
    {
        $summary = $this->service->repair();

        $this->assertSame(['credit_card', 'paypay'], $summary['pending_methods']);
        $this->assertTrue($this->service->hasBackupData());
        $this->assertSame([1, 2], $this->orderPaymentIds());
        $this->assertSame([1, 2, 3, 11], $this->ids('SELECT id FROM dtb_payment ORDER BY id'));
    }

    public function testChangingAvailabilityDefersAllWritesUntilBothMethodsArePresent(): void
    {
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('credit_card', 11)");
        $summary = $this->service->repair();
        $this->assertSame(['paypay'], $summary['pending_methods']);
        $this->assertSame(0, $summary['orders_relinked']);
        $this->assertSame(0, $summary['orphans_deleted']);
        $this->assertSame([1, 2], $this->orderPaymentIds());
        $this->assertTrue($this->service->hasBackupData());

        // The first replacement disappears in the sync that supplies the second.
        $this->db->exec('DELETE FROM plg_komoju_payments');
        $this->db->exec('INSERT INTO dtb_payment (id) VALUES (12)');
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('paypay', 12)");
        $retry = $this->service->repair();
        $this->assertSame(['credit_card'], $retry['pending_methods']);
        $this->assertSame([1, 2], $this->orderPaymentIds());
        $this->assertSame([1, 2, 3], $this->ids('SELECT payment_id FROM dtb_payment_option ORDER BY payment_id'));
        $this->assertTrue($this->service->hasBackupData());

        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('credit_card', 11)");
        $completed = $this->service->repair();
        $this->assertSame([], $completed['pending_methods']);
        $this->assertSame(2, $completed['orders_relinked']);
        $this->assertSame(3, $completed['orphans_deleted']);
        $this->assertSame([11, 12], $this->orderPaymentIds());
        $this->assertFalse($this->service->hasBackupData());
        $this->assertSame([11, 12], $this->ids('SELECT id FROM dtb_payment ORDER BY id'));
        $this->assertSame(0, (int)$this->statement('SELECT COUNT(*) FROM dtb_payment WHERE visible <> 0')->fetchColumn());

        $this->assertSame(0, $this->service->repair()['orders_relinked']);
        $this->assertSame([11, 12], $this->orderPaymentIds());
    }

    /** @dataProvider invalidMappings */
    public function testInvalidMappingDefersRepair(string $sql, array $pending): void
    {
        $this->supplyReplacements();
        $this->db->exec($sql);
        $summary = $this->service->repair();
        $this->assertSame($pending, $summary['pending_methods']);
        $this->assertSame(0, $summary['orders_relinked']);
        $this->assertSame(0, $summary['orphans_deleted']);
        $this->assertSame([1, 2, 3, 11, 12], $this->ids('SELECT id FROM dtb_payment ORDER BY id'));
        $this->assertSame([1, 2, 3], $this->ids('SELECT payment_id FROM dtb_payment_option ORDER BY payment_id'));
        $this->assertSame([1, 2], $this->orderPaymentIds());
        $this->assertTrue($this->service->hasBackupData());
    }

    public function invalidMappings(): array
    {
        return [
            'shared backup ID' => ["INSERT INTO plg_komoju_payments_backup VALUES ('legacy', 1)", ['credit_card', 'legacy']],
            'shared target ID' => ["INSERT INTO plg_komoju_payments VALUES ('legacy', 11)", ['credit_card']],
            'two targets' => ["INSERT INTO plg_komoju_payments VALUES ('credit_card', 3)", ['credit_card']],
            'other provider' => ["UPDATE dtb_payment SET method_class = 'Other' WHERE id = 11", ['credit_card']],
            'foreign source after valid source' => ["UPDATE dtb_payment SET method_class = 'Other' WHERE id = 2", ['paypay']],
            'foreign source without orders' => ["UPDATE dtb_payment SET method_class = 'Other' WHERE id = 3", ['unused']],
            'source with null provider' => ['UPDATE dtb_payment SET method_class = NULL WHERE id = 1', ['credit_card']],
            'foreign target without orders' => ["UPDATE plg_komoju_payments SET payment_id = 2 WHERE name = 'paypay';
                UPDATE dtb_payment SET method_class = 'Other' WHERE id = 12;
                INSERT INTO plg_komoju_payments VALUES ('unused', 12)", ['unused']],
            'shared unused source' => ["INSERT INTO plg_komoju_payments_backup VALUES ('legacy', 3)", ['legacy', 'unused']],
        ];
    }

    public function testMissingHistoricalPaymentCanStillBeReplaced(): void
    {
        $this->supplyReplacements();
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->db->exec('DELETE FROM dtb_payment WHERE id = 2');
        $this->db->exec('PRAGMA foreign_keys = ON');

        $summary = $this->service->repair();
        $this->assertSame([], $summary['pending_methods']);
        $this->assertSame(2, $summary['orders_relinked']);
        $this->assertSame(2, $summary['orphans_deleted']);
        $this->assertSame([11, 12], $this->orderPaymentIds());
        $this->assertFalse($this->service->hasBackupData());
    }

    /** @dataProvider failedWrites */
    public function testFailedWriteRollsBackAndCanBeRetried(string $failure, string $message): void
    {
        $this->supplyReplacements();
        $this->db->exec("CREATE TRIGGER fail_repair BEFORE UPDATE ON dtb_order
            WHEN EXISTS (SELECT 1 FROM dtb_order WHERE payment_id IN (11, 12))
            BEGIN SELECT RAISE($failure); END");
        try {
            $this->service->repair();
            $this->fail('Incomplete relinking should fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertFalse($this->db->inTransaction());
        $this->assertSame([1, 2], $this->orderPaymentIds());
        $this->assertSame([1, 2, 3], $this->ids('SELECT payment_id FROM dtb_payment_option ORDER BY payment_id'));
        $this->assertSame(3, (int)$this->statement('SELECT COUNT(*) FROM plg_komoju_payments_backup')->fetchColumn());
        $this->db->exec('DROP TRIGGER fail_repair');
        $this->assertSame(2, $this->service->repair()['orders_relinked']);
        $this->assertSame([11, 12], $this->orderPaymentIds());
        $this->assertFalse($this->service->hasBackupData());
    }

    public function failedWrites(): array
    {
        return [
            'SQL error' => ["ABORT, 'write failed'", 'write failed'],
            'silent failure' => ['IGNORE', 'order count changed'],
        ];
    }

    private function supplyReplacements(): void
    {
        $this->db->exec('INSERT INTO dtb_payment (id) VALUES (12)');
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('credit_card', 11), ('paypay', 12)");
    }

    private function statement(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function orderPaymentIds(): array
    {
        return $this->ids('SELECT payment_id FROM dtb_order ORDER BY id');
    }

    private function ids(string $sql): array
    {
        // PDO SQLite returns integer columns as strings on PHP 7.4.
        return array_map('intval', $this->statement($sql)->fetchAll(PDO::FETCH_COLUMN));
    }
}
