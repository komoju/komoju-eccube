<?php

namespace Tests\Komoju42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Plugin\Komoju42\Service\Method\KomojuPayment;
use Plugin\Komoju42\Service\RepairService;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the 2026-06-11 SQLSTATE 25P02 system error: probing
 * backup-table existence with `SELECT 1 FROM <table>` aborts the outer PG
 * transaction when the relation is missing, poisoning every later query in
 * the request (including EC-CUBE's own findAllEnabled in regenerateProxy).
 *
 * Pins three invariants so the regression cannot return:
 *   1. hasBackupData() / repair() use SchemaManager metadata, never raw SQL.
 *   2. Fresh install (no backup tables) short-circuits with a zeroed summary.
 *   3. restoreOrderData() filters rows to columns present in the current
 *      schema so column drops/renames between releases don't crash repair.
 */
class RepairServiceTest extends TestCase
{
    private $entityManager;
    private $conn;
    private $sm;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->conn = $this->createMock(Connection::class);
        $this->sm   = $this->createMock(AbstractSchemaManager::class);

        $this->conn->method('createSchemaManager')->willReturn($this->sm);
        $this->conn->method('getSchemaManager')->willReturn($this->sm);
        $this->entityManager->method('getConnection')->willReturn($this->conn);
    }

    public function testRepairOnFreshInstallShortCircuits()
    {
        $this->sm->method('tablesExist')->willReturn(false);

        // Issuing any SELECT/INSERT against a missing table IS the 25P02 bug.
        $this->conn->expects($this->never())->method('fetchAllAssociative');
        $this->conn->expects($this->never())->method('fetchAssociative');
        $this->conn->expects($this->never())->method('executeStatement');
        $this->conn->expects($this->never())->method('insert');
        $this->conn->expects($this->never())->method('update');

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );

        $this->assertFalse($service->hasBackupData());

        $summary = $service->repair();
        $this->assertSame(
            ['orders_restored' => 0, 'orders_relinked' => 0, 'orphans_deleted' => 0, 'config_restored' => false, 'pending_methods' => []],
            $summary
        );
    }

    public function testHasBackupDataIsTrueWhenAnyBackupTableExists()
    {
        $this->sm->method('tablesExist')->willReturnCallback(function ($names) {
            $names = (array)$names;
            return in_array('plg_komoju_order_backup', $names, true);
        });

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );

        $this->assertTrue($service->hasBackupData());
    }

    /**
     * Backed-up rows from an older schema must be filtered to the current
     * table's columns before INSERT, not crash with "column does not exist".
     */
    public function testRestoreOrderDataFiltersUnknownColumns()
    {
        // Only the orders backup is present; relink + config phases are no-ops.
        $this->sm->method('tablesExist')->willReturnCallback(function ($names) {
            $names = (array)$names;
            return in_array('plg_komoju_order_backup', $names, true);
        });

        // Backup row carries a column the current schema no longer has.
        $this->conn->method('fetchAllAssociative')
            ->willReturnCallback(function ($sql) {
                if (strpos($sql, 'plg_komoju_order_backup') !== false) {
                    return [[
                        'id' => 7,
                        'order_id' => 42,
                        'komoju_session_id' => 'sess_abc',
                        'legacy_field' => 'should_be_dropped',
                    ]];
                }
                return [];
            });

        // No duplicate; current schema is a strict subset of the backup.
        // listTableColumns returns Column objects keyed by name; RepairService
        // only uses the keys, so the values can be null in the stub.
        $this->conn->method('fetchOne')->willReturn(0);
        $this->sm->method('listTableColumns')
            ->willReturnCallback(function ($table) {
                if ($table === 'plg_komoju_order') {
                    return [
                        'id'                => null,
                        'order_id'          => null,
                        'komoju_session_id' => null,
                    ];
                }
                return [];
            });

        $captured = null;
        $this->conn->expects($this->once())
            ->method('insert')
            ->willReturnCallback(function ($table, $data) use (&$captured) {
                $captured = ['table' => $table, 'data' => $data];
                return 1;
            });
        $this->conn->method('executeStatement')->willReturn(0);

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );
        $summary = $service->repair();

        $this->assertNotNull($captured, 'expected an INSERT into plg_komoju_order');
        $this->assertSame('plg_komoju_order', $captured['table']);
        $this->assertArrayHasKey('order_id', $captured['data']);
        $this->assertArrayHasKey('komoju_session_id', $captured['data']);
        $this->assertArrayNotHasKey('legacy_field', $captured['data'], 'unknown columns must be filtered before INSERT');
        // id is assigned explicitly (MAX(id)+1) for cross-DB portability.
        $this->assertArrayHasKey('id', $captured['data'], 'id must be set explicitly for cross-DB portability');
        $this->assertSame(1, $captured['data']['id'], 'id should be MAX(id)+1');
        $this->assertSame(1, $summary['orders_restored']);
    }

    // ----- Sequence resync after restore (PostgreSQL only) -----
    // Regression for 2026-06-24: explicit-id INSERTs on PG bypass the
    // sequence Doctrine uses for @GeneratedValue("AUTO"), so the next ORM
    // INSERT calls NEXTVAL and collides on the primary key (SQLSTATE 23505).
    // resyncDoctrineSequence() must run after the restore loop on PG only;
    // MySQL/SQLite auto-advance their own counters from explicit IDs.

    /**
     * Shared arrangement for the resync tests. Returns the captured INSERT
     * and executeStatement calls so each test can assert on them.
     */
    private function arrangeRestoreWithPlatform($platform): array
    {
        $this->sm->method('tablesExist')->willReturnCallback(function ($names) {
            $names = (array)$names;
            return in_array('plg_komoju_order_backup', $names, true);
        });

        $this->conn->method('fetchAllAssociative')
            ->willReturnCallback(function ($sql) {
                if (strpos($sql, 'plg_komoju_order_backup') !== false) {
                    return [['id' => 7, 'order_id' => 42, 'komoju_session_id' => 'sess_abc']];
                }
                return [];
            });

        // fetchOne handles: duplicate check (0 = no dup), MAX(id)+1 / setval
        // MAX(id) (0 = empty table → inserted id becomes 1), and pg_class
        // existence (1 = sequence present).
        $this->conn->method('fetchOne')->willReturnCallback(function ($sql, $params = []) {
            if (strpos($sql, 'COUNT(*) FROM plg_komoju_order WHERE order_id') !== false) return 0;
            if (strpos($sql, 'COUNT(*) FROM pg_class') !== false) return 1;
            if (strpos($sql, 'MAX(') !== false) return 0;
            return null;
        });

        $this->sm->method('listTableColumns')->willReturnCallback(function ($table) {
            if ($table === 'plg_komoju_order') {
                return [
                    'id'                => null,
                    'order_id'          => null,
                    'komoju_session_id' => null,
                ];
            }
            return [];
        });

        $execCalls = [];
        $this->conn->method('executeStatement')->willReturnCallback(function ($sql, $params = []) use (&$execCalls) {
            $execCalls[] = ['sql' => $sql, 'params' => $params];
            return 0;
        });
        $this->conn->method('getDatabasePlatform')->willReturn($platform);
        $this->conn->method('quoteIdentifier')->willReturnCallback(function ($ident) {
            return '"' . str_replace('"', '""', $ident) . '"';
        });

        $captured = [];
        $this->conn->method('insert')
            ->willReturnCallback(function ($table, $data) use (&$captured) {
                $captured[] = ['table' => $table, 'data' => $data];
                return 1;
            });

        return ['exec' => &$execCalls, 'insert' => &$captured];
    }

    /**
     * On PostgreSQL the restore must conclude with
     *   SELECT setval('plg_komoju_order_id_seq', <MAX(id)>)
     * so the next ORM INSERT doesn't collide on the PK.
     */
    public function testRestoreOrderDataResyncsSequenceOnPostgres()
    {
        $captures = $this->arrangeRestoreWithPlatform(new StubPostgresPlatform());

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );
        $summary = $service->repair();

        $this->assertSame(1, $summary['orders_restored']);

        $setval = null;
        foreach ($captures['exec'] as $call) {
            if (stripos($call['sql'], 'setval') !== false) { $setval = $call; break; }
        }
        $this->assertNotNull($setval, 'expected SELECT setval(...) after restore on PostgreSQL');
        $this->assertSame('SELECT setval(?, ?)', $setval['sql']);
        $this->assertSame('plg_komoju_order_id_seq', $setval['params'][0],
            'sequence name must follow the Doctrine convention <table>_<column>_seq');
        // Exact MAX(id) value depends on the live DB; assert only its shape.
        $this->assertIsInt($setval['params'][1]);
        $this->assertGreaterThanOrEqual(0, $setval['params'][1]);
    }

    /** No-op on MySQL: AUTO_INCREMENT advances on explicit-id INSERTs. */
    public function testRestoreOrderDataSkipsResyncOnMySql()
    {
        $captures = $this->arrangeRestoreWithPlatform(new StubMysqlPlatform());

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );
        $service->repair();

        foreach ($captures['exec'] as $call) {
            $this->assertStringNotContainsStringIgnoringCase('setval', $call['sql'],
                'must not call setval on MySQL');
            $this->assertStringNotContainsString('pg_class', $call['sql'],
                'must not touch pg_class on MySQL');
        }
    }

    /** No-op on SQLite (EC-CUBE's default for the dev container). */
    public function testRestoreOrderDataSkipsResyncOnSqlite()
    {
        $captures = $this->arrangeRestoreWithPlatform(new StubSqlitePlatform());

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );
        $service->repair();

        foreach ($captures['exec'] as $call) {
            $this->assertStringNotContainsStringIgnoringCase('setval', $call['sql'],
                'must not call setval on SQLite');
        }
    }

    /**
     * Defence in depth: if the conventional sequence name is missing
     * (rename, custom strategy, rebuilt schema), resync silently no-ops.
     */
    public function testRestoreOrderDataNoResyncWhenSequenceMissing()
    {
        // Same arrangement as the PG happy path but pg_class probe returns 0.
        $this->sm->method('tablesExist')->willReturnCallback(function ($names) {
            $names = (array)$names;
            return in_array('plg_komoju_order_backup', $names, true);
        });
        $this->conn->method('fetchAllAssociative')
            ->willReturnCallback(function ($sql) {
                if (strpos($sql, 'plg_komoju_order_backup') !== false) {
                    return [['id' => 7, 'order_id' => 42, 'komoju_session_id' => 'sess_abc']];
                }
                return [];
            });
        $this->conn->method('fetchOne')->willReturnCallback(function ($sql, $params = []) {
            if (strpos($sql, 'COUNT(*) FROM plg_komoju_order WHERE order_id') !== false) return 0;
            if (strpos($sql, 'COUNT(*) FROM pg_class') !== false) return 0; // missing
            if (strpos($sql, 'MAX(') !== false) return 0;
            return null;
        });
        $this->sm->method('listTableColumns')->willReturnCallback(function ($table) {
            return $table === 'plg_komoju_order'
                ? ['id' => null, 'order_id' => null, 'komoju_session_id' => null]
                : [];
        });
        $this->conn->method('getDatabasePlatform')->willReturn(new StubPostgresPlatform());
        $this->conn->method('quoteIdentifier')->willReturnCallback(function ($i) {
            return '"' . $i . '"';
        });

        $execCalls = [];
        $this->conn->method('executeStatement')->willReturnCallback(function ($sql, $params = []) use (&$execCalls) {
            $execCalls[] = $sql;
            return 0;
        });
        $this->conn->method('insert')->willReturn(1);

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );
        $service->repair(); // must not throw

        foreach ($execCalls as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('setval', $sql,
                'no setval when the sequence is missing');
        }
    }

    /** If every backup row was a duplicate, no rows inserted → no resync. */
    public function testRestoreOrderDataSkipsResyncWhenNothingInserted()
    {
        $this->sm->method('tablesExist')->willReturnCallback(function ($names) {
            $names = (array)$names;
            return in_array('plg_komoju_order_backup', $names, true);
        });
        $this->conn->method('fetchAllAssociative')
            ->willReturnCallback(function ($sql) {
                if (strpos($sql, 'plg_komoju_order_backup') !== false) {
                    return [['id' => 1, 'order_id' => 42]];
                }
                return [];
            });
        // Duplicate check returns >0 → row skipped, nothing inserted.
        $this->conn->method('fetchOne')->willReturnCallback(function ($sql, $params = []) {
            if (strpos($sql, 'COUNT(*) FROM plg_komoju_order WHERE order_id') !== false) return 1;
            if (strpos($sql, 'MAX(') !== false) return 0;
            return null;
        });
        $this->sm->method('listTableColumns')->willReturnCallback(function ($table) {
            return $table === 'plg_komoju_order'
                ? ['id' => null, 'order_id' => null]
                : [];
        });
        $this->conn->method('getDatabasePlatform')->willReturn(new StubPostgresPlatform());

        $execCalls = [];
        $this->conn->method('executeStatement')->willReturnCallback(function ($sql) use (&$execCalls) {
            $execCalls[] = $sql;
            return 0;
        });
        $this->conn->expects($this->never())->method('insert');

        $service = new RepairService(
            $this->entityManager,
            $this->createMock(EccubeConfig::class)
        );
        $service->repair();

        foreach ($execCalls as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('setval', $sql,
                'no rows inserted → no sequence resync');
        }
    }

    /** Stateful DBAL fixture so retries observe earlier restores and relinks. */
    private function arrangeRepair(array $oldMappings, array $newMappings, array $orders): object
    {
        $payments = array_fill_keys(array_column(array_merge($oldMappings, $newMappings), 'payment_id'), true);
        $state = (object) [
            'backups' => [
                RepairService::BACKUP_ORDER_TABLE => [['id' => 7, 'order_id' => 42, 'komoju_session_id' => 'sess_backup']],
                RepairService::BACKUP_CONFIG_TABLE => [['id' => 1, 'secret_key' => 'sk_backup', 'reconcile_cursor' => 6, 'reconcile_upper_id' => 8]],
                RepairService::BACKUP_PAYMENTS_TABLE => $oldMappings,
            ],
            'mappings' => $newMappings,
            'orders' => $orders,
            'payments' => $payments,
            'options' => $payments,
            'orderData' => [],
            'config' => ['id' => 1, 'secret_key' => ''],
            'failRelink' => false,
        ];
        $this->sm->method('tablesExist')->willReturnCallback(function ($names) use ($state) {
            return isset($state->backups[$names[0]]);
        });
        $this->sm->method('listTableColumns')->willReturnCallback(function ($table) {
            return $table === 'plg_komoju_order'
                ? ['id' => null, 'order_id' => null, 'komoju_session_id' => null]
                : ['id' => null, 'secret_key' => null, 'reconcile_cursor' => null, 'reconcile_upper_id' => null];
        });
        $this->conn->method('fetchAllAssociative')->willReturnCallback(function ($sql) use ($state) {
            foreach ($state->backups as $table => $rows) {
                if (strpos($sql, $table) !== false) {
                    if ($table === RepairService::BACKUP_PAYMENTS_TABLE) {
                        return array_map(function ($row) use ($state) {
                            $id = $row['payment_id'];
                            return $row + [
                                'source_id' => isset($state->payments[$id]) ? $id : null,
                                'method_class' => isset($state->payments[$id]) ? KomojuPayment::class : null,
                            ];
                        }, $rows);
                    }
                    return $rows;
                }
            }
            return array_map(function ($mapping) {
                return $mapping + ['method_class' => KomojuPayment::class];
            }, $state->mappings);
        });
        $this->conn->method('fetchAssociative')->willReturnCallback(function ($sql) use ($state) {
            $this->assertSame('SELECT * FROM plg_komoju_config_backup LIMIT 1', $sql);
            return $state->backups[RepairService::BACKUP_CONFIG_TABLE][0];
        });
        $this->conn->method('fetchOne')->willReturnCallback(function ($sql, $params = []) use ($state) {
            switch ($sql) {
                case 'SELECT MAX(id) FROM plg_komoju_order':
                    return empty($state->orderData) ? 0 : max(array_column($state->orderData, 'id'));
                case 'SELECT COUNT(*) FROM plg_komoju_order WHERE order_id = ?':
                    return isset($state->orderData[$params[0]]) ? 1 : 0;
                case 'SELECT secret_key FROM plg_komoju_config WHERE id = 1':
                    return $state->config['secret_key'];
                case 'SELECT COUNT(*) FROM dtb_order WHERE payment_id = ?':
                    return count(array_filter($state->orders, function ($id) use ($params) {
                        return $id == $params[0];
                    }));
            }
            $this->fail('Unexpected query: ' . $sql);
        });
        $this->conn->method('insert')->willReturnCallback(function ($table, $row) use ($state) {
            $this->assertSame('plg_komoju_order', $table);
            $state->orderData[$row['order_id']] = $row;
            return 1;
        });
        $this->conn->method('update')->willReturnCallback(function ($table, $row, $criteria) use ($state) {
            $this->assertSame('plg_komoju_config', $table);
            $this->assertSame(['id' => 1], $criteria);
            $state->config = array_merge($state->config, $row);
            return 1;
        });
        $this->conn->method('executeStatement')->willReturnCallback(function ($sql, $params = []) use ($state) {
            if ($sql === 'UPDATE dtb_order SET payment_id = ? WHERE payment_id = ?') {
                if ($state->failRelink) {
                    throw new \RuntimeException('Relink failed');
                }
                $updated = 0;
                foreach ($state->orders as $orderId => $paymentId) {
                    if ($paymentId == $params[1]) {
                        $state->orders[$orderId] = $params[0];
                        $updated++;
                    }
                }
                return $updated;
            }
            if ($sql === 'DELETE FROM dtb_payment_option WHERE payment_id = ?') {
                $deleted = isset($state->options[$params[0]]) ? 1 : 0;
                unset($state->options[$params[0]]);
                return $deleted;
            }
            if ($sql === 'DELETE FROM dtb_payment WHERE id = ?') {
                $deleted = isset($state->payments[$params[0]]) ? 1 : 0;
                unset($state->payments[$params[0]]);
                return $deleted;
            }
            if (strpos($sql, 'DROP TABLE IF EXISTS ') === 0) {
                unset($state->backups[substr($sql, strlen('DROP TABLE IF EXISTS '))]);
                return 0;
            }
            $this->fail('Unexpected statement: ' . $sql);
        });

        return $state;
    }

    private function repairService(): RepairService
    {
        return new RepairService($this->entityManager, $this->createMock(EccubeConfig::class));
    }

    public function testRepairBeforeSyncRestoresDataAndRetainsBackups()
    {
        $state = $this->arrangeRepair([['payment_id' => 50, 'name' => 'paypay']], [], [42 => 50]);
        $backups = $state->backups;
        $service = $this->repairService();

        $this->assertSame([
            'orders_restored' => 1,
            'orders_relinked' => 0,
            'orphans_deleted' => 0,
            'config_restored' => true,
            'pending_methods' => ['paypay'],
        ], $service->repair());
        $this->assertSame('sess_backup', $state->orderData[42]['komoju_session_id']);
        $this->assertSame('sk_backup', $state->config['secret_key']);
        $this->assertArrayNotHasKey('reconcile_cursor', $state->config);
        $this->assertArrayNotHasKey('reconcile_upper_id', $state->config);
        $this->assertSame([42 => 50], $state->orders);
        $this->assertSame([50 => true], $state->payments);
        $this->assertSame([50 => true], $state->options);
        $this->assertSame($backups, $state->backups);
        $this->assertTrue($service->hasBackupData());
    }

    public function testPendingRepairCanBeRepeatedAndCompletedAfterSync()
    {
        $state = $this->arrangeRepair([
            ['payment_id' => 50, 'name' => 'paypay'],
            ['payment_id' => 51, 'name' => 'linepay'],
            ['payment_id' => 52, 'name' => 'linepay'],
            ['payment_id' => 53, 'name' => 'au_pay'],
        ], [['payment_id' => 75, 'name' => 'paypay']], [42 => 50, 43 => 51, 44 => 52, 45 => 53]);
        $backups = $state->backups;
        $service = $this->repairService();

        $this->assertSame([
            'orders_restored' => 1,
            'orders_relinked' => 0,
            'orphans_deleted' => 0,
            'config_restored' => true,
            'pending_methods' => ['au_pay', 'linepay'],
        ], $service->repair());
        $this->assertSame([42 => 50, 43 => 51, 44 => 52, 45 => 53], $state->orders);
        $this->assertSame([50 => true, 51 => true, 52 => true, 53 => true, 75 => true], $state->payments);
        $this->assertSame($state->payments, $state->options);
        $this->assertSame($backups, $state->backups);

        // Repeating without a sync must neither lose mappings nor redo restores.
        $beforeRetry = clone $state;
        $this->assertSame([
            'orders_restored' => 0,
            'orders_relinked' => 0,
            'orphans_deleted' => 0,
            'config_restored' => false,
            'pending_methods' => ['au_pay', 'linepay'],
        ], $service->repair());
        $this->assertEquals($beforeRetry, $state);

        // Sync creates replacements; keep credentials edited since restoration.
        $state->mappings[] = ['payment_id' => 76, 'name' => 'linepay'];
        $state->mappings[] = ['payment_id' => 77, 'name' => 'au_pay'];
        $state->payments[76] = $state->payments[77] = true;
        $state->config['secret_key'] = 'sk_updated';
        $this->assertSame([
            'orders_restored' => 0,
            'orders_relinked' => 4,
            'orphans_deleted' => 4,
            'config_restored' => false,
            'pending_methods' => [],
        ], $service->repair());
        $this->assertSame([42 => 75, 43 => 76, 44 => 76, 45 => 77], $state->orders);
        $this->assertEquals([75 => true, 76 => true, 77 => true], $state->payments);
        $this->assertSame([75 => true], $state->options);
        $this->assertSame('sk_updated', $state->config['secret_key']);
        $this->assertCount(1, $state->orderData);
        $this->assertSame([], $state->backups);
        $this->assertFalse($service->hasBackupData());
    }

    public function testUninstallDoesNotReplacePendingBackups()
    {
        $state = $this->arrangeRepair([['payment_id' => 50, 'name' => 'paypay']], [], [42 => 50]);
        $service = $this->repairService();
        $backups = $state->backups;
        $service->repair();
        try {
            $service->backupBeforeUninstall();
            $this->fail('Uninstall must stop while recovery is pending.');
        } catch (\RuntimeException $e) {
            $this->assertSame('komoju_payment.admin.config.repair.uninstall_blocked', $e->getMessage());
        }
        $this->assertSame($backups, $state->backups);
    }

    public function testUninstallPropagatesBackupFailure()
    {
        $this->sm->method('tablesExist')->willReturnCallback(function ($tables) {
            return $tables === ['plg_komoju_order'];
        });
        $this->sm->method('listTableColumns')->willThrowException(new \RuntimeException('Metadata unavailable'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Metadata unavailable');
        $this->repairService()->backupBeforeUninstall();
    }

    public function testCurrentPaymentWithHistoricalOrdersNeedsNoReplacement()
    {
        $state = $this->arrangeRepair(
            [['payment_id' => 50, 'name' => 'paypay']],
            [['payment_id' => 50, 'name' => 'paypay']],
            [42 => 50]
        );
        $summary = $this->repairService()->repair();

        $this->assertSame([], $summary['pending_methods']);
        $this->assertSame(0, $summary['orders_relinked']);
        $this->assertSame(0, $summary['orphans_deleted']);
        $this->assertSame([42 => 50], $state->orders);
        $this->assertSame([50 => true], $state->payments);
        $this->assertSame([50 => true], $state->options);
        $this->assertSame([], $state->backups);
    }

    public function testUnreferencedOldMethodDoesNotBlockCompletion()
    {
        $state = $this->arrangeRepair([['payment_id' => 99, 'name' => 'old_method']], [], []);
        $summary = $this->repairService()->repair();

        $this->assertSame([], $summary['pending_methods']);
        $this->assertSame(0, $summary['orders_relinked']);
        $this->assertSame(1, $summary['orphans_deleted']);
        $this->assertSame([], $state->payments);
        $this->assertSame([], $state->options);
        $this->assertSame([], $state->backups);
    }

    public function testFailurePreservesBackupsForRetry()
    {
        $state = $this->arrangeRepair(
            [['payment_id' => 50, 'name' => 'paypay']],
            [['payment_id' => 75, 'name' => 'paypay']],
            [42 => 50]
        );
        $state->failRelink = true;
        $backups = $state->backups;
        $service = $this->repairService();
        try {
            $service->repair();
            $this->fail('Expected the relink failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('Relink failed', $e->getMessage());
        }
        $this->assertSame($backups, $state->backups);
        $this->assertSame([42 => 50], $state->orders);
        $this->assertSame([50 => true, 75 => true], $state->payments);
        $this->assertSame($state->payments, $state->options);
        $this->assertSame('sess_backup', $state->orderData[42]['komoju_session_id']);
        $this->assertSame('sk_backup', $state->config['secret_key']);

        $state->failRelink = false;
        $this->assertSame([
            'orders_restored' => 0,
            'orders_relinked' => 1,
            'orphans_deleted' => 1,
            'config_restored' => false,
            'pending_methods' => [],
        ], $service->repair());
        $this->assertSame([42 => 75], $state->orders);
        $this->assertSame([75 => true], $state->payments);
        $this->assertSame([], $state->backups);
    }
}

// Platform stubs for the resync tests. resyncDoctrineSequence() detects the
// platform via the class short-name (case-insensitive "postgres" substring),
// so only the names of these empty classes matter.
class StubPostgresPlatform {}
class StubMysqlPlatform {}
class StubSqlitePlatform {}
