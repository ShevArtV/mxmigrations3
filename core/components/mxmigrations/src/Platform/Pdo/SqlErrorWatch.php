<?php

/**
 * Следит за ошибками SQL, пока выполняется миграция.
 *
 * MODX держит PDO в «тихом» режиме: неудачный запрос возвращает false, и миграция, которая
 * это не проверила, считается успешной. На время миграции PDO переводится в режим
 * предупреждений, а предупреждение превращается в исключение.
 *
 * Режимы:
 *  - `direct` — исключение, если запрос отправил код самой миграции (в том числе через
 *    методы xPDO: `$modx->exec()`, `$object->save()`); ошибки внутри чужого кода, который
 *    она вызвала (установка пакета, процессор), попадают в вывод строкой `[WARN]`;
 *  - `all` — исключение в обоих случаях;
 *  - `off` — не следить.
 * Строку из нескольких запросов PDO выполняет целиком, а об ошибке сообщает только в первом:
 * во всех режимах, кроме `off`, она отклоняется так же, как ошибка SQL.
 * Ожидаемую ошибку миграция подавляет явно: `@$modx->exec(…)`. Исключение, которое она
 * перехватила сама, считается обработанным.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SqlErrorWatch
{
    public const DIRECT = 'direct';
    public const ALL = 'all';
    public const OFF = 'off';

    private const MAX_WARNINGS = 20;

    private \PDO $pdo;
    private string $mode;
    private bool $autoCreatesTables;
    /** @var array<int, string> каталоги, код которых считается кодом миграции */
    private array $ownPaths;
    /** @var array<int, string> */
    private array $ownDirs = [];
    private int $reporting = 0;
    /** @var int|null */
    private $errorMode = null;
    /** @var array<int, mixed>|null прежний класс запросов PDO; null — раннер его не менял */
    private ?array $statementClass = null;
    /** @var callable|null */
    private $previous = null;
    /** @var array<int, string> */
    private array $warnings = [];
    /** @var \Throwable|null первая ошибка, брошенная за время миграции */
    private $first = null;

    /**
     * @param bool               $autoCreatesTables настройка xPDO `auto_create_tables`
     * @param array<int, string> $ownPaths          каталоги кода, который пишут вместе с миграциями
     */
    public function __construct(\PDO $pdo, string $mode, bool $autoCreatesTables = false, array $ownPaths = [])
    {
        $this->pdo = $pdo;
        $this->autoCreatesTables = $autoCreatesTables;
        $this->mode = $mode;
        $this->ownPaths = $ownPaths;
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    public function during(string $migrationPath, callable $action)
    {
        $this->warnings = [];
        $this->first = null;
        if ($this->mode === self::OFF) {
            return $action();
        }

        $this->ownDirs = array_filter(array_map('realpath', array_merge([dirname($migrationPath)], $this->ownPaths)));
        $this->errorMode = (int)$this->pdo->getAttribute(\PDO::ATTR_ERRMODE);
        /* И вместо исключений самого PDO: их проглотил бы xPDO::call(), а раннер не узнал бы. */
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);
        $this->reporting = error_reporting();
        error_reporting($this->reporting | E_WARNING);
        $this->previous = set_error_handler([$this, 'handle']);
        $this->watchStatements();
        try {
            return $action();
        } finally {
            $this->checkIntact();
            error_reporting($this->reporting);
            if ($this->statementClass !== null) {
                $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, $this->statementClass);
                $this->statementClass = null;
            }
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, $this->errorMode);
        }
    }

    /** @return array<int, string> ошибки SQL вне кода миграции и сбои самого слежения */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /** Первая ошибка SQL, о которой узнала миграция; она могла её обработать. */
    public function getFirstError(): ?\Throwable
    {
        return $this->first;
    }

    /** @internal обработчик ошибок PHP */
    public function handle(int $severity, string $message, string $file = '', int $line = 0): bool
    {
        $isSql = $severity === E_WARNING && preg_match('~^PDO(?:Statement)?::\w+\(\): SQLSTATE\[~', $message);
        if ($severity === E_USER_ERROR) {
            /* Обработчик MODX только пишет её в журнал сайта, и миграция пошла бы дальше. */
            throw new \Error('Ошибка PHP: ' . $message . sprintf(' (%s:%d)', basename($file), $line));
        }
        if (!$isSql) {
            /* Уровень, который площадка не показывала и до нас. */
            if (!($this->reporting & $severity)) {
                return true;
            }

            return $this->previous ? (bool)($this->previous)($severity, $message, $file, $line) : false;
        }
        /* `@` перед вызовом: миграция ждёт эту ошибку. */
        if (!(error_reporting() & E_WARNING)) {
            return true;
        }

        $trace = new SqlTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), $this->ownDirs);
        if (strpos($message, 'SQLSTATE[42S02]') !== false && $trace->isTableProbe($this->autoCreatesTables)) {
            return true;
        }
        $this->report(
            (string)preg_replace('~^PDO(?:Statement)?::\w+\(\): ~', 'Ошибка SQL: ', $message),
            $trace,
            $this->mode === self::ALL || $this->errorMode === \PDO::ERRMODE_EXCEPTION
        );

        return true;
    }

    /** @internal вызывает каждый запрос, созданный за время миграции */
    public function inspect(string $sql): void
    {
        /* Так `quote()` отвечает при NO_BACKSLASH_ESCAPES: соединение знает текущий режим. */
        $hasBackslash = $this->pdo->quote("'") !== "''''";
        if (!(error_reporting() & E_WARNING) || !SqlStatements::isMultiple($sql, $hasBackslash)) {
            return;
        }
        $this->report(
            'Несколько запросов в одном вызове: разделите их или возьмите exec()',
            new SqlTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), $this->ownDirs),
            $this->mode === self::ALL
        );
    }

    /**
     * @param bool $stopsForeign остановить миграцию, даже если запрос отправил чужой код
     *
     * @throws SqlError|SqlErrorEscape
     */
    private function report(string $message, SqlTrace $trace, bool $stopsForeign): void
    {
        [$origin, $originLine] = $trace->origin();
        $text = $message . sprintf(' (%s:%d)', basename($origin), $originLine);
        $isOwn = $trace->isOwn($origin);
        if (!$isOwn) {
            /* И в режиме `all`: чужой код может перехватить исключение и промолчать. */
            $this->warn($text);
        }
        if ($isOwn || $stopsForeign) {
            $error = $trace->isSwallowedByXpdo() && ($isOwn || $this->mode === self::ALL)
                ? new SqlErrorEscape($text)
                : new SqlError($text);
            $this->first = $this->first ?: $error;
            throw $error;
        }
    }

    /** Чужой класс запросов заменить нельзя: код сайта рассчитывает на его методы. */
    private function watchStatements(): void
    {
        $current = (array)$this->pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS);
        if (ltrim((string)($current[0] ?? ''), '\\') === \PDOStatement::class
            && !$this->pdo->getAttribute(\PDO::ATTR_PERSISTENT)
            && $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [WatchedStatement::class, [$this]])) {
            $this->statementClass = $current;

            return;
        }
        $this->warn('Соединение MODX постоянное или со своим классом запросов: несколько запросов в одном вызове'
            . ' раннер не заметит — отправляйте их по одному.');
    }

    /** Миграция могла отключить слежение: молчать об этом нельзя, сама миграция не ошибочна. */
    private function checkIntact(): void
    {
        $changed = [];
        if ((int)$this->pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_WARNING) {
            $changed[] = 'режим ошибок PDO';
        }
        $class = (array)$this->pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS);
        if ($this->statementClass !== null && ($class[0] ?? '') !== WatchedStatement::class) {
            $changed[] = 'класс запросов PDO';
        }
        if (!(error_reporting() & E_WARNING)) {
            $changed[] = 'уровень error_reporting';
        }
        /* Чужие обработчики поверх нашего снимаются вместе с ним. */
        $displaced = false;
        while (($handler = $this->currentHandler()) !== null) {
            restore_error_handler();
            if ($handler === [$this, 'handle']) {
                break;
            }
            $displaced = true;
        }
        if ($displaced || $handler === null) {
            $changed[] = 'обработчик ошибок PHP';
        }
        if ($handler === null && $this->previous) {
            set_error_handler($this->previous);
        }
        if ($changed) {
            $this->warn('Во время миграции изменены: ' . implode(', ', $changed)
                . '. Ошибки SQL после этого раннер мог не увидеть — проверьте результат или возвращайте прежние значения.');
        }
    }

    private function currentHandler(): ?callable
    {
        $handler = set_error_handler(static function (): bool {
            return false;
        });
        restore_error_handler();

        return $handler;
    }

    private function warn(string $text): void
    {
        if (count($this->warnings) < self::MAX_WARNINGS) {
            $this->warnings[] = $text;
        }
    }
}
