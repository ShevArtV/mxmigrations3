<?php

namespace MxMigrations\Tests\Unit\Model;

use MxMigrations\Model\FileReplacement;
use PHPUnit\Framework\TestCase;

final class FileReplacementTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mxm-replace-' . uniqid();
        mkdir($this->root . '/mysql', 0775, true);
        file_put_contents($this->root . '/mysql/a.php', 'a');
        file_put_contents($this->root . '/mysql/b.php', 'b');
        file_put_contents($this->root . '/new', 'new');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testSetIsReplacedWithoutLeftovers(): void
    {
        $files = new FileReplacement($this->root);
        $files->write('mysql/a.php', $this->root . '/new');
        $files->write('mysql/deep/c.php', $this->root . '/new');
        $files->remove('mysql/b.php');
        $files->commit();

        self::assertSame(['a.php' => 'new', 'deep/c.php' => 'new'], $this->contents());
    }

    public function testFailureLeavesOldSet(): void
    {
        $files = new FileReplacement($this->root);
        $files->remove('mysql/b.php');
        $files->write('mysql/a.php', $this->root . '/new');
        $files->write('mysql/c.php', $this->root . '/absent');
        try {
            @$files->commit();
            self::fail('Ошибка записи не замечена.');
        } catch (\RuntimeException $e) {
            self::assertSame(['a.php' => 'a', 'b.php' => 'b'], $this->contents());
        }
    }

    /** @return array<string, string> */
    private function contents(): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root . '/mysql', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $found[substr($file->getPathname(), strlen($this->root . '/mysql/'))] = file_get_contents($file->getPathname());
        }
        ksort($found);

        return $found;
    }
}
