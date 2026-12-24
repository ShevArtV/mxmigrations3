<?php

/**
 * Атрибуты поля xPDO-схемы по определению колонки.
 *
 * Новая колонка получает ровно то, что названо; у изменённой всё, о чём определение молчит,
 * остаётся прежним — так же, как рецепт поступает с самой колонкой.
 */

namespace MxMigrations\Model;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class SqlFieldDefinition
{
    /** Каким типам колонки подходит phptype; остальные (json, array, свои) — строковым и двоичным. */
    private const FITS = [
        'integer' => ['tinyint', 'integer', 'year'],
        'boolean' => ['tinyint', 'bit'],
        'float' => ['float'],
        'string' => ['string'],
        'timestamp' => ['datetime', 'integer'],
        'datetime' => ['datetime', 'integer'],
        'date' => ['date', 'integer'],
        'binary' => ['binary'],
        'bit' => ['bit'],
    ];
    private const PHP_ALIASES = ['int' => 'integer', 'bool' => 'boolean', 'double' => 'float'];

    /** Части атрибутов `attributes` и `extra`, которые задаёт определение. */
    private const PARTS = [
        'unsigned' => '~\b(?:unsigned|signed|zerofill)\b~i',
        'charset' => '~\b(?:(?:character\s+set|charset|collate)\s+\w+|binary|ascii|unicode)\b~i',
        'on update' => '~\bon\s+update\s+\w+(?:\(\d*\))?~i',
        'auto_increment' => '~\bauto_increment\b~i',
    ];

    /**
     * @param array<string, string> $field   нынешние атрибуты поля
     * @param bool                  $created колонка создаётся: чего в определении нет, того нет и в базе
     *
     * @return array<string, string>
     */
    public function merge(array $field, SqlColumnDefinition $definition, bool $created): array
    {
        $kept = $created ? [] : $definition->getUnspecified();
        $type = $definition->getType();
        $field['phptype'] = $this->phpType($field, $definition);
        $field['dbtype'] = $type;
        $field['precision'] = $definition->getPrecision();
        if (!in_array('null', $kept, true)) {
            $field['null'] = $definition->get('null') ?? 'true';
        }
        if (!in_array('default', $kept, true)) {
            $field['default'] = $definition->get('default');
        }
        if (($field['null'] ?? '') === 'false' && strcasecmp((string)($field['default'] ?? ''), 'null') === 0) {
            $field['default'] = null;
        }
        if ($definition->has('comment') && isset($field['comment'])) {
            $field['comment'] = $definition->get('comment');
        }
        if ($definition->has('primary')) {
            $field['index'] = 'pk';
        }
        if ($definition->has('auto_increment')) {
            $field['generated'] = 'native';
        } elseif (!in_array('auto_increment', $kept, true) && strcasecmp($field['generated'] ?? '', 'native') === 0) {
            $field['generated'] = null;
        }

        return array_filter($this->mergeParts($field, $definition, $kept), static function (?string $value): bool {
            return $value !== null;
        });
    }

    /**
     * @param array<string, string|null> $field
     * @param array<int, string>         $kept
     *
     * @return array<string, string|null>
     */
    private function mergeParts(array $field, SqlColumnDefinition $definition, array $kept): array
    {
        $before = ['attributes' => $field['attributes'] ?? null, 'extra' => $field['extra'] ?? null];
        $had = [];
        foreach (self::PARTS as $part => $pattern) {
            if (in_array($part, $kept, true)) {
                continue;
            }
            foreach (['attributes', 'extra'] as $name) {
                if (preg_match($pattern, (string)($field[$name] ?? ''))) {
                    $had[$part] = $name;
                    $field[$name] = trim((string)preg_replace('~\s{2,}~', ' ', (string)preg_replace($pattern, '', $field[$name])));
                }
            }
        }
        $add = [];
        if ($definition->get('unsigned')) {
            $add[] = ['attributes', $definition->get('unsigned')];
        }
        /* Кодировку xPDO в новой таблице ставит после NOT NULL, где SQL её не примет: новую не пишем. */
        if ($definition->has('charset') && isset($had['charset'])) {
            $add[] = [$had['charset'], $definition->get('charset')];
        }
        if ($definition->has('on update')) {
            $add[] = [$had['on update'] ?? 'extra', 'ON UPDATE ' . $definition->get('on update')];
        }
        foreach ($add as [$name, $value]) {
            $field[$name] = trim($value . ' ' . ($field[$name] ?? ''));
        }
        foreach ($before as $name => $value) {
            if (($field[$name] ?? null) === '' && $value !== '') {
                $field[$name] = null;
            }
        }

        return $field;
    }

    /**
     * Прежний phptype остаётся, пока подходит новому типу; иначе выводится из него.
     *
     * @param array<string, string|null> $field
     */
    private function phpType(array $field, SqlColumnDefinition $definition): string
    {
        $family = SqlColumnDefinition::family($definition->getType());
        $current = (string)($field['phptype'] ?? '');
        if ($current !== '') {
            $name = strtolower($current);
            $fits = self::FITS[self::PHP_ALIASES[$name] ?? $name] ?? ['string', 'binary'];
            if (in_array($family, $fits, true) || SqlColumnDefinition::family((string)($field['dbtype'] ?? '')) === $family) {
                return $current;
            }
        }
        if ($definition->isBoolean()) {
            return 'boolean';
        }
        if ($family === 'datetime') {
            return $definition->getType();
        }

        return ['tinyint' => 'integer', 'time' => 'string', 'year' => 'string'][$family] ?? $family;
    }
}
