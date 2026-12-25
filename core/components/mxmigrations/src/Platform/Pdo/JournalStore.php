<?php

/**
 * Журнал миграций в таблице MySQL.
 */

namespace MxMigrations\Platform\Pdo;

use MxMigrations\Core\JournalInterface;
use MxMigrations\Core\MigrationRecord;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class JournalStore implements JournalInterface
{
    private const NO_SUCH_TABLE = '42S02';
    /** ER_LOCK_WAIT_TIMEOUT: таблица журнала занята другим соединением. */
    private const LOCK_TIMEOUT = 1205;

    private \PDO $pdo;
    private string $table;

    /** @param string $table имя таблицы с префиксом */
    public function __construct(\PDO $pdo, string $table)
    {
        $this->pdo = $pdo;
        $this->table = '`' . str_replace('`', '``', $table) . '`';
    }

    public function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . $this->table . ' ('
            . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
            . '`name` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,'
            . '`checksum` VARCHAR(64) NOT NULL DEFAULT \'\','
            . '`applied_at` INT NOT NULL DEFAULT 0,'
            . '`applied_by` VARCHAR(100) NOT NULL DEFAULT \'\','
            . '`duration` INT UNSIGNED NOT NULL DEFAULT 0,'
            . '`status` VARCHAR(16) NOT NULL DEFAULT \'applied\','
            . '`output` MEDIUMTEXT NULL,'
            . '`previous_names` TEXT NULL,'
            . 'PRIMARY KEY (`id`), UNIQUE KEY `name` (`name`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );
        /* Таблица, созданная версиями до 1.3/2.3. */
        if (!$this->pdo->query('SHOW COLUMNS FROM ' . $this->table . " LIKE 'previous\\_names'")->fetch()) {
            $this->pdo->exec('ALTER TABLE ' . $this->table . ' ADD COLUMN `previous_names` TEXT NULL');
        }
    }

    public function all(): array
    {
        try {
            $statement = $this->pdo->query('SELECT * FROM ' . $this->table . ' ORDER BY `name`');
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === self::NO_SUCH_TABLE) {
                return [];
            }
            throw $e;
        }

        $records = [];
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            $record = MigrationRecord::fromArray($row);
            $records[$record->getName()] = $record;
        }

        return $records;
    }

    public function record(MigrationRecord $record): void
    {
        $data = $record->toArray();
        try {
            $this->write($data);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === self::LOCK_TIMEOUT) {
                throw new \RuntimeException(
                    'Журнал занят другим соединением, запись о миграции ' . $record->getName() . ' ('
                    . $record->getStatus() . ') не сделана. Найдите блокировку в SHOW FULL PROCESSLIST.',
                    0,
                    $e
                );
            }
            /* Результат миграции важнее её вывода: не записался текст — пишем без него. */
            $data['output'] = '[вывод не записан: ' . $e->getMessage() . ']';
            try {
                $this->write($data);
            } catch (\PDOException $again) {
                throw new \RuntimeException(
                    'Не удалось записать в журнал миграцию ' . $record->getName() . ' (' . $record->getStatus() . '): '
                    . $again->getMessage(),
                    0,
                    $again
                );
            }
        }
    }

    public function delete(string $name): void
    {
        $this->pdo->prepare('DELETE FROM ' . $this->table . ' WHERE `name` = ?')->execute([$name]);
    }

    public function rename(string $from, string $to, string $note = '', ?string $checksum = null): void
    {
        $record = $this->all()[$from] ?? null;
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->table . ' SET `name` = :to, `checksum` = :checksum, `previous_names` = :previous,'
            . ' `output` = TRIM(CONCAT(IFNULL(`output`, \'\'), CHAR(10), :note)) WHERE `name` = :from'
        );
        $statement->execute([
            'to' => $to,
            'from' => $from,
            'checksum' => $checksum ?? ($record ? $record->getChecksum() : ''),
            'previous' => implode("\n", array_unique(array_merge($record ? $record->getPreviousNames() : [], [$from]))),
            'note' => $note,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Не удалось переименовать запись журнала ' . $from . ' в ' . $to . '.');
        }
    }

    /** @param array<string, mixed> $data */
    private function write(array $data): void
    {
        $columns = array_keys($data);
        $updates = array_map(static function (string $column): string {
            return '`' . $column . '` = VALUES(`' . $column . '`)';
        }, array_diff($columns, ['name']));

        $this->pdo->prepare(
            'INSERT INTO ' . $this->table . ' (`' . implode('`, `', $columns) . '`) VALUES (:' . implode(', :', $columns) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates)
        )->execute($data);
    }
}
