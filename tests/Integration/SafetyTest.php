<?php

namespace MxMigrations\Tests\Integration;

/**
 * Раннер не оставляет следов миграции в соединении, не висит на журнале и понятно говорит об ошибках настройки.
 */
class SafetyTest extends CliTestCase
{
    public function testConnectionSettingsAndTableLocksAreRestored(): void
    {
        $state = '$s = $modx->query("SELECT CONCAT_WS(\'|\', @@character_set_client, @@character_set_results,'
            . ' @@character_set_connection, @@collation_connection, @@time_zone)"); echo $s->fetchColumn(); $s->closeCursor();';
        $this->migration('20260101_0001__a.php', $state);
        $this->migration('20260101_0002__b.php', '$modx->exec("SET NAMES latin1"); $modx->exec("SET time_zone = \'+05:00\'");'
            . ' $modx->exec("LOCK TABLES ' . $this->prefix . 'site_content READ");');
        $this->migration('20260101_0003__c.php', $state . ' $modx->exec("UPDATE ' . $this->prefix . 'site_content SET id = id");');

        $this->assertCode(0, $this->mx('up'));
        self::assertNotSame('', $this->output('20260101_0001__a.php'));
        self::assertSame($this->output('20260101_0001__a.php'), $this->output('20260101_0003__c.php'));
    }

    /** @return array<string, array{0: string}> */
    public function endings(): array
    {
        return ['обычное' => [''], 'exit' => ['exit(0);'], 'фатальная ошибка' => ['str_repeat("x", PHP_INT_MAX >> 1);']];
    }

    /** @dataProvider endings */
    public function testJournalIsWrittenWhenMigrationLockedIt(string $ending): void
    {
        $this->migration('20260101_0001__a.php', '$modx->exec("LOCK TABLES ' . $this->journal() . ' WRITE");' . $ending);

        $started = microtime(true);
        $result = $this->mx('up');
        /* После фатальной ошибки PHP 7.4 завершает процесс с кодом 255, PHP 8 — с нашим кодом 1. */
        $fatal = strpos($ending, 'str_repeat') === 0 && PHP_VERSION_ID < 80000;
        $this->assertCode($ending === '' ? 0 : ($fatal ? 255 : 1), $result);
        self::assertLessThan(10, microtime(true) - $started);
        self::assertSame($ending === '' ? 'applied' : 'failed', $this->statuses()['20260101_0001__a.php']);
    }

    public function testLostOutputIsReported(): void
    {
        $this->migration('20260101_0001__a.php', 'echo 1; ob_end_clean(); echo 2;');
        $this->migration('20260101_0002__b.php', 'ob_start(); echo 3; ob_end_flush();');

        $this->assertCode(0, $this->mx('up'));
        self::assertStringContainsString('[WARN] Миграция закрыла буфер вывода', $this->output('20260101_0001__a.php'));
        self::assertSame('3', $this->output('20260101_0002__b.php'));
    }

    public function testMissingFilesAreReportedByUp(): void
    {
        $path = $this->migration('20260101_0001__a.php', '');
        $this->migration('20260101_0002__b.php', 'echo 1;');
        $this->assertCode(0, $this->mx('up'));
        unlink($path);

        foreach ([['up'], ['up', '--dry-run']] as $command) {
            $result = $this->mx(...$command);
            $this->assertCode(0, $result);
            self::assertMatchesRegularExpression('~\[WARN\].*файлов которых нет: 20260101_0001__a\.php~u', $result[1]);
        }
    }

    public function testConfigMistakesAreReportedBeforeDatabase(): void
    {
        $this->migration('20260101_0001__a.php', $this->mark('a'));

        $this->config['sql_error'] = 'all';
        $result = $this->mx('up', '--dry-run');
        $this->assertCode(0, $result);
        self::assertStringContainsString('[WARN] Неизвестный ключ конфига sql_error', $result[2]);
        self::assertStringNotContainsString('sql_error', $result[1]);

        $this->config['id'] = str_repeat('a', 64);
        $result = $this->mx('up');
        $this->assertCode(2, $result);
        self::assertStringContainsString('id в конфиге слишком длинный', $result[2]);

        $this->config['id'] = self::ID;
        $this->config['modx_root'] = '/нет-такого';
        $result = $this->mx('up');
        $this->assertCode(2, $result);
        self::assertStringContainsString('modx_root', $result[2]);
        self::assertSame([], $this->marks());
    }

    public function testAnotherUserIsRefusedByNewAndModelBuild(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('Нужно расширение posix.');
        }
        /* Чужой владелец без root: корень файловой системы принадлежит root. */
        $root = $this->dir . '/site';
        mkdir($root);
        file_put_contents($root . '/config.core.php', "<?php define('MODX_CORE_PATH', '/usr/');");
        $this->config['modx_root'] = $root;

        $result = $this->mx('new', 'demo', '--apply');
        $this->assertCode(2, $result);
        self::assertStringContainsString('--allow-any-user', $result[2]);
        self::assertSame([], glob($this->dir . '/migrations/*.php'));

        $this->assertCode(0, $this->mx('new', 'demo'));
        $this->assertCode(0, $this->mx('new', 'demo', '--apply', '--allow-any-user'));
    }
}
