<?php

/**
 * Возвращает соединение MODX в исходное состояние после миграции.
 *
 * Незакрытая транзакция откатится при завершении процесса: записать такую миграцию
 * применённой значило бы потерять её изменения. Оставленные `foreign_key_checks = 0`, другой
 * режим SQL, уровень изоляции, кодировка, часовой пояс, сроки и пределы, текущая база или
 * блокировка таблиц испортили бы следующие миграции.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SessionGuard
{
    private const NUMBERS = [
        'autocommit', 'foreign_key_checks', 'unique_checks', 'group_concat_max_len',
        'innodb_lock_wait_timeout', 'sql_safe_updates',
    ];
    /* Кодировка соединения следует за collation_connection. */
    private const STRINGS = [
        'sql_mode', 'character_set_client', 'character_set_results', 'collation_connection', 'time_zone',
    ];

    /** ER_CANT_CHANGE_TX_CHARACTERISTICS: характеристики нельзя менять внутри транзакции. */
    private const INSIDE_TRANSACTION = 1568;

    private \PDO $pdo;
    /** @var array<int, string> настройки, которые есть у этого сервера */
    private array $names = [];
    /** @var array<string, string|null> */
    private array $before = [];

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function remember(): void
    {
        $this->before = $this->strict(function (): array {
            $this->names = array_merge(self::NUMBERS, self::STRINGS, [$this->isolationName()]);

            return $this->state();
        });
    }

    /**
     * @param \PDO|null $pdo другое соединение, если миграция переподключила MODX
     *
     * @return bool была ли открытая транзакция; она откатывается
     */
    public function restore(?\PDO $pdo = null): bool
    {
        $this->pdo = $pdo ?: $this->pdo;

        return $this->strict(function (): bool {
            $open = $this->rollBack();
            $this->pdo->exec('UNLOCK TABLES');
            $now = $this->state();
            foreach ($this->names as $name) {
                if ($now[$name] !== $this->before[$name]) {
                    $this->pdo->exec('SET SESSION ' . $name . ' = ' . $this->literal($name));
                }
            }
            if ($now['db'] !== $this->before['db'] && $this->before['db'] !== null) {
                $this->pdo->exec('USE `' . str_replace('`', '``', $this->before['db']) . '`');
            }

            return $open;
        });
    }

    /** Освобождает базу, когда процесс уже завершается: важна только запись в журнал. */
    public function release(): void
    {
        try {
            $this->strict(function (): void {
                $this->rollBack();
                $this->pdo->exec('UNLOCK TABLES');
            });
        } catch (\Throwable $e) {
            /* Соединения уже нет — вместе с ним сняты и блокировки. */
        }
    }

    private function literal(string $name): string
    {
        $value = $this->before[$name];
        if ($value === null) {
            return 'NULL';
        }

        return in_array($name, self::NUMBERS, true) ? $value : $this->pdo->quote($value);
    }

    private function rollBack(): bool
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();

            return true;
        }
        /* Транзакцию могли открыть запросом, а не методом PDO: спрашиваем сервер. */
        try {
            $this->pdo->exec('SET TRANSACTION READ WRITE');
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== self::INSIDE_TRANSACTION) {
                throw $e;
            }
            $this->pdo->exec('ROLLBACK');

            return true;
        }

        return false;
    }

    /** Уровень изоляции: в MySQL 5.7 и старых MariaDB настройка называется `tx_isolation`. */
    private function isolationName(): string
    {
        $names = $this->pdo->query("SHOW VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")
            ->fetchAll(\PDO::FETCH_COLUMN);

        return (string)min($names);
    }

    /** @return array<string, string|null> */
    private function state(): array
    {
        $statement = $this->pdo->query('SELECT @@SESSION.' . implode(', @@SESSION.', $this->names) . ', DATABASE()');
        $row = $statement->fetch(\PDO::FETCH_NUM);
        $statement->closeCursor();

        return array_combine(array_merge($this->names, ['db']), array_map(static function ($value): ?string {
            return $value === null ? null : (string)$value;
        }, $row));
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    private function strict(callable $action)
    {
        $mode = $this->pdo->getAttribute(\PDO::ATTR_ERRMODE);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        try {
            return $action();
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, $mode);
        }
    }
}
