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
    /** @param string $message текст PDO: код ошибки берётся из него */
    public function __construct(string $message)
    {
        parent::__construct($message);
        if (preg_match('~SQLSTATE\[(\w+)\]: [^:]*: (\d+) (.*)~s', $message, $match)) {
            $this->code = $match[1];
            $this->errorInfo = [$match[1], (int)$match[2], $match[3]];
        }
    }
}
