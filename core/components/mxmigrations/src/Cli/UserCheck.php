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
    /**
     * @param string   $core каталог core; владелец — у его cache, а пока кэша нет — у него самого
     * @param int|null $uid пользователь процесса; null — определить
     *
     * @return string|null предупреждение, если проверить нельзя
     */
    public static function assert(string $core, ?int $uid = null): ?string
    {
        if ($uid === null) {
            if (!function_exists('posix_geteuid')) {
                return 'Пользователь не проверен: в PHP нет расширения posix. Запускайте раннер от владельца core/cache;'
                    . ' убрать предупреждение — check_user => false в конфиге.';
            }
            $uid = posix_geteuid();
        }
        $dir = is_dir($core . '/cache') ? $core . '/cache' : $core;
        $owner = is_dir($dir) ? @fileowner($dir) : false;
        if ($owner === false || $owner === $uid) {
            return null;
        }

        throw new UsageException(sprintf(
            'Раннер запущен от пользователя %s, а каталог MODX (%s) принадлежит %s: сайт не сможет работать с файлами, '
            . 'которые создаст раннер. Запустите команду через sudo -u %s либо добавьте --allow-any-user. '
            . 'Отключить проверку совсем — check_user => false в конфиге.',
            self::name($uid),
            $dir,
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
