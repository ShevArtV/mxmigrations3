<?php

/**
 * Выполняет миграцию, которая возвращает функцию: загружает файл, вызывает функцию,
 * собирает вывод, следит за ошибками SQL и состоянием соединения.
 */

namespace MxMigrations\Platform\Pdo;

use MxMigrations\Core\MigrationFile;
use MxMigrations\Core\RunPolicy;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class CallableMigration
{
    private \PDO $pdo;
    private SessionGuard $session;
    private SqlErrorWatch $watch;
    /** @var callable|null */
    private $connection;

    /** @param callable|null $connection возвращает текущее соединение MODX: миграция могла его сменить */
    public function __construct(
        \PDO $pdo,
        RunPolicy $policy,
        bool $autoCreatesTables = false,
        ?callable $connection = null
    ) {
        $this->pdo = $pdo;
        $this->connection = $connection;
        $this->session = new SessionGuard($pdo);
        $this->watch = new SqlErrorWatch($pdo, $policy->getSqlErrors(), $autoCreatesTables, $policy->getSqlErrorPaths());
    }

    /** Процесс завершается посреди миграции. */
    public function abort(): void
    {
        $this->session->release();
    }

    /**
     * @param callable(string): mixed   $load подключает файл и возвращает то, что вернул он
     * @param callable(callable): mixed $call вызывает функцию миграции
     *
     * @throws \RuntimeException с выводом миграции и причиной
     */
    public function run(MigrationFile $file, callable $load, callable $call): string
    {
        $file->assertUnchanged();
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file->getPath(), true);
        }
        $this->session->remember();

        $level = ob_get_level();
        ob_start();
        $error = null;
        try {
            $this->watch->during($file->getPath(), function () use ($file, $load, $call): void {
                $this->invoke($file, $load, $call);
            });
        } catch (\Throwable $e) {
            $error = $e;
        }
        $lost = ob_get_level() <= $level;
        $output = '';
        while (ob_get_level() > $level) {
            $output = (string)ob_get_clean() . $output;
        }
        $error = $this->finish($error);
        foreach ($this->warnings($error, $lost) as $warning) {
            $output .= PHP_EOL . '[WARN] ' . $warning;
        }
        if ($error !== null) {
            throw new \RuntimeException(trim($output . PHP_EOL . $this->reason($error)), 0, $error);
        }

        return trim($output);
    }

    private function invoke(MigrationFile $file, callable $load, callable $call): void
    {
        $migration = $load($file->getPath());
        if (!is_callable($migration)) {
            throw new \RuntimeException(
                'PHP-миграция должна возвращать функцию вида `return function ($modx) {...};`, '
                . 'а файл вернул ' . gettype($migration) . '.'
            );
        }
        /* Файл могли подменить между чтением и подключением. */
        $file->assertUnchanged();
        if ($call($migration) === false) {
            throw new \RuntimeException('Миграция вернула false. Причину сообщайте исключением, '
                . 'а если это не ошибка — уберите возвращаемое значение.');
        }
    }

    private function finish(?\Throwable $error): ?\Throwable
    {
        $current = $this->currentPdo();
        try {
            $open = $this->session->restore();
            if ($current !== null && $current !== $this->pdo) {
                $open = $this->session->restore($current) || $open;
            }
        } catch (\PDOException $e) {
            return $error ?: new \RuntimeException(
                'После миграции потеряно соединение с базой: ' . $e->getMessage() . '. Проверьте, все ли изменения внесены.'
            );
        }
        if ($open && $error === null) {
            return new \RuntimeException('Миграция оставила открытую транзакцию — её изменения отменены. '
                . 'Добавьте commit; учтите, что ALTER и CREATE завершают транзакцию сами.');
        }

        return $error;
    }

    private function currentPdo(): ?\PDO
    {
        $pdo = $this->connection ? ($this->connection)() : $this->pdo;

        return $pdo instanceof \PDO ? $pdo : null;
    }

    /** @return array<int, string> */
    private function warnings(?\Throwable $error, bool $outputLost): array
    {
        $warnings = $this->watch->getWarnings();
        if ($outputLost) {
            $warnings[] = 'Миграция закрыла буфер вывода раннера (ob_end_clean, ob_end_flush): '
                . 'часть её вывода в журнал не попала.';
        }
        if ($error !== null) {
            $warnings = array_diff($warnings, [$error->getMessage()]);
        }
        if ($this->currentPdo() !== $this->pdo) {
            $warnings[] = 'Миграция сменила соединение MODX с базой: ошибки SQL в новом соединении раннер не видел, '
                . 'проверьте результат.';
        }

        return $warnings;
    }

    /** Причина сбоя; если до него была ошибка SQL, которую миграция перехватила, — сначала она. */
    private function reason(\Throwable $error): string
    {
        $first = $this->watch->getFirstError();
        if ($first === null || strpos($error->getMessage(), $first->getMessage()) !== false) {
            return $error->getMessage();
        }

        return $first->getMessage() . PHP_EOL . $error->getMessage();
    }
}
