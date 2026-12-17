<?php

namespace Plugin\Komoju42\Service;

use Doctrine\DBAL\Connection;

/** One sweep per shop. Never hold a database transaction across a KOMOJU request. */
final class ReconciliationState
{
    private const MYSQL_KEY = "CONCAT('komoju:reconcile:', MD5(DATABASE()))";
    private const PG_KEY = "hashtext('komoju:payments:reconcile')";

    private $db;
    private $platform;
    private $file;

    public function __construct(Connection $db)
    {
        $this->db = $db;
        $this->platform = $db->getDatabasePlatform()->getName();
    }

    /** Session locks and flock are also released if the worker dies. */
    public function acquire(): bool
    {
        switch ($this->platform) {
            case 'mysql':
                $locked = $this->db->fetchOne('SELECT GET_LOCK(' . self::MYSQL_KEY . ', 0)');
                break;
            case 'postgresql':
                $locked = $this->db->fetchOne('SELECT CAST(pg_try_advisory_lock(' . self::PG_KEY . ') AS INTEGER)');
                break;
            case 'sqlite':
                $path = $this->db->fetchAssociative('PRAGMA database_list')['file'];
                if ($path === '') {
                    return true; // An in-memory database is private to this process.
                }
                $this->file = fopen($path . '.komoju-reconcile.lock', 'c');
                if (!$this->file) {
                    throw new \RuntimeException('Cannot open the KOMOJU reconciliation lock');
                }
                if (flock($this->file, LOCK_EX | LOCK_NB, $busy)) {
                    return true;
                }
                fclose($this->file);
                if ($busy) {
                    return false;
                }
                throw new \RuntimeException('Cannot lock KOMOJU reconciliation');
            default:
                throw new \RuntimeException('Unsupported reconciliation database: ' . $this->platform);
        }
        if ($locked === null || $locked === false) {
            throw new \RuntimeException('Cannot lock KOMOJU reconciliation');
        }
        return (int) $locked === 1;
    }

    public function release(): void
    {
        if ($this->platform === 'mysql') {
            $this->db->fetchOne('SELECT RELEASE_LOCK(' . self::MYSQL_KEY . ')');
        } elseif ($this->platform === 'postgresql') {
            $this->db->fetchOne('SELECT pg_advisory_unlock(' . self::PG_KEY . ')');
        } elseif ($this->file) {
            fclose($this->file);
        }
    }

    /** @return array{int, int} Last visited attempt and the fixed high-water mark. */
    public function load(): array
    {
        $row = $this->db->fetchAssociative('SELECT reconcile_cursor, reconcile_upper_id FROM plg_komoju_config WHERE id = 1');
        if (!$row) {
            throw new \RuntimeException('KOMOJU plugin configuration not found');
        }
        $upperId = (int) $row['reconcile_upper_id'];
        if (!$upperId) {
            $upperId = (int) $this->db->fetchOne('SELECT MAX(id) FROM plg_komoju_order');
        }
        return [(int) $row['reconcile_cursor'], $upperId];
    }

    public function checkpoint(int $cursor, int $upperId): void
    {
        $this->db->update('plg_komoju_config', [
            'reconcile_cursor' => $cursor,
            'reconcile_upper_id' => $upperId,
        ], ['id' => 1]);
    }
}
