<?php

namespace MxMigrations\Tests\Unit\Platform;

use MxMigrations\Platform\Pdo\SqlTrace;
use PHPUnit\Framework\TestCase;

final class SqlTraceTest extends TestCase
{
    private const XPDO = '/site/core/xpdo/xpdo.class.php';

    /** Проект может лежать в каталоге `xpdo`: код миграции важнее совпадения пути. */
    public function testOwnDirectoryInsideXpdoLikePath(): void
    {
        $dir = sys_get_temp_dir() . '/mxm-' . bin2hex(random_bytes(4)) . '/xpdo/migrations';
        mkdir($dir, 0775, true);
        $file = $dir . '/a.php';
        touch($file);
        try {
            $trace = new SqlTrace([
                ['file' => self::XPDO, 'line' => 1, 'function' => 'exec'],
                ['file' => $file, 'line' => 7, 'function' => 'exec'],
                ['file' => __FILE__, 'line' => 9, 'function' => 'run'],
            ], [(string)realpath($dir)]);
            self::assertSame([$file, 7], $trace->origin());
            self::assertTrue($trace->isOwn($file));
            self::assertFalse($trace->isOwn(__FILE__));
        } finally {
            unlink($file);
            rmdir($dir);
            rmdir(dirname($dir));
            rmdir(dirname($dir, 2));
        }
    }

    /** `auto_create_tables`: запрос к отсутствующей таблице — способ xPDO узнать, что её пора создать. */
    public function testTableProbe(): void
    {
        $load = [['file' => self::XPDO, 'function' => '_loadRows'], ['file' => __FILE__, 'function' => 'getObject']];
        self::assertTrue((new SqlTrace($load, []))->isTableProbe(true));
        self::assertFalse((new SqlTrace($load, []))->isTableProbe(false));

        $create = [['file' => self::XPDO, 'function' => 'query'], ['file' => __FILE__, 'function' => 'createObjectContainer']];
        self::assertTrue((new SqlTrace($create, []))->isTableProbe(false));

        $outside = [['file' => __FILE__, 'function' => 'query'], ['file' => self::XPDO, 'function' => 'save']];
        self::assertFalse((new SqlTrace($outside, []))->isTableProbe(true));
    }
}
