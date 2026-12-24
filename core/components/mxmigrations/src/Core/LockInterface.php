<?php

/**
 * Контракт блокировки прогона миграций.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
interface LockInterface
{
    /** @return bool false — блокировку уже держит другой процесс. */
    public function acquire(): bool;

    /** Блокировка всё ещё наша: соединение не оборвалось и её не перехватили. */
    public function isHeld(): bool;

    public function release(): void;
}
