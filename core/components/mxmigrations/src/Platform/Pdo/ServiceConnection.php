<?php

/**
 * Отдельное соединение раннера для журнала и блокировки.
 *
 * Миграция работает в соединении MODX и может закрыть его, сменить базу или режим SQL,
 * оставить открытую транзакцию. Журнал и блокировка от этого зависеть не должны.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ServiceConnection
{
    /** Миграция может идти часами: соединение не должно закрыться по простою. */
    private const IDLE_TIMEOUT = 604800;

    /** Дольше запись в журнал чужую блокировку не ждёт: раннер обязан ответить, а не висеть. */
    private const LOCK_TIMEOUT = 30;

    /** @var array<int, array{0: object, 1: \PDO}> соединение на объект площадки */
    private static array $opened = [];

    /**
     * @param object               $owner  объект MODX: у журнала и блокировки общее соединение
     * @param array<string, mixed> $config dsn, username, password, driverOptions
     */
    public static function shared(object $owner, array $config): \PDO
    {
        $id = spl_object_id($owner);
        if (!isset(self::$opened[$id])) {
            /* Владельца держим вместе с соединением: номер объекта PHP использует повторно. */
            self::$opened[$id] = [$owner, self::open($config)];
        }

        return self::$opened[$id][1];
    }

    /** @param array<string, mixed> $config */
    public static function open(array $config): \PDO
    {
        $options = is_array($config['driverOptions'] ?? null) ? $config['driverOptions'] : [];
        unset($options[\PDO::ATTR_PERSISTENT], $options[\PDO::ATTR_STATEMENT_CLASS]);
        $options[\PDO::ATTR_ERRMODE] = \PDO::ERRMODE_EXCEPTION;

        try {
            $pdo = new \PDO(
                (string)($config['dsn'] ?? ''),
                (string)($config['username'] ?? ''),
                (string)($config['password'] ?? ''),
                $options
            );
        } catch (\PDOException $e) {
            /* Без предыдущего исключения: в его трассировке — аргументы с паролем. */
            throw new \RuntimeException('Не удалось открыть служебное соединение с базой: ' . $e->getMessage());
        }
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION', autocommit = 1, lock_wait_timeout = "
            . self::LOCK_TIMEOUT . ', innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT);
        self::keepAlive($pdo);

        return $pdo;
    }

    public static function keepAlive(\PDO $pdo): void
    {
        $pdo->exec('SET SESSION wait_timeout = ' . self::IDLE_TIMEOUT);
    }
}
