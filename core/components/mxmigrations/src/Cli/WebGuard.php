<?php

/**
 * Запрет отдавать каталог миграций по HTTP.
 */

namespace MxMigrations\Cli;

/**
 * Миграции лежат внутри сайта, и каталог может оказаться доступен из браузера. На Apache
 * его закрывает `.htaccess`; для nginx правило — в документации, раздел «Безопасность».
 *
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class WebGuard
{
    private const RULES = <<<'TXT'
# Миграции запускаются только из консоли.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>

TXT;

    /** @return string|null путь созданного файла; null — он уже есть или каталог закрыт для записи */
    public static function protect(string $dir): ?string
    {
        $path = rtrim($dir, '/\\') . '/.htaccess';
        if (file_exists($path) || @file_put_contents($path, self::RULES) === false) {
            return null;
        }

        return $path;
    }
}
