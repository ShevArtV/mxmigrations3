<?php

/**
 * Метки раннера в комментариях миграции: `@depends` и `@renamed-from`.
 *
 * Имена в `@depends` — через запятую или пробел, пояснение после имён допустимо:
 * `// @depends 20260101_1000__a, 20260101_1100__b — нужны обе колонки`.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class MigrationAnnotations
{
    public const DEPENDS = 'depends';
    public const RENAMED_FROM = 'renamed-from';

    private const COMMENT = '^(?:[ \t]*<\?php)?[ \t]*(?://+|\#|/\*+|\*)[ \t]*@';
    private const NAME = '~^[A-Za-z0-9_.\-]*[A-Za-z0-9_]$~';
    private const LABELLED = '~^\d{8}_\d{4}__~';

    /**
     * @return array<int, string> имена с расширением `.php`, без повторов
     */
    public static function names(string $contents, string $tag): array
    {
        $found = [];
        foreach (self::lines($contents, preg_quote($tag, '~')) as $value) {
            foreach (self::parse($value) as $name) {
                $found[$name] = $name;
            }
        }

        return array_values($found);
    }

    /**
     * Ошибки и предупреждения разметки.
     *
     * @return array{errors: array<int, string>, warnings: array<int, string>}
     */
    public static function check(string $contents): array
    {
        $errors = [];
        $warnings = [];

        foreach ([self::DEPENDS, self::RENAMED_FROM] as $tag) {
            foreach (self::lines($contents, preg_quote($tag, '~')) as $value) {
                if (!self::parse($value)) {
                    $warnings[] = 'метка @' . $tag . ' без имени миграции не действует: «' . trim($value) . '»';
                }
            }
        }

        /* Опечатка в метке молча снимает зависимость. Чужие phpdoc-теги не трогаем: ошибкой
           считается только похожее слово, за которым стоит имя миграции. */
        $pattern = '~' . self::COMMENT . '((?:depend|require|rename)[a-z_\-]*)[ \t:]+(\d{8}_\d{4}__[^\s,]*)~mi';
        if (preg_match_all($pattern, $contents, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if ($match[1] !== self::DEPENDS && $match[1] !== self::RENAMED_FROM) {
                    $errors[] = 'неизвестная метка @' . $match[1] . ' ' . $match[2]
                        . ' — раннер понимает @depends и @renamed-from';
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** @return array<int, string> */
    private static function lines(string $contents, string $tag): array
    {
        preg_match_all('~' . self::COMMENT . $tag . '(?![a-z0-9_\-])[ \t:]*([^\n]*)~m', $contents, $matches);

        return $matches[1];
    }

    /**
     * Первое слово — имя в любом виде; следующие после пробела — только с меткой времени,
     * чтобы пояснение не стало зависимостью. После запятой — снова любое имя.
     *
     * @return array<int, string>
     */
    private static function parse(string $value): array
    {
        $names = [];
        foreach (explode(',', str_replace('*/', ' ', $value)) as $part) {
            $words = preg_split('~\s+~', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($words as $index => $word) {
                $accepted = preg_match(self::NAME, $word)
                    && (preg_match(self::LABELLED, $word) || ($index === 0 && ($names === [] || count($words) === 1)));
                if (!$accepted) {
                    if ($index === 0) {
                        break 2;
                    }
                    break;
                }
                $names[] = substr($word, -4) === '.php' ? $word : $word . '.php';
            }
        }

        return $names;
    }
}
