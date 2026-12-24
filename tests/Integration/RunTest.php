<?php

namespace MxMigrations\Tests\Integration;

/** Чем бы ни кончилась миграция, код возврата и журнал говорят правду. */
class RunTest extends CliTestCase
{
    /**
     * @dataProvider aborts
     */
    public function testAbortedMigrationFailsTheRun(string $body): void
    {
        $this->migration('20260101_1000__a.php', $body);
        $this->migration('20260101_1100__b.php', $this->mark('b'));

        $result = $this->mx('up');

        /* После фатальной ошибки PHP сам завершает процесс с кодом 255. */
        $this->assertCode($result[0] === 255 ? 255 : 1, $result);
        self::assertSame(['20260101_1000__a.php' => 'failed'], $this->statuses());
        self::assertSame([], $this->marks());
        self::assertStringContainsString('20260101_1000__a.php', $result[1] . $result[2]);
    }

    /** @return array<string, array{0: string}> */
    public function aborts(): array
    {
        return [
            'exit' => ['echo "до"; exit;'],
            'exit(0)' => ['exit(0);'],
            'die с текстом' => ['die("стоп");'],
            'фатальная ошибка' => ['ini_set("memory_limit", "64M"); $a = []; while (true) { $a[] = str_repeat("x", 1000000); }'],
            'исключение' => ['throw new RuntimeException("нет");'],
            'вернула false' => ['return false;'],
            'ошибка SQL' => ['$modx->exec("UPDATE no_such_table SET a = 1");'],
            'ошибка SQL в query' => ['$modx->query("SELECT nope FROM no_such_table");'],
            'незакрытая транзакция' => ['$modx->beginTransaction();'],
        ];
    }

    public function testOpenTransactionIsRolledBack(): void
    {
        $this->pdo->exec('CREATE TABLE `' . $this->prefix . 'mxmt_a` (id INT) ENGINE=InnoDB');
        $this->migration('20260101_1000__a.php', '$modx->beginTransaction(); $modx->exec("INSERT INTO '
            . $this->prefix . 'mxmt_a VALUES (1)");');

        $this->assertCode(1, $this->mx('up'));

        self::assertSame('0', (string)$this->pdo->query('SELECT COUNT(*) FROM `' . $this->prefix . 'mxmt_a`')->fetchColumn());
        self::assertSame(['20260101_1000__a.php' => 'failed'], $this->statuses());
    }

    public function testSqlErrorsCanBeSilencedInPlaceOrByConfig(): void
    {
        $this->migration('20260101_1000__a.php', '@$modx->exec("UPDATE no_such_table SET a = 1");');
        $this->assertCode(0, $this->mx('up'));

        $this->config['sql_errors'] = 'off';
        $this->migration('20260101_1100__b.php', '$modx->exec("UPDATE no_such_table SET a = 1");');
        $this->assertCode(0, $this->mx('up'));
    }

    /** Образец определяется по коду, а не по упоминанию в комментарии или строке. */
    public function testMentionOfApiModeDoesNotMakeMigrationLegacy(): void
    {
        $this->migration('20260101_1000__a.php', '/* раньше тут был define(\'MODX_API_MODE\', true) */' . $this->mark('a'));

        $this->assertCode(0, $this->mx('up'));

        self::assertSame(['a'], $this->marks());
    }

    public function testAmbiguousFileIsRefusedBeforeRun(): void
    {
        $this->migration('20260101_1000__a.php', $this->mark('a'));
        $this->migration('20260101_1100__b.php', $this->mark('b'), "define('MODX_API_MODE', true);");

        $this->assertCode(2, $this->mx('up'));

        self::assertSame([], $this->marks());
    }

    public function testLegacyMigrationRunsAndItsFailureIsSeen(): void
    {
        $this->legacy('20260101_1000__a.php', $this->mark('a') . ' echo "готово";');
        $this->legacy('20260101_1100__b.php', $this->mark('b') . ' exit(3);');

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertStringContainsString('готово', $result[1]);
        self::assertSame(['a', 'b'], $this->marks());
        self::assertSame(['applied', 'failed'], array_values($this->statuses()));
    }

    public function testLegacyMigrationWithoutConsoleCheckIsRefused(): void
    {
        $this->legacy('20260101_1000__a.php', $this->mark('a'), '');
        $this->assertCode(2, $this->mx('up'));
        self::assertSame([], $this->marks());

        $this->config['legacy_web_guard'] = 'ignore';
        $this->assertCode(0, $this->mx('up'));
        self::assertSame(['a'], $this->marks());
    }

    public function testLegacyMigrationWithLargeErrorStreamFinishes(): void
    {
        $this->legacy('20260101_1000__a.php', 'fwrite(STDERR, str_repeat("x", 300000)); echo "конец";');
        $this->config['legacy_timeout'] = 60;

        $result = $this->mx('up');

        $this->assertCode(0, $result);
        self::assertStringContainsString('конец', $result[1]);
    }

    public function testLegacyMigrationIsStoppedByTimeout(): void
    {
        $this->legacy('20260101_1000__a.php', 'sleep(25);');
        $this->config['legacy_timeout'] = 2;
        $started = time();

        $this->assertCode(1, $this->mx('up'));

        self::assertLessThan(20, time() - $started);
        self::assertSame(['20260101_1000__a.php' => 'failed'], $this->statuses());
    }

    /** Обрыв соединения сайта блокировку не снимает и записать журнал не мешает. */
    public function testLockAndJournalSurviveLossOfSiteConnection(): void
    {
        $this->migration('20260101_1000__a.php', '$modx->exec("SET SESSION wait_timeout = 1"); sleep(3);'
            . ' exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg($_SERVER["argv"][0]) . " up --config="'
            . ' . escapeshellarg(' . var_export($this->dir . '/config.php', true) . ') . " 2>&1", $out);'
            . ' file_put_contents(' . var_export($this->dir . '/marks', true) . ', implode(" ", $out));');
        $this->migration('20260101_1100__b.php', $this->mark('b'));

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertStringContainsString('уже выполняет другой процесс', implode($this->marks()));
        self::assertSame(['20260101_1000__a.php' => 'failed'], $this->statuses());
        self::assertStringContainsString('потеряно соединение', $this->output('20260101_1000__a.php'));
    }

    public function testRunStopsWhenLockConnectionIsLost(): void
    {
        $mine = (int)$this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $this->migration('20260101_1000__a.php', '$own = $modx->query("SELECT CONNECTION_ID()")->fetchColumn();'
            . ' foreach ($modx->query("SELECT ID FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID NOT IN ($own, ' . $mine . ')")'
            . '->fetchAll(PDO::FETCH_COLUMN) as $id) { @$modx->exec("KILL $id"); }');
        $this->migration('20260101_1100__b.php', $this->mark('b'));

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertSame([], $this->marks(), 'после потери блокировки ничего не запускается');
    }

    /** Сеанс базы для каждой миграции одинаков, что бы ни сделала предыдущая. */
    public function testSessionSettingsDoNotLeakIntoNextMigration(): void
    {
        $dump = 'file_put_contents(' . var_export($this->dir . '/marks', true)
            . ', implode("|", $modx->query("SELECT @@SESSION.sql_mode, @@SESSION.foreign_key_checks, @@SESSION.autocommit, DATABASE()")'
            . '->fetch(PDO::FETCH_NUM)) . "\n", FILE_APPEND);';
        $this->migration('20260101_1000__a.php', $dump
            . '$modx->exec("SET sql_mode = \'\', foreign_key_checks = 0"); $modx->exec("USE information_schema");');
        $this->migration('20260101_1100__b.php', $dump);

        $this->assertCode(0, $this->mx('up'));

        $marks = $this->marks();
        self::assertCount(2, $marks);
        self::assertSame($marks[0], $marks[1]);
    }

    /** Файл, изменённый после составления очереди, не выполняется под прежней суммой. */
    public function testFileChangedDuringRunIsNotExecuted(): void
    {
        $second = $this->migration('20260101_1100__b.php', $this->mark('старая'));
        $this->migration('20260101_1000__a.php', 'file_put_contents(' . var_export($second, true) . ', '
            . var_export("<?php\nreturn function (\$modx) { " . $this->mark('новая') . " };\n", true) . ');');

        $this->assertCode(1, $this->mx('up'));

        self::assertSame([], $this->marks());
        self::assertSame(['applied', 'failed'], array_values($this->statuses()));
    }

    public function testKilledProcessLeavesTraceAndNeedsDecision(): void
    {
        $this->migration('20260101_1000__a.php', $this->mark('a') . ' if (count(file('
            . var_export($this->dir . '/marks', true) . ')) === 1) { posix_kill(getmypid(), 9); }');
        $this->mx('up');
        self::assertSame(['20260101_1000__a.php' => 'started'], $this->statuses());

        $this->assertCode(2, $this->mx('up'));
        self::assertSame(['a'], $this->marks());

        $this->assertCode(0, $this->mx('journal:resolve', '20260101_1000__a.php', '--as=retry', '--apply'));
        $this->assertCode(0, $this->mx('up'));
        self::assertSame(['a', 'a'], $this->marks());
        self::assertSame(['20260101_1000__a.php' => 'applied'], $this->statuses());
    }

    public function testBinaryOutputDoesNotBreakJournal(): void
    {
        $this->migration('20260101_1000__a.php', 'echo "до \xff\xfe после", "\xF0\x9F\x98\x80";');

        $this->assertCode(0, $this->mx('up'));

        self::assertSame(['20260101_1000__a.php' => 'applied'], $this->statuses());
        self::assertStringContainsString('после', $this->output('20260101_1000__a.php'));
    }

    public function testPasswordIsMaskedInOutputAndJournal(): void
    {
        $this->migration('20260101_1000__a.php', 'throw new RuntimeException("пароль " . $modx->connection->config["password"] . "!");');

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertStringContainsString('пароль ***!', $this->output('20260101_1000__a.php'));
        self::assertStringContainsString('пароль ***!', $result[1] . $result[2]);
    }
}
