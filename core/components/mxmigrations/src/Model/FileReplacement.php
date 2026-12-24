<?php

/**
 * Замена набора файлов целиком: либо новый набор на месте, либо прежний остался нетронутым.
 */

namespace MxMigrations\Model;

/**
 * Новые файлы пишутся рядом и встают на место переименованием, прежние держатся копиями
 * до конца. Через символьные ссылки не пишет: ссылка увела бы запись за пределы модели.
 *
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class FileReplacement
{
    private string $root;
    private string $suffix;
    /** @var array<string, string> куда => откуда */
    private array $writes = [];
    /** @var array<int, string> */
    private array $removals = [];

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/\\');
        $this->suffix = '.mxm-' . bin2hex(random_bytes(4));
    }

    public function write(string $relative, string $source): void
    {
        $this->writes[$this->target($relative)] = $source;
    }

    public function remove(string $relative): void
    {
        $this->removals[] = $this->target($relative);
    }

    public function commit(): void
    {
        $staged = [];
        $backups = [];
        $created = [];
        try {
            foreach ($this->writes as $target => $source) {
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \RuntimeException('Не удалось создать каталог: ' . $dir);
                }
                $staged[$target] = $target . $this->suffix . '.new';
                $this->copy($source, $staged[$target]);
                if (is_file($target)) {
                    @chmod($staged[$target], fileperms($target) & 0777);
                }
            }
            foreach (array_merge(array_keys($this->writes), $this->removals) as $target) {
                if (is_file($target)) {
                    $backups[$target] = $target . $this->suffix . '.old';
                    $this->copy($target, $backups[$target]);
                    @chmod($backups[$target], fileperms($target) & 0777);
                }
            }
            foreach ($staged as $target => $path) {
                if (!isset($backups[$target])) {
                    $created[] = $target;
                }
                if (!@rename($path, $target)) {
                    throw new \RuntimeException('Не удалось записать файл модели: ' . $target);
                }
            }
            foreach ($this->removals as $target) {
                if (!@unlink($target)) {
                    throw new \RuntimeException('Не удалось удалить старый файл модели: ' . $target);
                }
            }
        } catch (\Throwable $e) {
            foreach ($backups as $target => $path) {
                if (is_file($path) && @rename($path, $target)) {
                    unset($backups[$target]);
                }
            }
            $this->drop(array_merge($created, array_values($staged)));

            throw new \RuntimeException($e->getMessage() . ' Прежняя модель возвращена на место.', 0, $e);
        }
        $this->drop(array_values($backups));
    }

    /** Путь внутри каталога модели; ссылка по дороге — отказ до любой записи. */
    private function target(string $relative): string
    {
        $path = $this->root;
        foreach (explode('/', str_replace('\\', '/', $relative)) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new \RuntimeException(
                    'Файл модели — символьная ссылка, запись отменена: ' . $path . '. Замените ссылку обычным файлом.'
                );
            }
        }

        return $path;
    }

    private function copy(string $from, string $to): void
    {
        $contents = @file_get_contents($from);
        if ($contents === false || @file_put_contents($to, $contents) !== strlen($contents)) {
            throw new \RuntimeException('Не удалось записать файл: ' . $to . '.');
        }
    }

    /** @param array<int, string> $paths */
    private function drop(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
