<?php

/**
 * Проверяет, что раннер запущен от владельца кэша MODX.
 *
 * MODX при подъёме пишет в `core/cache`. Файлы, созданные от root или чужого пользователя,
 * сайт потом не может ни прочитать, ни заменить — и отвечает ошибкой 500.
 */

namespace MxMigrations\Cli;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class UserCheck
{
    /** @param int|null $uid пользователь процесса; null — определить */
    public static function assert(string $cacheDir, ?int $uid = null): void
    {
        if ($uid === null) {
            if (!function_exists('posix_geteuid')) {
                return;
            }
            $uid = posix_geteuid();
        }
        $owner = is_dir($cacheDir) ? @fileowner($cacheDir) : false;
        if ($owner === false || $owner === $uid) {
            return;
        }

        throw new UsageException(sprintf(
            'Раннер запущен от пользователя %s, а кэш MODX (%s) принадлежит %s: сайт не сможет работать с файлами, '
            . 'которые создаст раннер. Запустите команду через sudo -u %s либо добавьте --allow-any-user. '
            . 'Отключить проверку совсем — check_user => false в конфиге.',
            self::name($uid),
            $cacheDir,
            self::name($owner),
            self::name($owner)
        ));
    }

    private static function name(int $uid): string
    {
        $info = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;

        return $info ? $info['name'] : '#' . $uid;
    }
}
