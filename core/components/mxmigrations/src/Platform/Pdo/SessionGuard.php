<?php

/**
 * Возвращает соединение MODX в исходное состояние после миграции.
 *
 * Незакрытая транзакция откатится при завершении процесса: записать такую миграцию
 * применённой значило бы потерять её изменения. Оставленные `foreign_key_checks = 0`,
 * другой режим SQL или другая текущая база испортили бы следующие миграции.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SessionGuard
{
    private const VARIABLES = ['autocommit', 'foreign_key_checks', 'unique_checks', 'sql_mode'];

    /** ER_CANT_CHANGE_TX_CHARACTERISTICS: характеристики нельзя менять внутри транзакции. */
    private const INSIDE_TRANSACTION = 1568;

    private \PDO $pdo;
    /** @var array<string, mixed> */
    private array $before = [];

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function remember(): void
    {
        $this->before = $this->strict(function (): array {
            return $this->state();
        });
    }

    /** @return bool была ли открытая транзакция; она откатывается */
    public function restore(): bool
    {
        return $this->strict(function (): bool {
            $open = $this->rollBack();
            $now = $this->state();
            foreach (self::VARIABLES as $name) {
                if ($now[$name] !== $this->before[$name]) {
                    $value = $name === 'sql_mode'
                        ? $this->pdo->quote((string)$this->before[$name])
                        : (string)(int)$this->before[$name];
                    $this->pdo->exec('SET SESSION ' . $name . ' = ' . $value);
                }
            }
            if ($now['db'] !== $this->before['db'] && $this->before['db'] !== null) {
                $this->pdo->exec('USE `' . str_replace('`', '``', (string)$this->before['db']) . '`');
            }

            return $open;
        });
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

    /** @return array<string, mixed> */
    private function state(): array
    {
        $statement = $this->pdo->query('SELECT @@SESSION.' . implode(', @@SESSION.', self::VARIABLES) . ', DATABASE()');
        $row = $statement->fetch(\PDO::FETCH_NUM);
        $statement->closeCursor();

        return array_combine(array_merge(self::VARIABLES, ['db']), $row);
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
