<?php

/**
 * Журнал миграций в базе MODX; пишет через отдельное соединение.
 */

namespace MxMigrations\Platform\Modx3;

use MODX\Revolution\modX;
use MxMigrations\Platform\Pdo\JournalStore;
use MxMigrations\Platform\Pdo\ServiceConnection;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class PdoJournal extends JournalStore
{
    public function __construct(modX $modx, string $table)
    {
        if (!preg_match('~^[a-zA-Z][a-zA-Z0-9_]*$~', $table)) {
            throw new \InvalidArgumentException('Недопустимое имя таблицы журнала: ' . $table);
        }
        parent::__construct(
            ServiceConnection::shared($modx, $modx->connection->config),
            (string)$modx->getOption('table_prefix', null, 'modx_') . $table
        );
    }
}
