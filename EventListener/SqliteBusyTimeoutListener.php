<?php

namespace Plugin\Komoju42\EventListener;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Event\ConnectionEventArgs;
use Doctrine\DBAL\Platforms\SqlitePlatform;

/**
 * Sets SQLite's busy_timeout immediately after every new connection so that
 * concurrent writes wait up to 30 seconds instead of failing immediately.
 */
class SqliteBusyTimeoutListener implements Middleware
{
    public const SET_TIMEOUT = 'PRAGMA busy_timeout = 30000';

    // Until EC-CUBE clears the 1.2/1.3.0 container after redirect, it dispatches
    // postConnect for every database. New containers use the driver middleware.
    public function postConnect(ConnectionEventArgs $event): void
    {
        $conn = $event->getConnection();
        if ($conn->getDatabasePlatform() instanceof SqlitePlatform) {
            $conn->executeStatement(self::SET_TIMEOUT);
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): DriverConnection
            {
                $conn = parent::connect($params);
                if ($this->getDatabasePlatform() instanceof SqlitePlatform) {
                    $conn->exec(SqliteBusyTimeoutListener::SET_TIMEOUT);
                }
                return $conn;
            }
        };
    }
}
