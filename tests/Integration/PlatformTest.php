<?php

namespace MxMigrations\Tests\Integration;

/** Что раннер получает от MODX 3: класс ядра, имя и кодировку журнала, имя блокировки. */
final class PlatformTest extends CliTestCase
{
    public function testMigrationReceivesNamespacedModxAndJournalIsUtf8mb4(): void
    {
        $this->file('20260101_1000__class.php', "<?php\nreturn function (\\MODX\\Revolution\\modX \$modx): void {\n"
            . "    echo 'класс ', get_class(\$modx);\n};\n");

        $this->assertCode(0, $this->mx('up'));

        self::assertStringContainsString('класс MODX\Revolution\modX', $this->output('20260101_1000__class.php'));
        $create = $this->pdo->query('SHOW CREATE TABLE ' . $this->journal())->fetchColumn(1);
        self::assertStringContainsString('CHARSET=utf8mb4', $create);
    }

    public function testLockIsScopedByDatabase(): void
    {
        $this->migration('20260101_1000__a.php', $this->mark('a'));
        $database = $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        self::assertSame('1', (string)$this->pdo->query("SELECT GET_LOCK('mxmtest_migrations', 0)")->fetchColumn());
        $this->assertCode(0, $this->mx('up'));

        $this->migration('20260101_1100__b.php', $this->mark('b'));
        $lock = $this->pdo->quote($database . ':mxmtest_migrations');
        self::assertSame('1', (string)$this->pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn());
        $blocked = $this->mx('up');
        $this->pdo->query('SELECT RELEASE_ALL_LOCKS()')->fetchColumn();
        $this->assertCode(1, $blocked);
        self::assertSame(['a'], $this->marks());
    }
}
