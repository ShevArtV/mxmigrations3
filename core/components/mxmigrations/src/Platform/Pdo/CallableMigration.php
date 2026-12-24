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
    private SessionGuard $session;
    private SqlErrorWatch $watch;

    public function __construct(\PDO $pdo, RunPolicy $policy, bool $autoCreatesTables = false)
    {
        $this->session = new SessionGuard($pdo);
        $this->watch = new SqlErrorWatch($pdo, $policy->getSqlErrors(), $autoCreatesTables);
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
        $output = '';
        while (ob_get_level() > $level) {
            $output = (string)ob_get_clean() . $output;
        }
        foreach ($this->watch->getWarnings() as $warning) {
            $output .= PHP_EOL . '[WARN] ' . $warning;
        }

        $error = $this->finish($error);
        if ($error !== null) {
            throw new \RuntimeException(trim($output . PHP_EOL . $error->getMessage()), 0, $error);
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
        try {
            $open = $this->session->restore();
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
}
