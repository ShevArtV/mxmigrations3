<?php

namespace MxMigrations\Tests\Integration;

/** Команды и журнал: опечатка ничего не выполняет, просмотр ничего не пишет. */
class CommandTest extends CliTestCase
{
    /**
     * @dataProvider typos
     */
    public function testMistypedCommandDoesNothing(string ...$arguments): void
    {
        $this->migration('20260101_1000__a.php', $this->mark('a'));

        $this->assertCode(2, $this->mx(...$arguments));

        self::assertSame([], $this->marks());
        self::assertFalse($this->hasTable(self::ID . '_migrations'));
    }

    /** @return array<string, array<int, string>> */
    public function typos(): array
    {
        return [
            'ключ с опечаткой' => ['up', '--dryrun'],
            'ключ одним дефисом' => ['up', '-dry-run'],
            'флаг со значением' => ['up', '--dry-run=1'],
            'лишнее слово' => ['up', 'dry-run'],
            'чужой ключ' => ['up', '--apply'],
            'ключ без значения' => ['up', '--by'],
            'длинное --by' => ['up', '--by=' . str_repeat('x', 101)],
            'пустой аргумент' => ['up', ''],
            'неизвестная команда' => ['upp'],
            'ключ чужой команды' => ['baseline', '--dry-run'],
        ];
    }

    public function testHelpNeverRunsTheCommand(): void
    {
        $this->migration('20260101_1000__a.php', $this->mark('a'));

        $result = $this->mx('up', '--help');

        $this->assertCode(0, $result);
        self::assertStringContainsString('--dry-run', $result[1]);
        self::assertSame([], $this->marks());
    }

    public function testViewingDoesNotCreateJournal(): void
    {
        $this->migration('20260101_1000__a.php', '');

        $this->assertCode(0, $this->mx('status'));
        $result = $this->mx('up', '--dry-run');
        $this->assertCode(0, $result);

        self::assertMatchesRegularExpression('~^\[DRY\] 20260101_1000__a\.php~m', $result[1]);
        self::assertFalse($this->hasTable(self::ID . '_migrations'));
    }

    public function testBaselineShowsFirstAndSkipsFailed(): void
    {
        $this->migration('20260101_1000__a.php', 'throw new RuntimeException("x");');
        $this->mx('up');
        $this->migration('20260101_1100__b.php', '/* б */');
        $this->migration('20260101_1200__c.php', '/* в */');

        $this->assertCode(0, $this->mx('baseline'));
        self::assertSame(['20260101_1000__a.php' => 'failed'], $this->statuses());

        $this->assertCode(0, $this->mx('baseline', '20260101_1100__b.php', '--apply'));
        self::assertSame(['failed', 'baseline'], array_values($this->statuses()));

        $this->assertCode(0, $this->mx('baseline', '--apply'));
        self::assertSame(['failed', 'baseline', 'baseline'], array_values($this->statuses()));

        $this->assertCode(0, $this->mx('baseline', '--apply', '--failed'));
        self::assertSame(['baseline', 'baseline', 'baseline'], array_values($this->statuses()));
    }

    public function testLongNameIsRefusedBeforeRun(): void
    {
        $this->migration('20260101_1000__' . str_repeat('a', 190) . '.php', $this->mark('a'));

        $this->assertCode(2, $this->mx('up'));

        self::assertSame([], $this->marks());
    }

    public function testEmptyOrForeignDirectoryIsRefusedWhenJournalHasRecords(): void
    {
        $path = $this->migration('20260101_1000__a.php', '');
        $this->assertCode(0, $this->mx('up'));

        unlink($path);
        $this->assertCode(2, $this->mx('up'));

        $this->migration('20260101_1100__other.php', $this->mark('чужая'));
        $this->assertCode(2, $this->mx('up'));
        self::assertSame([], $this->marks());

        $this->config['migrations_path'] = $this->dir . '/nowhere';
        self::assertNotSame(0, $this->mx('up')[0]);
    }

    /** Строки, которые разбирают скрипты выкладки сайтов. */
    public function testOutputContractForDeployScripts(): void
    {
        $this->migration('20260101_1000__a.php', '');
        $this->assertCode(0, $this->mx('up', '--allow-out-of-order', '--by=dbsync'));
        self::assertStringContainsString('Нечего применять.', $this->mx('up')[1]);

        $this->migration('20260101_1000__a.php', '/* правка */');
        $result = $this->mx('up', '--dry-run');
        self::assertNotSame(0, $result[0]);
        self::assertMatchesRegularExpression(
            '~^Ошибка: Применённые миграции изменены после применения: .*20260101_1000__a\.php.*\. Верните~m',
            $result[2]
        );

        $this->migration('20260101_1000__a.php', '');
        $this->migration('20260101_1100__b.php', '', '// @depends 29990101_0000__missing.php');
        $result = $this->mx('up', '--dry-run');
        $this->assertCode(2, $result);
        self::assertMatchesRegularExpression('~^\[ERR\] .*29990101_0000__missing~m', $result[1] . $result[2]);
    }

    /** Журнал версий 1.2 / 2.2 читается без ручных действий, применённое второй раз не выполняется. */
    public function testJournalOfPreviousVersionIsUsedAsIs(): void
    {
        $this->pdo->exec('CREATE TABLE ' . $this->journal() . ' ('
            . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `name` VARCHAR(191) NOT NULL,'
            . '`checksum` VARCHAR(64) NOT NULL DEFAULT \'\', `applied_at` INT NOT NULL DEFAULT 0,'
            . '`applied_by` VARCHAR(100) NOT NULL DEFAULT \'\', `duration` INT UNSIGNED NOT NULL DEFAULT 0,'
            . '`status` VARCHAR(16) NOT NULL DEFAULT \'applied\', `output` MEDIUMTEXT NULL,'
            . 'PRIMARY KEY (`id`), UNIQUE KEY `name` (`name`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->journal()
            . ' (name, checksum, applied_at, applied_by, status, output) VALUES (?, ?, ?, ?, ?, ?)');
        $add = static function (string $name, string $checksum, string $status, string $output = '') use ($insert): void {
            $insert->execute([$name, $checksum, 1750000000, 'ci', $status, $output]);
        };
        $sum = static function (string $path): string {
            return hash('sha256', (string)file_get_contents($path));
        };

        $add('20260101_1000__applied.php', $sum($this->migration('20260101_1000__applied.php', $this->mark('applied'))), 'applied');
        $add('20260101_1100__failed.php', $sum($this->migration('20260101_1100__failed.php', $this->mark('failed'))), 'failed', 'ошибка');
        $add('20260101_1200__base.php', $sum($this->migration('20260101_1200__base.php', $this->mark('base'))), 'baseline');
        $this->legacy('20260101_1300__legacy.php', $this->mark('legacy'), '');
        $add('20260101_1300__legacy.php', $sum($this->dir . '/migrations/20260101_1300__legacy.php'), 'applied');
        $add('20260101_1400__nosum.php', '', 'applied');
        $this->migration('20260101_1400__nosum.php', $this->mark('nosum'));
        $this->file('fix_old_name.php', "<?php\ndefine('MODX_API_MODE', true);\n" . $this->mark('oldname'));
        $add('fix_old_name.php', $sum($this->dir . '/migrations/fix_old_name.php'), 'applied');
        $renamed = $sum($this->migration('20260101_1500__new.php', $this->mark('renamed')));
        $add('20260101_1500__old.php', $renamed, 'applied');
        $add('20260101_1600__new.php', $sum($this->migration('20260101_1600__new.php', $this->mark('cleaned'))), 'applied',
            'renamed-from: 20260101_1600__old.php (journal:clean)');
        $this->migration('20260101_1600__old.php', $this->mark('leftover'));
        $add('20260101_0900__gone.php', str_repeat('a', 64), 'applied');

        $this->assertCode(0, $this->mx('status'));
        $this->assertCode(0, $this->mx('up'));

        self::assertSame(['failed'], $this->marks(), 'повторно выполняется только упавшая');
        self::assertSame('applied', $this->statuses()['20260101_1100__failed.php']);
        self::assertStringContainsString('Нечего применять.', $this->mx('up')[1]);
        self::assertSame(['failed'], $this->marks());
        self::assertSame('1750000000', (string)$this->pdo->query('SELECT applied_at FROM ' . $this->journal()
            . " WHERE name = '20260101_1500__new.php'")->fetchColumn());
    }
}
