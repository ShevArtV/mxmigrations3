<?php

/**
 * Опечатка в имени ключа конфига молча оставила бы значение по умолчанию — о ней предупреждаем.
 */

namespace MxMigrations\Config;

use MxMigrations\Core\RunPolicy;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ConfigKeys
{
    private const PROJECT = [
        'id', 'modx_root', 'migrations_path', 'models', 'order', 'label_timezone', 'autoload', 'recipe_providers',
    ];
    private const MODEL = ['schema_path', 'model_path', 'overlay'];

    /**
     * @param array<string|int, mixed> $data
     *
     * @return array<int, string>
     */
    public static function warnings(array $data): array
    {
        $warnings = self::unknown($data, array_merge(self::PROJECT, RunPolicy::keys()), '');
        foreach (is_array($data['models'] ?? null) ? $data['models'] : [] as $name => $model) {
            $warnings = array_merge($warnings, self::unknown((array)$model, self::MODEL, 'models.' . $name . '.'));
        }

        return $warnings;
    }

    /**
     * @param array<string|int, mixed> $data
     * @param array<int, string>       $known
     *
     * @return array<int, string>
     */
    private static function unknown(array $data, array $known, string $path): array
    {
        $warnings = [];
        foreach (array_diff(array_map('strval', array_keys($data)), $known) as $key) {
            $warnings[] = 'Неизвестный ключ конфига ' . $path . $key . ' не действует'
                . (($near = self::nearest($key, $known)) !== null ? ', похоже на ' . $near : '') . '.';
        }

        return $warnings;
    }

    /** @param array<int, string> $known */
    private static function nearest(string $key, array $known): ?string
    {
        $best = null;
        $limit = max(2, intdiv(strlen($key), 3));
        foreach ($known as $name) {
            $distance = levenshtein(str_replace('-', '_', strtolower($key)), $name);
            if ($distance <= $limit) {
                $limit = $distance - 1;
                $best = $name;
            }
        }

        return $best;
    }
}
