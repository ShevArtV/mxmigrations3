<?php

/**
 * Исполнитель, который умеет освободить базу после оборванной миграции.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
interface AbortableExecutorInterface extends ExecutorInterface
{
    /**
     * Миграция завершила процесс сама (`exit`, фатальная ошибка). Снимает её блокировки и
     * откатывает транзакцию, чтобы запись о сбое в журнал их не ждала. Исключений не бросает.
     */
    public function abort(): void;
}
