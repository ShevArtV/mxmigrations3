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
 * Ожидаемую ошибку миграция подавляет явно: `@$modx->exec(…)`.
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

    /** Файлы xPDO любой линии: сам запрос отправляет он, а инициатор — кадр выше. Установщик
        пакетов (`transport`) — исключение: он выполняет чужой код. */
    private const XPDO = '~[/\\\\]xpdo[/\\\\](?!.*transport[/\\\\])~i';

    /** Методы модели: `$product->save()` доходит до xPDO через переопределённый метод пакета. */
    private const MODEL_CLASSES = ['xPDO', 'xPDOObject', 'xPDO\\xPDO', 'xPDO\\Om\\xPDOObject'];

    private \PDO $pdo;
    private string $mode;
    private bool $autoCreatesTables;
    private string $migrationsDir = '';
    private int $reporting = 0;
    /** @var int|null */
    private $errorMode = null;
    /** @var callable|null */
    private $previous = null;
    /** @var array<int, string> */
    private array $warnings = [];

    /** @param bool $autoCreatesTables настройка xPDO `auto_create_tables` */
    public function __construct(\PDO $pdo, string $mode, bool $autoCreatesTables = false)
    {
        $this->pdo = $pdo;
        $this->autoCreatesTables = $autoCreatesTables;
        $this->mode = $mode;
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
        if ($this->mode === self::OFF) {
            return $action();
        }

        $this->migrationsDir = (string)realpath(dirname($migrationPath));
        $this->errorMode = (int)$this->pdo->getAttribute(\PDO::ATTR_ERRMODE);
        if ($this->errorMode === \PDO::ERRMODE_SILENT) {
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);
        }
        $this->reporting = error_reporting();
        error_reporting($this->reporting | E_WARNING);
        $this->previous = set_error_handler([$this, 'handle']);
        try {
            return $action();
        } finally {
            restore_error_handler();
            error_reporting($this->reporting);
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, $this->errorMode);
        }
    }

    /** @return array<int, string> ошибки SQL вне кода миграции */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /** @internal обработчик ошибок PHP */
    public function handle(int $severity, string $message, string $file = '', int $line = 0): bool
    {
        $isSql = $severity === E_WARNING && preg_match('~^PDO(?:Statement)?::\w+\(\): SQLSTATE\[~', $message);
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

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        if ($this->isProbe($trace, $message)) {
            return true;
        }
        [$origin, $originLine] = $this->origin($trace);
        $text = (string)preg_replace('~^PDO(?:Statement)?::\w+\(\): ~', 'Ошибка SQL: ', $message);
        if ($this->mode === self::ALL || $this->isMigrationCode($origin)) {
            throw new SqlError($text . sprintf(' (%s:%d)', basename($origin), $originLine));
        }
        if (count($this->warnings) < self::MAX_WARNINGS) {
            $this->warnings[] = $text . sprintf(' (%s:%d)', basename($origin), $originLine);
        }

        return true;
    }

    /**
     * Собственная проверка xPDO «есть ли таблица»: ошибка для него — ожидаемый ответ, после
     * которого он создаёт таблицу сам.
     *
     * @param array<int, array<string, mixed>> $trace
     */
    private function isProbe(array $trace, string $message): bool
    {
        if (strpos($message, 'SQLSTATE[42S02]') === false) {
            return false;
        }
        foreach ($trace as $frame) {
            $function = (string)($frame['function'] ?? '');
            if ($function === 'createObjectContainer') {
                return true;
            }
            if ($this->autoCreatesTables && in_array($function, ['_loadRows', 'save'], true)) {
                return true;
            }
            $file = (string)($frame['file'] ?? '');
            if ($file !== '' && $file !== __FILE__ && !preg_match(self::XPDO, $file)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Первый кадр вне xPDO и методов модели — тот, кто попросил выполнить запрос.
     *
     * @param array<int, array<string, mixed>> $trace
     *
     * @return array{0: string, 1: int}
     */
    private function origin(array $trace): array
    {
        foreach ($trace as $index => $frame) {
            $file = (string)($frame['file'] ?? '');
            if ($file === '' || $file === __FILE__) {
                continue;
            }
            /* Следующий кадр описывает функцию, внутри которой сделан вызов. */
            $caller = (string)($trace[$index + 1]['class'] ?? '');
            if ($this->isMigrationCode($file) || (!preg_match(self::XPDO, $file) && !$this->isModel($caller))) {
                return [$file, (int)($frame['line'] ?? 0)];
            }
        }

        return ['', 0];
    }

    private function isModel(string $class): bool
    {
        foreach ($class === '' ? [] : self::MODEL_CLASSES as $model) {
            if (is_a($class, $model, true)) {
                return true;
            }
        }

        return false;
    }

    private function isMigrationCode(string $file): bool
    {
        return $file !== '' && $this->migrationsDir !== ''
            && strpos((string)realpath($file), $this->migrationsDir . DIRECTORY_SEPARATOR) === 0;
    }
}
