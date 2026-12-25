<?php

namespace MxMigrations\Tests\Integration;

/** Что человек видит в консоли: удалённые файлы, итоги прогона, отказ на неподходящем PHP. */
final class ConsoleTest extends CliTestCase
{
    public function testRecordOfDeletedFileIsRemovedByTheNamedCommand(): void
    {
        $path = $this->migration('20260101_0001__a.php', '');
        $this->migration('20260101_0002__b.php', 'echo 1;');
        $this->assertCode(0, $this->mx('up'));
        unlink($path);

        $result = $this->mx('up');
        $this->assertCode(0, $result);
        self::assertSame(1, preg_match('~\[WARN\] .* командой (journal:clean 20260101_0001__a\.php --apply)~u', $result[1], $match));
        $this->assertCode(2, $this->mx('status', '--strict'));

        /* Без --apply — только показ. */
        $result = $this->mx('journal:clean', '20260101_0001__a.php');
        $this->assertCode(0, $result);
        self::assertStringContainsString('[REMOVED] 20260101_0001__a.php', $result[1]);
        self::assertCount(2, $this->statuses());

        $this->assertCode(0, $this->mx(...explode(' ', $match[1])));
        self::assertSame(['20260101_0002__b.php' => 'applied'], $this->statuses());

        $result = $this->mx('up');
        $this->assertCode(0, $result);
        self::assertStringNotContainsString('[WARN]', $result[1] . $result[2]);
        $this->assertCode(0, $this->mx('status', '--strict'));
    }

    public function testRecordWithFileIsNotRemoved(): void
    {
        $gone = $this->migration('20260101_0001__a.php', '');
        $this->migration('20260101_0002__b.php', 'echo 1;');
        $this->assertCode(0, $this->mx('up'));
        unlink($gone);

        foreach (['20260101_0002__b.php', '20260101_0009__no.php'] as $name) {
            $result = $this->mx('journal:clean', '20260101_0001__a.php', $name, '--apply');
            $this->assertCode(2, $result);
            self::assertStringContainsString($name, $result[2]);
            self::assertCount(2, $this->statuses());
        }
    }

    public function testStatusNamesChangedAndMissing(): void
    {
        $gone = $this->migration('20260101_0001__a.php', '');
        $this->migration('20260101_0002__b.php', 'echo 1;');
        $this->migration('20260101_0003__c.php', 'echo 3;');
        $this->assertCode(0, $this->mx('up'));
        unlink($gone);
        $this->migration('20260101_0002__b.php', 'echo 2;');

        $result = $this->mx('status');
        $this->assertCode(0, $result);
        self::assertStringContainsString('[MISSING] 20260101_0001__a.php', $result[1]);
        self::assertStringContainsString('[DRIFTED] 20260101_0002__b.php', $result[1]);
        self::assertStringNotContainsString('20260101_0003__c.php', $result[1]);
        $this->assertCode(2, $this->mx('status', '--strict'));
    }

    /** Журнал отказал посреди прогона: применённое раньше названо. */
    public function testLostJournalNamesAppliedMigrations(): void
    {
        $this->migration('20260101_0001__a.php', 'echo 1;');
        $this->migration('20260101_0002__b.php', '$s = $modx->query("SELECT ID FROM information_schema.PROCESSLIST'
            . ' WHERE USER = SUBSTRING_INDEX(USER(), \'@\', 1) AND DB = DATABASE() AND ID <> CONNECTION_ID()");'
            . ' $ids = $s->fetchAll(PDO::FETCH_COLUMN); $s->closeCursor();'
            . ' foreach ($ids as $id) { @$modx->exec("KILL " . (int)$id); }');

        $result = $this->mx('up');
        $this->pdo = $this->reconnect();

        $this->assertCode(1, $result);
        self::assertStringContainsString('До неё применены: 20260101_0001__a.php', $result[2]);
    }

    /** Вывод целиком: каждая строка — на своей строке и с именем там, где его ждут. */
    public function testOutputLinesAreComplete(): void
    {
        $gone = $this->migration('20260101_0001__a.php', '');
        $this->migration('20260101_0002__b.php', 'echo 1;');
        $this->assertCode(0, $this->mx('up'));
        unlink($gone);
        $this->migration('20260101_0002__b.php', 'echo 2;');

        self::assertStringEndsWith(
            "\n[DRIFTED] 20260101_0002__b.php — файл изменён после применения\n"
            . "[MISSING] 20260101_0001__a.php — запись есть, файла нет\n",
            $this->mx('status')[1]
        );
        self::assertStringContainsString(
            '[MISSING] 20260101_0001__a.php — файла нет, переименование не распознано (нужен @renamed-from);'
            . " удалён намеренно — journal:clean 20260101_0001__a.php --apply\n",
            $this->mx('journal:clean')[1]
        );
        self::assertSame(
            "[REMOVED] 20260101_0001__a.php — запись убрана из журнала\n"
            . "Сухой прогон: журнал не изменён. Для записи добавьте --apply.\n",
            $this->mx('journal:clean', '20260101_0001__a.php')[1]
        );

        $this->phpOptions = ['-d', 'disable_functions=posix_geteuid'];
        self::assertSame(
            '[WARN] Пользователь не проверен: в PHP нет расширения posix. Запускайте раннер от владельца core/cache;'
            . " убрать предупреждение — check_user => false в конфиге.\n",
            $this->mx('status')[2]
        );
    }

    public function testRunWithoutConfig(): void
    {
        [$code, $out, $err] = $this->bare('status');
        self::assertSame([2, ''], [$code, $out]);
        self::assertSame("Ошибка: Укажите --config=/path/to/migrations.php или MXMIGRATIONS_CONFIG.\n", $err);

        [$code, $out, $err] = $this->bare('help');
        self::assertSame([0, ''], [$code, $err]);
        self::assertStringContainsString('journal:clean', $out);
    }

    /** Запуск без --config и без MXMIGRATIONS_CONFIG. */
    private function bare(string $command): array
    {
        $bin = getenv('MXMIGRATIONS_TEST_BIN')
            ?: dirname(__DIR__, 2) . '/core/components/mxmigrations/bin/mxmigrations.php';
        exec('env -u MXMIGRATIONS_CONFIG ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' '
            . escapeshellarg($command) . ' >' . escapeshellarg($this->dir . '/out')
            . ' 2>' . escapeshellarg($this->dir . '/err'), $unused, $code);

        return [$code, (string)file_get_contents($this->dir . '/out'), (string)file_get_contents($this->dir . '/err')];
    }

    public function testUserErrorStopsTheRun(): void
    {
        $this->migration('20260101_0001__a.php', 'trigger_error("не нашли поле", E_USER_ERROR);' . $this->mark('after'));

        $this->assertCode(1, $this->mx('up'));
        self::assertStringContainsString('Ошибка PHP: не нашли поле (20260101_0001__a.php:4)', $this->output('20260101_0001__a.php'));
        self::assertSame(['20260101_0001__a.php' => 'failed'], $this->statuses());
        self::assertSame([], $this->marks());
    }

    public function testUncheckedUserIsReported(): void
    {
        $this->migration('20260101_0001__a.php', '');
        $this->phpOptions = ['-d', 'disable_functions=posix_geteuid'];

        $result = $this->mx('up');
        $this->assertCode(0, $result);
        self::assertStringContainsString('[WARN] Пользователь не проверен', $result[2]);
        self::assertStringNotContainsString('posix', $result[1]);

        $this->config['check_user'] = false;
        self::assertStringNotContainsString('posix', $this->mx('up')[2]);
    }

    /** Сам файл обязан разбираться и старым PHP; здесь — что отказ понятен и ничего не запускает. */
    public function testOldPhpIsRefused(): void
    {
        $bin = dirname(__DIR__, 2) . '/core/components/mxmigrations/bin/mxmigrations.php';
        $old = $this->dir . '/bin.php';
        $source = preg_replace('~PHP_VERSION_ID < \d+~', 'PHP_VERSION_ID > 0', (string)file_get_contents($bin), 1, $count);
        self::assertSame(1, $count);
        file_put_contents($old, $source);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($old) . ' up 2>&1', $lines, $code);

        self::assertSame(2, $code);
        self::assertCount(1, $lines);
        self::assertStringContainsString('Ошибка: mxMigrations нужен PHP ', $lines[0]);
        self::assertStringContainsString('а запущен ' . PHP_VERSION, $lines[0]);
    }

    public function testLegacyMigrationWarnsAboutSql(): void
    {
        $this->legacy('20260101_0001__a.php', 'echo "готово";');
        $this->assertCode(0, $this->mx('up'));
        self::assertStringContainsString('[WARN] Миграция старого образца', $this->output('20260101_0001__a.php'));
    }

    /** Файл изменился, пока его подключали: выполненное не совпало бы с записанным. */
    public function testFileReplacedWhileLoadingIsNotRun(): void
    {
        $this->file('20260101_0001__a.php', "<?php\nfile_put_contents(__FILE__, '<?php return function () {};');\n"
            . 'return function ($modx) { ' . $this->mark('a') . " };\n");

        $this->assertCode(1, $this->mx('up'));
        self::assertSame([], $this->marks());
    }

    /** Ошибка чужого кода в режиме `all` — причина падения, а не причина и предупреждение о ней же. */
    public function testReasonIsNotRepeatedAsWarning(): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/Mover.php', '<?php class MxmMover { static function run($modx) {'
            . ' $modx->pdo->query("SELECT * FROM nope"); } }');
        $this->config['sql_errors'] = 'all';
        $this->migration('20260101_0001__a.php', 'require_once ' . var_export($this->dir . '/lib/Mover.php', true)
            . '; MxmMover::run($modx);');

        $this->assertCode(1, $this->mx('up'));
        self::assertSame(1, substr_count($this->output('20260101_0001__a.php'), 'Ошибка SQL'));
        self::assertStringNotContainsString('[WARN]', $this->output('20260101_0001__a.php'));
    }
}
