<?php

/**
 * Ошибка SQL, которую миграция не проверила сама.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SqlError extends \PDOException
{
}
