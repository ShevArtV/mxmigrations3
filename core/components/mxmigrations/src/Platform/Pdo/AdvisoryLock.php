<?php

/**
 * Блокировка прогона миграций через MySQL GET_LOCK.
 *
 * Почему не lock-файл: блокировать надо доступ к БД, а не к каталогу. Раннер могут
 * запустить из разных мест (деплой-скрипт, крон, руками по SSH) и даже с разных
 * хостов, смотрящих в одну базу, — файловый лок такие запуски не увидит.
 *
 * Блокировка живёт в рамках соединения: если процесс убили `kill -9`, MySQL снимет
 * её сам при разрыве соединения — зависшего лока не остаётся. По той же причине
 * раннер перепроверяет её по ходу прогона (`isHeld`).
 */

namespace MxMigrations\Platform\Pdo;

use MxMigrations\Core\LockInterface;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class AdvisoryLock implements LockInterface
{
    /** Имя лока в MySQL ограничено 64 символами. */
    private const MAX_NAME_LENGTH = 64;

    private \PDO $pdo;
    private string $name;
    private bool $held = false;

    public function __construct(\PDO $pdo, string $database, string $key)
    {
        $this->pdo = $pdo;
        $this->name = self::nameFor($database, $key);
    }

    /**
     * Лок в MySQL глобален для всего сервера, а не для базы: имя базы в ключе не даёт двум
     * сайтам на одном сервере блокировать друг друга. Длинное имя обрезается с хешем, чтобы
     * разные проекты не получили одинаковый хвост.
     */
    public static function nameFor(string $database, string $key): string
    {
        $name = $database . ':' . $key;
        if (mb_strlen($name, 'UTF-8') <= self::MAX_NAME_LENGTH) {
            return $name;
        }
        $hash = substr(hash('sha256', $name), 0, 24);

        return mb_substr($name, 0, self::MAX_NAME_LENGTH - 25, 'UTF-8') . ':' . $hash;
    }

    public function acquire(): bool
    {
        $this->held = $this->ask('SELECT GET_LOCK(:name, 0)') === 1;

        return $this->held;
    }

    public function isHeld(): bool
    {
        if (!$this->held) {
            return false;
        }
        try {
            $this->held = $this->ask('SELECT IS_USED_LOCK(:name) = CONNECTION_ID()') === 1;
        } catch (\PDOException $e) {
            $this->held = false;
        }

        return $this->held;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->held = false;
        try {
            $this->ask('SELECT RELEASE_LOCK(:name)');
        } catch (\PDOException $e) {
            /* Соединение оборвано — вместе с ним MySQL уже снял блокировку. */
        }
    }

    private function ask(string $sql): int
    {
        /* Обрыв соединения PDO сопровождает предупреждением PHP; причину скажет исключение. */
        $statement = @$this->pdo->prepare($sql);
        @$statement->execute(['name' => $this->name]);

        return (int)$statement->fetchColumn();
    }
}
