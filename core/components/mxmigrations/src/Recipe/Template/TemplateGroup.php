<?php

/**
 * Общее для шаблонов миграций: проверка ключей команды и подстановка в текст.
 *
 * Имена таблиц, колонок и индексов попадают в SQL, поэтому принимаются только из латиницы,
 * цифр и подчёркивания: `escape()` в xPDO кавычки внутри имени не экранирует.
 */

namespace MxMigrations\Recipe\Template;

use MxMigrations\Recipe\Platform;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
abstract class TemplateGroup
{
    private const IDENTIFIER = '~^[A-Za-z0-9_]+$~D';

    /** Начало тела, общее для рецептов с одной таблицей: имя и проверка, что она есть. */
    protected const TABLE = <<<'PHP'
    $table = (string)$modx->getOption('table_prefix', null, 'modx_') . {{table}};
    $run = static function (string $sql) use ($modx) {
        $result = $modx->query($sql);
        if ($result === false) {
            throw new RuntimeException('Не выполнился запрос: ' . $sql . ' — ' . implode(' ', $modx->errorInfo()));
        }

        return $result;
    };

    $exists = $run(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        . ' AND TABLE_NAME = ' . $modx->quote($table)
    )->fetchColumn();
    if (!(int)$exists) {
        throw new RuntimeException('Таблицы ' . $table . ' нет. Имя в рецепте указывается без префикса.');
    }
PHP;

    /** @param array<string, mixed> $params */
    abstract public function render(string $recipe, array $params): string;

    /**
     * Подставляет готовые литералы PHP. Замена однопроходная: текст внутри значений
     * подстановкой не считается.
     *
     * @param array<string, string> $literals
     */
    protected function fill(string $body, array $literals): string
    {
        $pairs = ['{{modx}}' => Platform::MODX_TYPE];
        foreach ($literals as $name => $literal) {
            $pairs['{{' . $name . '}}'] = $literal;
        }

        return strtr(strtr($body, ['{{begin}}' => self::TABLE]), $pairs);
    }

    /** @param array<string, mixed> $params */
    protected function string(array $params, string $key, string $hint): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("Для этого рецепта нужен ключ --{$key}=…: {$hint}.");
        }

        return trim($value);
    }

    /** @param array<string, mixed> $params */
    protected function identifier(array $params, string $key, string $hint): string
    {
        return $this->literal($this->assertIdentifier($this->string($params, $key, $hint), $key));
    }

    /** @param array<string, mixed> $params */
    protected function className(array $params, string $default): string
    {
        $class = isset($params['class']) ? $this->string($params, 'class', 'имя класса') : $default;
        if (!preg_match('~^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$~D', $class)) {
            throw new \InvalidArgumentException('Недопустимое имя класса в --class: ' . $class . '.');
        }

        return $class;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<int, string>
     */
    protected function values(array $params, string $key, string $hint): array
    {
        $value = $params[$key] ?? null;
        if (is_string($value)) {
            $value = array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
        }
        if (!is_array($value) || !$value) {
            throw new \InvalidArgumentException("Для этого рецепта нужен ключ --{$key}=…: {$hint}.");
        }

        return array_values(array_unique(array_map('strval', $value)));
    }

    protected function assertIdentifier(string $value, string $key): string
    {
        if (!preg_match(self::IDENTIFIER, $value)) {
            throw new \InvalidArgumentException(
                'Недопустимое имя в --' . $key . ': ' . $value . '. Разрешены латиница, цифры и подчёркивание.'
            );
        }

        return $value;
    }

    /** Строковый литерал PHP. */
    protected function literal(string $value): string
    {
        return var_export($value, true);
    }

    /**
     * Список строк как литерал PHP — по строке на элемент, чтобы диффы читались.
     *
     * @param array<int, string> $values
     */
    protected function literals(array $values): string
    {
        if (count($values) === 1) {
            return '[' . $this->literal($values[0]) . ']';
        }
        $lines = array_map(function (string $value): string {
            return '        ' . $this->literal($value) . ',';
        }, $values);

        return "[\n" . implode("\n", $lines) . "\n    ]";
    }
}
