<?php

/**
 * Имя таблицы журнала с префиксом сайта: MySQL не принимает имя длиннее 64 символов.
 */

namespace MxMigrations\Config;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class JournalName
{
    public const MAX_LENGTH = 64;
    public const SUFFIX = '_migrations';

    /** @param string $core каталог core; префикс читается из текста конфига MODX, без подключения */
    public static function assertFits(string $id, string $core, string $configKey = 'config'): void
    {
        $file = $core . '/config/' . $configKey . '.inc.php';
        $code = is_file($file) && is_readable($file) ? (string)file_get_contents($file) : '';
        $prefix = preg_match('~\$table_prefix\s*=\s*([\'"])(\w*)\1~', $code, $match) ? $match[2] : '';
        $available = self::MAX_LENGTH - strlen(self::SUFFIX) - strlen($prefix);
        if (strlen($id) > $available) {
            throw new \InvalidArgumentException(sprintf(
                'id в конфиге слишком длинный: %d симв. при пределе %d. Имя таблицы журнала — «%s%s%s», '
                . 'а MySQL допускает %d символа.',
                strlen($id),
                $available,
                $prefix,
                $id,
                self::SUFFIX,
                self::MAX_LENGTH
            ));
        }
    }
}
