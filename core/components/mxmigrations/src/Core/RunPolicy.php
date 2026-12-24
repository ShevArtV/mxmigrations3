<?php

/**
 * Развилки поведения раннера, которые проект задаёт в конфиге.
 *
 * Значения по умолчанию — самые осторожные из совместимых с обычной выкладкой.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class RunPolicy
{
    /** Допустимые значения; первое — по умолчанию. */
    private const CHOICES = [
        /* Ошибки SQL: из кода миграции / из любого вызванного ею кода / не отслеживать. */
        'sql_errors' => ['direct', 'all', 'off'],
        /* Миграция старого образца без проверки PHP_SAPI: отклонить или выполнить. */
        'legacy_web_guard' => ['require', 'ignore'],
        /* Совпадение содержимого — переименование: всегда / если старого файла нет / никогда. */
        'rename_by_content' => ['always', 'missing', 'never'],
        /* `@renamed-from` с именем, которого нет в журнале. */
        'unknown_rename' => ['error', 'run'],
        /* Ни один файл каталога не встречается в журнале, а журнал не пуст. */
        'journal_mismatch' => ['error', 'warn'],
    ];

    public const DEFAULT_LEGACY_TIMEOUT = 3600;

    /** @var array<string, string> */
    private array $values = [];
    /** @var array<int, string> */
    private array $sqlErrorPaths = [];
    private int $legacyTimeout;
    private bool $checkUser;

    /** @param array<string, mixed> $config массив конфига проекта; лишние ключи не читаются */
    public function __construct(array $config = [])
    {
        foreach (self::CHOICES as $key => $allowed) {
            $value = $config[$key] ?? $allowed[0];
            if (!is_string($value) || !in_array($value, $allowed, true)) {
                throw new \InvalidArgumentException(
                    $key . ' в конфиге принимает значения: ' . implode(', ', $allowed) . '.'
                );
            }
            $this->values[$key] = $value;
        }

        foreach ((array)($config['sql_errors_paths'] ?? []) as $path) {
            if (!is_string($path) || !is_dir($path)) {
                throw new \InvalidArgumentException('sql_errors_paths в конфиге — список существующих каталогов; не найден: '
                    . (is_string($path) ? $path : gettype($path)) . '.');
            }
            $this->sqlErrorPaths[] = $path;
        }

        $timeout = $config['legacy_timeout'] ?? self::DEFAULT_LEGACY_TIMEOUT;
        if (!is_int($timeout) || $timeout < 0) {
            throw new \InvalidArgumentException('legacy_timeout в конфиге — целое число секунд, 0 — без ограничения.');
        }
        $this->legacyTimeout = $timeout;

        $checkUser = $config['check_user'] ?? true;
        if (!is_bool($checkUser)) {
            throw new \InvalidArgumentException('check_user в конфиге — true или false.');
        }
        $this->checkUser = $checkUser;
    }

    /** @return array<int, string> ключи конфига, которые читает эта политика */
    public static function keys(): array
    {
        return array_merge(array_keys(self::CHOICES), ['sql_errors_paths', 'legacy_timeout', 'check_user']);
    }

    public function getSqlErrors(): string
    {
        return $this->values['sql_errors'];
    }

    /** @return array<int, string> каталоги, ошибки SQL в коде которых валят миграцию как её собственные */
    public function getSqlErrorPaths(): array
    {
        return $this->sqlErrorPaths;
    }

    public function requiresWebGuard(): bool
    {
        return $this->values['legacy_web_guard'] === 'require';
    }

    /** @param bool $fileRemains файл под прежним именем ещё лежит в каталоге */
    public function renamesByContent(bool $fileRemains): bool
    {
        $mode = $this->values['rename_by_content'];

        return $mode === 'always' || ($mode === 'missing' && !$fileRemains);
    }

    public function rejectsUnknownRename(): bool
    {
        return $this->values['unknown_rename'] === 'error';
    }

    public function rejectsJournalMismatch(): bool
    {
        return $this->values['journal_mismatch'] === 'error';
    }

    public function getLegacyTimeout(): int
    {
        return $this->legacyTimeout;
    }

    public function checksUser(): bool
    {
        return $this->checkUser;
    }
}
