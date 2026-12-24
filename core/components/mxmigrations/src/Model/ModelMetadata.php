<?php

/**
 * Какие классы описывает `metadata.<платформа>.php` собранной модели.
 *
 * По этому списку сборщик отличает свои файлы от положенных рядом руками: удалять можно
 * только то, что он сам когда-то создал. Файл читается токенами, без выполнения.
 */

namespace MxMigrations\Model;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class ModelMetadata
{
    /** @var array<string, true> имена классов без пространства имён, в нижнем регистре */
    private array $classes = [];

    public function __construct(string $modelPath)
    {
        foreach ((array)glob(rtrim($modelPath, '/\\') . '/metadata.*.php') as $path) {
            foreach (token_get_all((string)file_get_contents((string)$path)) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $parts = explode('\\', strtolower(trim($token[1], '\'"')));
                    if ($parts === ['class_map']) {
                        /* До списка классов стоят версия схемы и пространство имён. */
                        $this->classes = [];

                        continue;
                    }
                    $this->classes[(string)end($parts)] = true;
                }
            }
        }
    }

    public function isEmpty(): bool
    {
        return !$this->classes;
    }

    /** Файл описывает класс из списка: `order.class.php`, `order.map.inc.php`, `Order.php`. */
    public function owns(string $relative): bool
    {
        $name = strtolower(basename(str_replace('\\', '/', $relative)));

        return isset($this->classes[(string)preg_replace('~(?:\.class|\.map\.inc)?\.php$~', '', $name)]);
    }
}
