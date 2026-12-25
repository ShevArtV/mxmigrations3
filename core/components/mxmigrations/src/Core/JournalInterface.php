<?php

/**
 * Контракт журнала миграций.
 *
 * Отделён от реализации, чтобы ядро раннера тестировалось без MODX и без БД:
 * `composer test` гоняется на голом PHP.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
interface JournalInterface
{
    /**
     * Создаёт таблицу журнала или добавляет недостающие колонки.
     *
     * Вызывается перед записью: журнал не может быть заведён миграцией, иначе получится
     * курица и яйцо. Команды просмотра таблицу не создают.
     */
    public function ensureTable(): void;

    /**
     * @return array<string, MigrationRecord> Ключ — имя миграции; пусто, если таблицы ещё нет.
     */
    public function all(): array;

    public function record(MigrationRecord $record): void;

    /** Удалить запись: раннер забудет, что миграция применялась. */
    public function delete(string $name): void;

    /**
     * Переименовать запись (призрак переименования), сохранив статус и время применения.
     * Старое имя остаётся в записи как прежнее.
     *
     * @param string      $note     примечание в вывод записи
     * @param string|null $checksum сумма файла под новым именем; null — не менять
     *
     * @throws \RuntimeException если записи нет или новое имя уже занято
     */
    public function rename(string $from, string $to, string $note = '', ?string $checksum = null): void;
}
