<?php

namespace Plugin\Komoju42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Plugin\Komoju42\Service\Method\KomojuPayment;

/**
 * Backup / restore / repair flow for the KOMOJU plugin.
 *
 * On uninstall, backupBeforeUninstall() copies plg_komoju_* tables to backup
 * tables so EC-CUBE's schema drop won't destroy historical KOMOJU data. After
 * reinstall, the admin "支払方法を修復" button invokes repair(), which restores
 * those rows and re-links dtb_order.payment_id to the freshly created Payments.
 *
 * MUST NOT be called from PluginManager::enable(): EC-CUBE wraps enable() in
 * a transaction, and any query failure here would abort it on PostgreSQL
 * (SQLSTATE 25P02), breaking every later query in the request. Repair runs
 * from a normal admin controller so it has its own request-scoped transaction.
 */
class RepairService
{
    const BACKUP_ORDER_TABLE = 'plg_komoju_order_backup';
    const BACKUP_CONFIG_TABLE = 'plg_komoju_config_backup';
    const BACKUP_PAYMENTS_TABLE = 'plg_komoju_payments_backup';

    /** @var EntityManagerInterface */
    protected $entityManager;
    /** @var EccubeConfig */
    protected $eccubeConfig;

    public function __construct(EntityManagerInterface $entityManager, EccubeConfig $eccubeConfig)
    {
        $this->entityManager = $entityManager;
        $this->eccubeConfig = $eccubeConfig;
    }

    /**
     * Called from PluginManager::uninstall(). Copies KOMOJU tables to backup
     * tables before EC-CUBE drops them.
     */
    public function backupBeforeUninstall(): void
    {
        $conn = $this->entityManager->getConnection();
        if ($this->hasBackupData()) {
            throw new \RuntimeException(trans('komoju_payment.admin.config.repair.uninstall_blocked'));
        }

        $this->backupTable($conn, 'plg_komoju_order',    self::BACKUP_ORDER_TABLE);
        $this->backupTable($conn, 'plg_komoju_config',   self::BACKUP_CONFIG_TABLE);
        $this->backupTable($conn, 'plg_komoju_payments', self::BACKUP_PAYMENTS_TABLE);
    }

    /**
     * Returns true if there is anything for repair() to do. Used by the config
     * page to decide whether to surface the repair UI.
     */
    public function hasBackupData(): bool
    {
        $conn = $this->entityManager->getConnection();
        return $this->tableExists($conn, self::BACKUP_ORDER_TABLE)
            || $this->tableExists($conn, self::BACKUP_CONFIG_TABLE)
            || $this->tableExists($conn, self::BACKUP_PAYMENTS_TABLE);
    }

    /**
     * Triggered by the admin "支払方法を修復" button. Returns a summary:
     *   orders_restored (int), orders_relinked (int), orphans_deleted (int),
     *   config_restored (bool), pending_methods (sorted unique slugs).
     */
    public function repair(): array
    {
        $conn = $this->entityManager->getConnection();
        $summary = [
            'orders_restored' => 0,
            'orders_relinked' => 0,
            'orphans_deleted' => 0,
            'config_restored' => false,
            'pending_methods' => [],
        ];

        if (!$this->hasBackupData()) {
            return $summary;
        }

        $summary['orders_restored'] = $this->restoreOrderData($conn);
        $summary['config_restored'] = $this->restoreConfigData($conn);
        if ($this->tableExists($conn, self::BACKUP_PAYMENTS_TABLE)) {
            $conn->beginTransaction();
            try {
                [$summary['orders_relinked'], $summary['orphans_deleted'], $summary['pending_methods']] =
                    $this->relinkOrderPayments($conn);
                $conn->commit();
            } catch (\Throwable $e) {
                if ($conn->isTransactionActive()) {
                    $conn->rollBack();
                }
                throw $e;
            }
            if ($summary['pending_methods']) {
                return $summary;
            }
        }

        // MySQL DDL implicitly commits. Finish all payment writes first.
        $conn->executeStatement('DROP TABLE IF EXISTS ' . self::BACKUP_ORDER_TABLE);
        $conn->executeStatement('DROP TABLE IF EXISTS ' . self::BACKUP_CONFIG_TABLE);
        $conn->executeStatement('DROP TABLE IF EXISTS ' . self::BACKUP_PAYMENTS_TABLE);

        return $summary;
    }

    // ------------------------------------------------------------------
    // backup helpers
    // ------------------------------------------------------------------

    /**
     * Create a backup table using only TEXT/INTEGER types, to dodge Doctrine
     * introspection errors (e.g. SQLite NUM from NUMERIC columns is unknown).
     */
    private function backupTable(Connection $conn, string $sourceTable, string $backupTable): void
    {
        if (!$this->tableExists($conn, $sourceTable)) {
            return;
        }

        $columns = $this->getTableColumns($conn, $sourceTable);

        $colDefs = [];
        foreach ($columns as $col) {
            $isInteger = stripos($col->getType()->getName(), 'int') !== false;
            $colDefs[] = $col->getName() . ($isInteger ? ' INTEGER' : ' TEXT');
        }

        $conn->executeStatement(
            'CREATE TABLE ' . $backupTable . ' (' . implode(', ', $colDefs) . ')'
        );
        $conn->executeStatement(
            'INSERT INTO ' . $backupTable . ' SELECT * FROM ' . $sourceTable
        );
    }

    /**
     * Uses Doctrine SchemaManager rather than raw information_schema / PRAGMA:
     *   - MySQL's information_schema is not auto-scoped to the current DB,
     *     which corrupts backups on shared hosting with multiple DBs.
     *   - Avoids interpolating table names into PRAGMA table_info(...).
     */
    private function getTableColumns(Connection $conn, string $tableName): array
    {
        $sm = method_exists($conn, 'createSchemaManager')
            ? $conn->createSchemaManager()
            : $conn->getSchemaManager();
        $columns = $sm->listTableColumns($tableName);
        if (!$columns) {
            throw new \RuntimeException('KOMOJU: cannot read columns for ' . $tableName);
        }

        return $columns;
    }

    // ------------------------------------------------------------------
    // restore helpers
    // ------------------------------------------------------------------

    /**
     * Restore plg_komoju_order rows from backup.
     *
     * Schema-drift safe: intersect each row's keys with the current table's
     * columns before insert. Dropped columns are silently discarded; new
     * columns get the DB default.
     */
    private function restoreOrderData(Connection $conn): int
    {
        if (!$this->tableExists($conn, self::BACKUP_ORDER_TABLE)) {
            return 0;
        }

        $rows = $conn->fetchAllAssociative('SELECT * FROM ' . self::BACKUP_ORDER_TABLE);
        if (empty($rows)) {
            return 0;
        }

        $currentColumns = $this->getTableColumns($conn, 'plg_komoju_order');

        // Assign primary keys explicitly (predictable, contiguous, portable).
        // Doctrine DOES back this column with a sequence on PostgreSQL via
        // @GeneratedValue(strategy="AUTO"), but explicit ids on PG don't
        // advance it — see resyncDoctrineSequence() below for the fix.
        $nextId = ((int) $conn->fetchOne('SELECT MAX(id) FROM plg_komoju_order')) + 1;

        $inserted = 0;
        foreach ($rows as $row) {
            // Skip rows we'd duplicate.
            $exists = $conn->fetchOne(
                'SELECT COUNT(*) FROM plg_komoju_order WHERE order_id = ?',
                [$row['order_id'] ?? null]
            );
            if ($exists > 0) {
                continue;
            }

            // Drop columns that no longer exist in the current schema.
            $filtered = array_intersect_key($row, $currentColumns);
            if (empty($filtered)) {
                continue;
            }

            $filtered['id'] = $nextId++;
            $conn->insert('plg_komoju_order', $filtered);
            $inserted++;
        }

        // Explicit-id inserts bypass the PG sequence; resync or the next ORM
        // INSERT will collide. No-op on MySQL/SQLite (they auto-advance).
        if ($inserted > 0) {
            $this->resyncDoctrineSequence($conn, 'plg_komoju_order', 'plg_komoju_order_id_seq', 'id');
        }

        return $inserted;
    }

    /**
     * Restore plg_komoju_config from backup. Skipped if the current config
     * already has a secret_key, so merchant-entered credentials aren't lost.
     */
    private function restoreConfigData(Connection $conn): bool
    {
        if (!$this->tableExists($conn, self::BACKUP_CONFIG_TABLE)) {
            return false;
        }

        $currentSecret = $conn->fetchOne('SELECT secret_key FROM plg_komoju_config WHERE id = 1');
        if (!empty($currentSecret)) {
            return false;
        }

        $backup = $conn->fetchAssociative('SELECT * FROM ' . self::BACKUP_CONFIG_TABLE . ' LIMIT 1');
        if (empty($backup)) {
            return false;
        }

        // Restored attempts receive new IDs; a previous installation's cursor no longer applies.
        unset($backup['id'], $backup['reconcile_cursor'], $backup['reconcile_upper_id']);

        $filtered = array_intersect_key($backup, $this->getTableColumns($conn, 'plg_komoju_config'));
        if (empty($filtered)) {
            return false;
        }

        $conn->update('plg_komoju_config', $filtered, ['id' => 1]);
        return true;
    }

    /**
     * Re-link dtb_order rows from destroyed Payment IDs to the freshly
     * created ones, matched by stable slug in plg_komoju_payments.
     * Returns [orders_relinked, orphan_payments_deleted, pending_methods].
     */
    private function relinkOrderPayments(Connection $conn): array
    {
        $oldMappings = $conn->fetchAllAssociative(
            'SELECT b.payment_id, b.name, p.id AS source_id, p.method_class
             FROM ' . self::BACKUP_PAYMENTS_TABLE . ' b
             LEFT JOIN dtb_payment p ON p.id = b.payment_id WHERE b.payment_id IS NOT NULL'
        );
        if (!$oldMappings) {
            return [0, 0, []];
        }

        $pending = [];
        $oldNames = [];
        foreach ($oldMappings as $row) {
            // A missing historical payment can be replaced. A reused ID belongs
            // to its current provider, even if it only has delivery options.
            if ($row['source_id'] !== null && $row['method_class'] !== KomojuPayment::class) {
                $pending[$row['name']] = true;
            }
            $oldNames[$row['payment_id']][$row['name']] = true;
        }
        $liveMappings = $conn->fetchAllAssociative(
            'SELECT kp.payment_id, kp.name, p.method_class FROM plg_komoju_payments kp
             LEFT JOIN dtb_payment p ON p.id = kp.payment_id WHERE kp.payment_id IS NOT NULL'
        );
        $liveNames = [];
        $liveIds = [];
        foreach ($liveMappings as $row) {
            $liveNames[$row['payment_id']][$row['name']] = true;
            $liveIds[$row['name']][$row['payment_id']] = $row['method_class'];
        }

        // Validate both directions before changing any order. A reused ID must
        // not become the source of a second relink under a different slug.
        $countOrders = 'SELECT COUNT(*) FROM dtb_order WHERE payment_id = ?';
        $replacements = [];
        foreach ($oldNames as $oldId => $names) {
            $count = (int) $conn->fetchOne($countOrders, [$oldId]);
            $name = array_key_first($names);
            $targets = $liveIds[$name] ?? [];
            if (count($names) === 1 && !$count && !$targets) {
                continue;
            }
            $newId = array_key_first($targets);
            if (count($names) !== 1 || count($targets) !== 1
                || $targets[$newId] !== KomojuPayment::class || count($liveNames[$newId]) !== 1
                || (isset($liveNames[$oldId]) && $oldId !== $newId)) {
                $pending += $names;
            } elseif ($count && $oldId !== $newId) {
                $replacements[$oldId] = [$newId, $count];
            }
        }
        if ($pending) {
            $pending = array_keys($pending);
            sort($pending, SORT_STRING);
            return [0, 0, $pending];
        }

        $relinked = 0;
        $deleted = 0;
        foreach ($oldNames as $oldId => $names) {
            if (isset($liveNames[$oldId])) {
                continue;
            }
            if (isset($replacements[$oldId])) {
                [$newId, $expected] = $replacements[$oldId];
                $updated = (int) $conn->executeStatement(
                    'UPDATE dtb_order SET payment_id = ? WHERE payment_id = ?', [$newId, $oldId]
                );
                if ($updated !== $expected) {
                    throw new \RuntimeException('KOMOJU: historical order count changed during repair.');
                }
                $relinked += $updated;
            }
            if ($conn->fetchOne($countOrders, [$oldId]) > 0) {
                throw new \RuntimeException('KOMOJU: historical orders still reference payment ' . $oldId);
            }
            $conn->executeStatement('DELETE FROM dtb_payment_option WHERE payment_id = ?', [$oldId]);
            $deleted += (int) $conn->executeStatement('DELETE FROM dtb_payment WHERE id = ?', [$oldId]);
        }

        return [$relinked, $deleted, []];
    }

    // ------------------------------------------------------------------
    // schema helpers
    // ------------------------------------------------------------------

    private function tableExists(Connection $conn, string $tableName): bool
    {
        $sm = method_exists($conn, 'createSchemaManager')
            ? $conn->createSchemaManager()
            : $conn->getSchemaManager();
        return $sm->tablesExist([$tableName]);
    }

    /**
     * Resync the Doctrine-managed sequence to MAX(<column>) on PostgreSQL.
     * Needed because explicit-id INSERTs don't advance the sequence, so the
     * next ORM-driven INSERT would collide on the primary key.
     *
     * Sequence name is hard-coded by Doctrine convention (<table>_<column>_seq):
     * pg_get_serial_sequence() returns NULL here because Doctrine creates the
     * sequence as a standalone object (no DEFAULT nextval(), no pg_depend link)
     * and calls NEXTVAL from PHP. The existence check below makes a rename safe.
     *
     * No-op on MySQL/SQLite (they auto-advance their own counter).
     */
    private function resyncDoctrineSequence(Connection $conn, string $table, string $sequence, string $column): void
    {
        try {
            // Match by short-name so it works on both DBAL <4 (PostgreSqlPlatform)
            // and DBAL ≥4 (PostgreSQLPlatform). Bail if the platform is unknown
            // (e.g. a mocked Connection in tests returns null).
            $platform = $conn->getDatabasePlatform();
            if (!is_object($platform)) {
                return;
            }
            $platformName = strtolower((new \ReflectionClass($platform))->getShortName());
            if (strpos($platformName, 'postgres') === false) {
                return;
            }

            $exists = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM pg_class WHERE relkind = 'S' AND relname = ?",
                [$sequence]
            );
            if ($exists === 0) {
                return;
            }

            $maxId = $conn->fetchOne(
                'SELECT MAX(' . $conn->quoteIdentifier($column) . ') FROM ' . $conn->quoteIdentifier($table)
            );
            if ($maxId === null || $maxId === false) {
                return;
            }

            // setval(name, value) marks the sequence as already called, so the
            // next NEXTVAL returns value + 1.
            $conn->executeStatement('SELECT setval(?, ?)', [$sequence, (int) $maxId]);
        } catch (\Exception $e) {
            // Non-fatal: restore already succeeded; admin can re-run repair.
            log_error('KOMOJU: failed to resync sequence ' . $sequence . ': ' . $e->getMessage());
        }
    }
}
