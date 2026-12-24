<?php

/**
 * Есть ли в начале файла проверка, которая не даёт выполнить его из браузера.
 *
 * Одного упоминания `PHP_SAPI` мало: в комментарии, строке или невызванной функции оно
 * ничего не защищает. Нужна инструкция верхнего уровня до подключения MODX:
 * `if (PHP_SAPI !== 'cli') { exit(1); }` или `PHP_SAPI === 'cli' || exit(1);`.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ConsoleGuard
{
    private const SAPI = '(?:php_sapi_name\(\)|php_sapi)';
    private const STOP = '~^\{?(?:exit|die|throw|return)\b~';

    /** @param array<int, array{0: int|null, 1: string}> $tokens без пробелов и комментариев */
    public static function isPresent(array $tokens): bool
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i = self::end($tokens, $i)) {
            [$id] = $tokens[$i];
            if ($id === T_IF) {
                $close = self::closing($tokens, $i + 1);
                if (self::rejectsWeb(self::text($tokens, $i + 2, $close)) && self::stops($tokens, $close + 1)) {
                    return true;
                }
            }
            $statement = self::text($tokens, $i, min(self::end($tokens, $i), $i + 20));
            if (preg_match('~^(?:\(?' . self::SAPI . "={2,3}'cli'\)?(?:\|\||or)|\(?" . self::SAPI
                . "!={1,2}'cli'\)?(?:&&|and))(?:exit|die)\b~", $statement)) {
                return true;
            }
            /* Дальше уже выполняется чужой код: проверка после него опоздала. */
            if (in_array($id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)
                || strpos($statement, "define('modx_api_mode'") === 0) {
                return false;
            }
        }

        return false;
    }

    /** Условие истинно в браузере: каждая часть, соединённая через «и», проверяет только PHP_SAPI. */
    private static function rejectsWeb(string $condition): bool
    {
        foreach (preg_split('~&&|\band\b~', $condition) ?: [] as $part) {
            if (!preg_match('~' . self::SAPI . "!={1,2}'|'!={1,2}" . self::SAPI . '|!\(?' . self::SAPI
                . "={2,3}'|!\(?'cli'={2,3}" . self::SAPI . '|!in_array\(' . self::SAPI . '~', $part)) {
                return false;
            }
        }

        return strpos($condition, "'cli'") !== false;
    }

    /**
     * Тело условия прерывает файл: на своём верхнем уровне, а не во вложенном условии.
     *
     * @param array<int, array{0: int|null, 1: string}> $tokens
     */
    private static function stops(array $tokens, int $start): bool
    {
        if (($tokens[$start][1] ?? '') !== '{') {
            return (bool)preg_match(self::STOP, self::text($tokens, $start, $start + 1));
        }
        $end = self::closing($tokens, $start);
        for ($i = $start + 1; $i < $end; $i = self::end($tokens, $i)) {
            if (preg_match(self::STOP, self::text($tokens, $i, $i + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Номер токена после инструкции, которая начинается с $start.
     *
     * @param array<int, array{0: int|null, 1: string}> $tokens
     */
    private static function end(array $tokens, int $start): int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $text = $tokens[$i][1];
            if ($text === ';' || $tokens[$i][0] === T_CLOSE_TAG) {
                return $i + 1;
            }
            if ($text === '(' || $text === '[' || self::isBrace($tokens[$i])) {
                $i = self::closing($tokens, $i);
                if ($text === '{') {
                    return $i + 1;
                }
            }
        }

        return $count;
    }

    /**
     * Номер парной закрывающей скобки.
     *
     * @param array<int, array{0: int|null, 1: string}> $tokens
     */
    private static function closing(array $tokens, int $open): int
    {
        $count = count($tokens);
        for ($i = $open, $depth = 0; $i < $count; $i++) {
            $plain = $tokens[$i][0] === null;
            if (self::isBrace($tokens[$i]) || ($plain && in_array($tokens[$i][1], ['(', '['], true))) {
                $depth++;
            } elseif ($plain && in_array($tokens[$i][1], [')', ']', '}'], true) && --$depth === 0) {
                return $i;
            }
        }

        return $count;
    }

    /** @param array{0: int|null, 1: string} $token */
    private static function isBrace(array $token): bool
    {
        return ($token[0] === null && $token[1] === '{')
            || in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
    }

    /** @param array<int, array{0: int|null, 1: string}> $tokens */
    private static function text(array $tokens, int $from, int $to): string
    {
        $text = '';
        for ($i = $from; $i < $to && isset($tokens[$i]); $i++) {
            $part = strtolower($tokens[$i][1]);
            $text .= $tokens[$i][0] === T_CONSTANT_ENCAPSED_STRING
                ? "'" . trim($part, '\'"') . "'"
                : ltrim($part, '\\');
        }

        return $text;
    }
}
