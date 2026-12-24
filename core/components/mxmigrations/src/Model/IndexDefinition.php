<?php

/**
 * Ключи рецепта `add-index`: колонки с длиной и уникальность. Разбор один на базу и модель.
 */

namespace MxMigrations\Model;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class IndexDefinition
{
    private const YES = [true, '1', 'true', 'yes'];
    private const NO = [false, '0', 'false', 'no'];

    /**
     * @param iterable<int, string> $columns `name` или `name(50)`
     *
     * @return array<string, int> колонка => длина префикса, 0 — вся колонка
     */
    public static function columns(iterable $columns): array
    {
        $result = [];
        foreach ($columns as $column) {
            $found = preg_match('~^(.*?)\s*\(\s*(\d+)\s*\)$~Ds', trim($column), $match);
            $result[$found ? $match[1] : trim($column)] = $found ? (int)$match[2] : 0;
        }

        return $result;
    }

    /** @param mixed $value */
    public static function isUnique($value): bool
    {
        if (in_array($value, self::YES, true)) {
            return true;
        }
        if (in_array($value, self::NO, true)) {
            return false;
        }

        throw new \InvalidArgumentException('Ключ --unique — без значения либо true или false.');
    }
}
