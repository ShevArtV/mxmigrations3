<?php

/**
 * Стек вызовов запроса с ошибкой: кто его попросил и кто перехватит исключение по дороге.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SqlTrace
{
    /** Файлы xPDO любой линии: сам запрос отправляет он, а инициатор — кадр выше. Установщик
        пакетов (`transport`) — исключение: он выполняет чужой код. */
    private const XPDO = '~[/\\\\]xpdo[/\\\\](?!.*transport[/\\\\])~i';

    /** Методы модели: `$product->save()` доходит до xPDO через переопределённый метод пакета. */
    private const MODEL_CLASSES = ['xPDO', 'xPDOObject', 'xPDO\\xPDO', 'xPDO\\Om\\xPDOObject'];

    /** @var array<int, array<string, mixed>> */
    private array $frames = [];
    /** @var array<int, string> */
    private array $ownDirs;

    /**
     * @param array<int, array<string, mixed>> $trace   debug_backtrace()
     * @param array<int, string>               $ownDirs каталоги, код которых считается кодом миграции
     */
    public function __construct(array $trace, array $ownDirs)
    {
        $this->ownDirs = $ownDirs;
        foreach ($trace as $frame) {
            if (strpos((string)($frame['class'] ?? ''), __NAMESPACE__ . '\\') !== 0) {
                $this->frames[] = $frame;
            }
        }
    }

    /**
     * Первый кадр вне xPDO и методов модели — тот, кто попросил выполнить запрос.
     *
     * @return array{0: string, 1: int}
     */
    public function origin(): array
    {
        foreach ($this->frames as $index => $frame) {
            $file = (string)($frame['file'] ?? '');
            if ($file === '') {
                continue;
            }
            /* Следующий кадр описывает функцию, внутри которой сделан вызов. */
            $caller = (string)($this->frames[$index + 1]['class'] ?? '');
            if ($this->isOwn($file) || (!preg_match(self::XPDO, $file) && !$this->isModel($caller))) {
                return [$file, (int)($frame['line'] ?? 0)];
            }
        }

        return ['', 0];
    }

    /** Между запросом и его инициатором стоит `xPDO::call()`: исключение он проглотит. */
    public function isSwallowedByXpdo(): bool
    {
        foreach ($this->frames as $index => $frame) {
            if (($frame['function'] ?? '') === 'call' && $this->isXpdo((string)($frame['class'] ?? ''))) {
                return true;
            }
            $file = (string)($frame['file'] ?? '');
            $caller = (string)($this->frames[$index + 1]['class'] ?? '');
            if ($file !== '' && !preg_match(self::XPDO, $file) && !$this->isModel($caller)) {
                return false;
            }
        }

        return false;
    }

    /** Собственная проверка xPDO «есть ли таблица»: после ошибки он создаёт таблицу сам. */
    public function isTableProbe(bool $autoCreatesTables): bool
    {
        foreach ($this->frames as $frame) {
            $function = (string)($frame['function'] ?? '');
            if ($function === 'createObjectContainer') {
                return true;
            }
            if ($autoCreatesTables && in_array($function, ['_loadRows', 'save'], true)) {
                return true;
            }
            $file = (string)($frame['file'] ?? '');
            if ($file !== '' && !preg_match(self::XPDO, $file)) {
                return false;
            }
        }

        return false;
    }

    public function isOwn(string $file): bool
    {
        $path = $file === '' ? '' : (string)realpath($file);
        foreach ($this->ownDirs as $dir) {
            if ($path !== '' && $dir !== '' && strpos($path, rtrim($dir, '/\\') . DIRECTORY_SEPARATOR) === 0) {
                return true;
            }
        }

        return false;
    }

    private function isXpdo(string $class): bool
    {
        return $class !== '' && (is_a($class, 'xPDO', true) || is_a($class, 'xPDO\\xPDO', true));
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
}
