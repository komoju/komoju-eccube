<?php

namespace Tests\Komoju42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use PDO;
use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Service\RepairService;

class RepairServiceDatabaseTest extends TestCase
{
    private $db;
    private $service;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE dtb_payment (id INTEGER PRIMARY KEY, visible INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE dtb_order (id INTEGER PRIMARY KEY, payment_id INTEGER REFERENCES dtb_payment(id))');
        $this->db->exec('CREATE TABLE dtb_payment_option (payment_id INTEGER REFERENCES dtb_payment(id), delivery_id INTEGER)');
        $this->db->exec('CREATE TABLE plg_komoju_payments (name TEXT PRIMARY KEY, payment_id INTEGER REFERENCES dtb_payment(id))');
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
        $connection->method('fetchOne')->willReturnCallback(function ($sql, $params = []) {
            return $this->statement($sql, $params)->fetchColumn();
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(function ($sql, $params = []) {
            return $this->statement($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        });
        $connection->method('executeStatement')->willReturnCallback(function ($sql, $params = []) {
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
        $this->assertSame([1, 2, 11], $this->statement('SELECT id FROM dtb_payment ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testPartialRepairCanBeRetriedUntilAllOrdersAreRelinked(): void
    {
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('credit_card', 11)");
        $summary = $this->service->repair();
        $this->assertSame(['paypay'], $summary['pending_methods']);
        $this->assertSame(1, $summary['orders_relinked']);
        $this->assertSame([11, 2], $this->orderPaymentIds());
        $this->assertTrue($this->service->hasBackupData());

        $retry = $this->service->repair();
        $this->assertSame(['paypay'], $retry['pending_methods']);
        $this->assertSame(0, $retry['orders_relinked']);
        $this->assertTrue($this->service->hasBackupData());

        // Synchronization later supplies the missing target, without enabling it.
        $this->db->exec('INSERT INTO dtb_payment (id) VALUES (12)');
        $this->db->exec("INSERT INTO plg_komoju_payments VALUES ('paypay', 12)");
        $completed = $this->service->repair();
        $this->assertSame([], $completed['pending_methods']);
        $this->assertSame(1, $completed['orders_relinked']);
        $this->assertSame([11, 12], $this->orderPaymentIds());
        $this->assertFalse($this->service->hasBackupData());
        $this->assertSame([11, 12], $this->statement('SELECT id FROM dtb_payment ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(0, (int)$this->statement('SELECT COUNT(*) FROM dtb_payment WHERE visible <> 0')->fetchColumn());

        $this->assertSame(0, $this->service->repair()['orders_relinked']);
        $this->assertSame([11, 12], $this->orderPaymentIds());
    }

    public function testDatabaseFailureDoesNotDiscardRecoveryMappings(): void
    {
        $this->db->exec('DROP TABLE dtb_payment_option');
        try {
            $this->service->repair();
            $this->fail('The missing table must fail cleanup, not report a completed repair.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('dtb_payment_option', $e->getMessage());
        }

        $this->assertTrue($this->service->hasBackupData());
        $this->assertSame([1, 2], $this->orderPaymentIds());
        $this->assertSame(3, (int)$this->statement('SELECT COUNT(*) FROM plg_komoju_payments_backup')->fetchColumn());
    }

    private function statement(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function orderPaymentIds(): array
    {
        return $this->statement('SELECT payment_id FROM dtb_order ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }
}
