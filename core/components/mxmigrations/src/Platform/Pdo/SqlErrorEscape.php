<?php

/**
 * Ошибка SQL внутри `xPDO::call()`.
 *
 * Через него xPDO читает объекты, и любое `Exception` он ловит сам: пишет в журнал MODX и
 * возвращает null. Поэтому здесь `Error`: до миграции дойдёт только он. Перехватить его в
 * миграции можно через `catch (\Throwable $e)`.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SqlErrorEscape extends \Error
{
}
