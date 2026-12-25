<?php

/**
 * Запрос, который миграция получает от PDO: сообщает раннеру свой текст.
 *
 * Драйвер MySQL возвращает из `query()` и `execute()` ответ только на первый запрос строки.
 * Ошибка второго видна лишь тому, кто дочитал все ответы, поэтому такие строки раннер отклоняет.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class WatchedStatement extends \PDOStatement
{
    /** Вызывает PDO: после `prepare()` и после первого ответа на `query()`. */
    protected function __construct(SqlErrorWatch $watch)
    {
        $watch->inspect($this->queryString);
    }
}
