<?php

/**
 * Разбор кода миграции по токенам PHP, без выполнения.
 *
 * Слова в комментариях и строках на определение вида миграции не влияют. Смотрим только
 * на верхний уровень файла — вне тел функций и классов:
 *  - `return <выражение>;` — миграция возвращает функцию, её вызывает раннер;
 *  - `define('MODX_API_MODE', …)` или `const MODX_API_MODE` — миграция сама поднимает MODX
 *    и выполняется отдельным процессом.
 * Оба признака сразу или ни одного — файл отклоняется до начала прогона.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class MigrationInspector
{
    public const KIND_CALLABLE = 'callable';
    public const KIND_LEGACY = 'legacy';
    public const KIND_UNKNOWN = 'unknown';

    /**
     * @return array{kind: string, webGuard: bool, problem: string|null}
     */
    public function inspect(string $code): array
    {
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            return $this->result(self::KIND_UNKNOWN, false, sprintf(
                'синтаксическая ошибка в строке %d (%s)',
                $e->getLine(),
                $e->getMessage()
            ));
        }

        $tokens = $this->significant($tokens);
        [$returns, $bootstraps, $guard] = $this->walk($tokens);

        if ($returns && $bootstraps) {
            return $this->result(self::KIND_UNKNOWN, $guard, 'файл и возвращает значение, и сам поднимает MODX '
                . '(MODX_API_MODE) — оставьте что-то одно');
        }
        if ($bootstraps) {
            return $this->result(self::KIND_LEGACY, $guard, null);
        }
        if ($returns) {
            return $this->result(self::KIND_CALLABLE, $guard, null);
        }

        return $this->result(
            self::KIND_UNKNOWN,
            $guard,
            'файл не возвращает функцию — нужен вид `return function ($modx): void {...};`'
        );
    }

    /** @return array{kind: string, webGuard: bool, problem: string|null} */
    private function result(string $kind, bool $guard, ?string $problem): array
    {
        return ['kind' => $kind, 'webGuard' => $guard, 'problem' => $problem];
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return array<int, array{0: int|null, 1: string}> без пробелов и комментариев
     */
    private function significant(array $tokens): array
    {
        $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG];
        $result = [];
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                $result[] = [null, $token];
            } elseif (!in_array($token[0], $skip, true)) {
                $result[] = [$token[0], $token[1]];
            }
        }

        return $result;
    }

    /**
     * @param array<int, array{0: int|null, 1: string}> $tokens
     *
     * @return array{0: bool, 1: bool, 2: bool} возвращает значение, поднимает MODX, проверяет PHP_SAPI
     */
    private function walk(array $tokens): array
    {
        $returns = $bootstraps = $guard = false;
        /* Стек открытых скобок: true — тело функции или класса. */
        $braces = [];
        $nested = 0;
        $bodyExpected = false;

        foreach ($tokens as $i => [$id, $text]) {
            if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $isBody = $bodyExpected && $text === '{' && $id === null;
                $braces[] = $isBody;
                $nested += $isBody ? 1 : 0;
                $bodyExpected = $isBody ? false : $bodyExpected;
                continue;
            }
            if ($text === '}' && $id === null) {
                $nested -= array_pop($braces) ? 1 : 0;
                continue;
            }
            if ($text === ';') {
                $bodyExpected = false;
                continue;
            }

            $previous = $tokens[$i - 1] ?? [null, ''];
            $next = $tokens[$i + 1] ?? [null, ''];
            if ($id === T_FUNCTION || (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT], true) && $previous[0] !== T_DOUBLE_COLON)) {
                $bodyExpected = true;
                continue;
            }

            $name = strtolower(ltrim($text, '\\'));
            if (($name === 'php_sapi' || $name === 'php_sapi_name') && !$this->isMember($previous) && $id !== T_CONSTANT_ENCAPSED_STRING) {
                $guard = true;
            }
            if ($nested > 0) {
                continue;
            }
            if ($id === T_RETURN && $next[1] !== ';' && $next[0] !== T_CLOSE_TAG) {
                $returns = true;
            }
            if ($name === 'define' && $id !== T_CONSTANT_ENCAPSED_STRING && $next[1] === '(' && !$this->isMember($previous)) {
                $argument = $tokens[$i + 2] ?? [null, ''];
                $bootstraps = $bootstraps || trim($argument[1], '\'"') === 'MODX_API_MODE';
            }
            if ($id === T_CONST && $next[1] === 'MODX_API_MODE') {
                $bootstraps = true;
            }
        }

        return [$returns, $bootstraps, $guard];
    }

    /** @param array{0: int|null, 1: string} $previous */
    private function isMember(array $previous): bool
    {
        return in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
    }
}
