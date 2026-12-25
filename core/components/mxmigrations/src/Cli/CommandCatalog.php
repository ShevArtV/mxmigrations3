<?php

/**
 * Команды раннера: какие аргументы и ключи принимает каждая и её справка.
 */

namespace MxMigrations\Cli;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class CommandCatalog
{
    /** Ключ без значения. */
    public const FLAG = 'flag';

    /** Ключ со значением: `--by=имя`. */
    public const VALUE = 'value';

    public const GLOBAL_OPTIONS = [
        'config' => [self::VALUE, 'путь к конфигу проекта; вместо него — переменная MXMIGRATIONS_CONFIG'],
        'allow-any-user' => [self::FLAG, 'не проверять, что раннер запущен от владельца кэша MODX'],
        'help' => [self::FLAG, 'справка по команде'],
    ];

    private const BY = [self::VALUE, 'кто выполнил (в журнал), до 100 символов'];
    private const APPLY = [self::FLAG, 'записать; без ключа — только показать'];

    /**
     * `arguments` — [подпись, минимум, максимум (null — сколько угодно)];
     * `dynamic` — ключи добавляет рецепт, их проверяет сама команда.
     */
    private const COMMANDS = [
        'status' => [
            'about' => 'состояние миграций; журнал не меняется',
            'options' => ['strict' => [self::FLAG, 'код возврата 2 при любом расхождении']],
        ],
        'up' => [
            'about' => 'выполнить недостающие миграции',
            'options' => [
                'dry-run' => [self::FLAG, 'показать очередь и ошибки, ничего не выполняя'],
                'allow-out-of-order' => [self::FLAG, 'разрешить метку раньше применённых при order = strict'],
                'by' => self::BY,
            ],
        ],
        'baseline' => [
            'about' => 'пометить миграции применёнными без выполнения; без имён — все неприменённые',
            'arguments' => ['[имя…]', 0, null],
            'options' => [
                'apply' => self::APPLY,
                'failed' => [self::FLAG, 'включить миграции, завершившиеся ошибкой'],
                'by' => self::BY,
            ],
        ],
        'journal:clean' => [
            'about' => 'привести журнал в порядок после переименования файлов; с именами — убрать записи, файлы которых удалены',
            'arguments' => ['[имя…]', 0, null],
            'options' => ['apply' => self::APPLY, 'by' => self::BY],
        ],
        'journal:accept' => [
            'about' => 'принять изменённый файл применённой миграции без выполнения',
            'arguments' => ['<имя…>', 1, null],
            'options' => ['apply' => self::APPLY, 'by' => self::BY],
        ],
        'journal:resolve' => [
            'about' => 'решить судьбу прерванной миграции',
            'arguments' => ['<имя>', 1, 1],
            'options' => [
                'as' => [self::VALUE, 'applied — изменения внесены, retry — выполнить заново'],
                'apply' => self::APPLY,
                'by' => self::BY,
            ],
        ],
        'new' => [
            'about' => 'создать миграцию по рецепту; ключи рецепта — recipe:help <рецепт>',
            'arguments' => ['<слаг>', 1, 1],
            'dynamic' => true,
            'options' => [
                'recipe' => [self::VALUE, 'имя рецепта, по умолчанию empty'],
                'purpose' => [self::VALUE, 'назначение миграции, попадёт в её описание'],
                'model' => [self::VALUE, 'модель из конфига, которую меняет миграция'],
                'apply' => self::APPLY,
            ],
        ],
        'model:build' => [
            'about' => 'собрать классы моделей по схемам',
            'options' => [
                'model' => [self::VALUE, 'только эта модель'],
                'apply' => self::APPLY,
            ],
        ],
        'recipe:list' => ['about' => 'список рецептов', 'options' => []],
        'recipe:help' => ['about' => 'ключи рецепта', 'arguments' => ['<рецепт>', 1, 1], 'options' => []],
        'help' => ['about' => 'эта справка', 'arguments' => ['[команда]', 0, 1], 'options' => []],
    ];

    public static function has(string $command): bool
    {
        return isset(self::COMMANDS[$command]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function options(string $command): array
    {
        return self::COMMANDS[$command]['options'] + self::GLOBAL_OPTIONS;
    }

    /** @return array{0: string, 1: int, 2: int|null} */
    public static function arguments(string $command): array
    {
        return self::COMMANDS[$command]['arguments'] ?? ['', 0, 0];
    }

    public static function isDynamic(string $command): bool
    {
        return !empty(self::COMMANDS[$command]['dynamic']);
    }

    public static function overview(): string
    {
        $text = "mxMigrations — миграции MODX\n\nКоманды:\n";
        foreach (self::COMMANDS as $name => $command) {
            $text .= '  ' . $name . ' — ' . $command['about'] . "\n";
        }

        return $text . "\nОбщие ключи:\n" . self::describe(self::GLOBAL_OPTIONS)
            . "\nСправка по команде: <команда> --help\n"
            . "Коды возврата: 0 — выполнено, 1 — ошибка при выполнении, 2 — отказ до выполнения.\n";
    }

    public static function help(string $command): string
    {
        $own = self::COMMANDS[$command]['options'];

        return trim($command . ' ' . self::arguments($command)[0]) . ' — ' . self::COMMANDS[$command]['about'] . "\n"
            . ($own ? "\nКлючи:\n" . self::describe($own) : '')
            . "\nОбщие ключи:\n" . self::describe(self::GLOBAL_OPTIONS);
    }

    /** @param array<string, array{0: string, 1: string}> $options */
    private static function describe(array $options): string
    {
        $text = '';
        foreach ($options as $name => [$type, $about]) {
            $text .= '  --' . $name . ($type === self::VALUE ? '=…' : '') . ' — ' . $about . "\n";
        }

        return $text;
    }
}
