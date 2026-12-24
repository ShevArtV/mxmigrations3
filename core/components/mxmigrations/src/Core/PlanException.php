<?php

/**
 * Прогон отклонён до начала работы: журнал, каталог или аргументы требуют решения человека.
 *
 * Отличается от прочих ошибок кодом возврата CLI: отказ — 2, сбой во время работы — 1.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class PlanException extends \RuntimeException
{
}
