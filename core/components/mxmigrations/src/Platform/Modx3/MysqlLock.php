<?php

/**
 * Блокировка прогона в базе MODX; живёт в отдельном соединении.
 */

namespace MxMigrations\Platform\Modx3;

use MODX\Revolution\modX;
use MxMigrations\Platform\Pdo\AdvisoryLock;
use MxMigrations\Platform\Pdo\ServiceConnection;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class MysqlLock extends AdvisoryLock
{
    public function __construct(modX $modx, string $key)
    {
        parent::__construct(
            ServiceConnection::shared($modx, $modx->connection->config),
            (string)$modx->getOption('dbname', null, ''),
            $key
        );
    }
}
