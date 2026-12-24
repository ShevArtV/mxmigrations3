<?php

/**
 * Приводит вывод миграции к виду, который примет журнал: правильный UTF-8 и ограниченная длина.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class OutputText
{
    public const MAX_LENGTH = 65535;

    /** Сколько символов начала сохранять при обрезке; остальное — конец, где стоит ошибка. */
    private const HEAD_LENGTH = 8192;

    public static function utf8(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        $clean = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        mb_substitute_character($previous);

        return (string)$clean;
    }

    public static function shorten(string $text, int $limit = self::MAX_LENGTH): string
    {
        $length = mb_strlen($text, 'UTF-8');
        if ($length <= $limit) {
            return $text;
        }
        $marker = PHP_EOL . '[… вырезано из середины …]' . PHP_EOL;
        $head = min(self::HEAD_LENGTH, intdiv($limit, 4));
        $tail = $limit - $head - mb_strlen($marker, 'UTF-8');

        return mb_substr($text, 0, $head, 'UTF-8') . $marker . mb_substr($text, -$tail, null, 'UTF-8');
    }
}
