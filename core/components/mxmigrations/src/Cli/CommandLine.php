<?php

/**
 * Строгий разбор командной строки.
 *
 * Непонятый ключ — отказ, а не молчаливый пропуск: опечатка в `--dry-run` не должна
 * превращать проверку в настоящий прогон.
 */

namespace MxMigrations\Cli;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class CommandLine
{
    private string $command;
    /** @var array<int, string> */
    private array $arguments;
    /** @var array<string, string|true> */
    private array $options;

    /** @param array<int, string> $argv аргументы без имени скрипта */
    public function __construct(array $argv)
    {
        [$words, $options] = $this->split($argv);
        $command = array_shift($words);
        if ($command === null) {
            /* Ключ без команды — почти наверняка потерянное слово `up`, а не просьба о справке. */
            if (array_diff_key($options, ['help' => true])) {
                throw new UsageException('Не указана команда. Список — mxmigrations help.');
            }
            $command = 'help';
        }
        if (!CommandCatalog::has($command)) {
            throw new UsageException('Неизвестная команда: ' . $command . '. Список — mxmigrations help.');
        }
        $this->command = $command;
        $this->arguments = $words;
        $this->options = $options;
        $this->validate();
    }

    public function getCommand(): string
    {
        return $this->command;
    }

    /** @return array<int, string> */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    public function has(string $option): bool
    {
        return isset($this->options[$option]);
    }

    public function get(string $option): ?string
    {
        return isset($this->options[$option]) ? (string)$this->options[$option] : null;
    }

    /** Текст справки, если просили её, а не выполнение. */
    public function getHelp(): ?string
    {
        if ($this->command === 'help') {
            $topic = $this->arguments[0] ?? null;
            if ($topic !== null && !CommandCatalog::has($topic)) {
                throw new UsageException('Неизвестная команда: ' . $topic . '. Список — mxmigrations help.');
            }

            return $topic === null ? CommandCatalog::overview() : CommandCatalog::help($topic);
        }

        return $this->has('help') ? CommandCatalog::help($this->command) : null;
    }

    /**
     * Ключи рецепта: те, которых нет в описании команды.
     *
     * @return array<string, string|true>
     */
    public function getExtra(): array
    {
        return array_diff_key($this->options, CommandCatalog::options($this->command));
    }

    /**
     * @param array<int, string> $argv
     *
     * @return array{0: array<int, string>, 1: array<string, string|true>}
     */
    private function split(array $argv): array
    {
        $words = [];
        $options = [];
        foreach ($argv as $argument) {
            if ($argument === '') {
                throw new UsageException('Пустой аргумент в командной строке. Проверьте переменные в скрипте запуска.');
            }
            if ($argument[0] !== '-') {
                $words[] = $argument;
                continue;
            }
            if (!preg_match('~^--([a-z][a-z0-9-]*)(?:=(.*))?$~s', $argument, $match)) {
                throw new UsageException('Непонятный ключ: ' . $argument . '. Ключи пишутся так: --имя или --имя=значение.');
            }
            if (isset($options[$match[1]])) {
                throw new UsageException('Ключ --' . $match[1] . ' указан дважды.');
            }
            $options[$match[1]] = $match[2] ?? true;
        }

        return [$words, $options];
    }

    private function validate(): void
    {
        $hint = ' Справка — mxmigrations ' . $this->command . ' --help.';
        if ($this->command === 'up' && $this->has('ignore-checksum')) {
            throw new UsageException('Ключ --ignore-checksum убран: изменённые миграции принимаются по именам — '
                . 'journal:accept <имя…> --apply, затем up.');
        }

        $known = CommandCatalog::options($this->command);
        foreach ($this->options as $name => $value) {
            if (!isset($known[$name])) {
                if (CommandCatalog::isDynamic($this->command)) {
                    continue;
                }
                throw new UsageException('Команда ' . $this->command . ' не знает ключ --' . $name . '.' . $hint);
            }
            if ($known[$name][0] === CommandCatalog::FLAG && $value !== true) {
                throw new UsageException('Ключ --' . $name . ' пишется без значения.' . $hint);
            }
            if ($known[$name][0] === CommandCatalog::VALUE && ($value === true || trim($value) === '')) {
                throw new UsageException('Ключу --' . $name . ' нужно значение: --' . $name . '=….' . $hint);
            }
        }

        if ($this->has('help')) {
            return;
        }
        [$label, $min, $max] = CommandCatalog::arguments($this->command);
        $count = count($this->arguments);
        if ($count < $min) {
            throw new UsageException('Команде ' . $this->command . ' нужен аргумент ' . $label . '.' . $hint);
        }
        if ($max !== null && $count > $max) {
            throw new UsageException('Лишний аргумент: ' . $this->arguments[$max] . '.' . $hint);
        }
    }
}
