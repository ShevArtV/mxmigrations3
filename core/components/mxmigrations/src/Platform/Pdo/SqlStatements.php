<?php

/**
 * Сколько запросов в строке: точка с запятой в значении, комментарии, конце строки и теле
 * хранимой программы запросы не разделяет.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SqlStatements
{
    /** Запросы, внутри которых `;` разделяет операторы одной программы. */
    private const PROGRAM = '~^(?:CREATE\b(?:(?!\b(?:TABLE|VIEW|INDEX|DATABASE|SCHEMA|USER|ROLE|SERVER|SEQUENCE)\b).)*?'
        . '\b(?:PROCEDURE|FUNCTION|TRIGGER|EVENT|PACKAGE)\b|ALTER\b[^;]*?\bEVENT\b'
        . '|BEGIN\s+NOT\s+ATOMIC\b|(?:IF|CASE|LOOP|WHILE|REPEAT|FOR)\b)~is';

    /** Конец оператора, который открывает не BEGIN. */
    private const BLOCK_END = '\bEND\s+(?:IF|LOOP|WHILE|REPEAT|FOR)\b';
    private const BODY_WORD = '\b(?:END(?:\s+CASE)?|BEGIN|CASE)\b';

    /** Имена и комментарии; содержимое `/*!…` сервер выполняет, поэтому убираются только его границы. */
    private const SKIPPED = '`[^`]*+(?:`|\z)|(?:\#|--(?=[\s\x00-\x1f]|\z))[^\n]*+|/\*M?!\d*|/\*.*?(?:\*/|\z)|\*/';
    private const VALUE = '\'(?:[^\'\\\\]++|\\\\(?:.|\z))*+(?:\'|\z)|"(?:[^"\\\\]++|\\\\(?:.|\z))*+(?:"|\z)';
    private const VALUE_WITHOUT_ESCAPES = '\'[^\']*+(?:\'|\z)|"[^"]*+(?:"|\z)';

    private const PARSER_LIMIT = '1000000000';

    /** @param bool $backslash экранирует ли `\` в строках (режим SQL без NO_BACKSLASH_ESCAPES) */
    public static function isMultiple(string $sql, bool $backslash = true): bool
    {
        $skipped = ($backslash ? self::VALUE : self::VALUE_WITHOUT_ESCAPES) . '|' . self::SKIPPED;
        /* Значение в несколько мегабайт не укладывается в обычный предел шагов разбора. */
        $limit = (string)ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', self::PARSER_LIMIT);
        /* Запрос не может начинаться со значения, поэтому вместо него достаточно пробела. */
        $code = ltrim((string)preg_replace('~' . $skipped . '~s', ' ', $sql), "; \t\r\n");
        ini_set('pcre.backtrack_limit', $limit);
        if (preg_match(self::PROGRAM, $code)) {
            $code = self::afterProgram($code);
        }

        return preg_match('~;\s*[^;\s]~', $code) === 1;
    }

    /** Что осталось после тела хранимой программы. */
    private static function afterProgram(string $code): string
    {
        $depth = 0;
        preg_match_all('~' . self::BLOCK_END . '(*SKIP)(*F)|' . self::BODY_WORD . '~i', $code, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [$word, $offset]) {
            $depth += stripos($word, 'END') === 0 ? -1 : 1;
            if ($depth === 0) {
                return substr($code, $offset + strlen($word));
            }
        }

        /* Тело без BEGIN: один оператор, который сам заканчивается на END IF и подобное. */
        return $words[0] ? '' : (string)preg_replace('~^.*' . self::BLOCK_END . '~is', '', $code);
    }
}
