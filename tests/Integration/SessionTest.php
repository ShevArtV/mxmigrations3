<?php

namespace MxMigrations\Tests\Integration;

use MxMigrations\Platform\Pdo\ServiceConnection;

/** Настройки соединения: миграция не передаёт их следующей, а раннер держит свои. */
final class SessionTest extends CliTestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public function settings(): array
    {
        return [
            'group_concat_max_len' => ['@@group_concat_max_len', 'SET SESSION group_concat_max_len = 77'],
            'innodb_lock_wait_timeout' => ['@@innodb_lock_wait_timeout', 'SET SESSION innodb_lock_wait_timeout = 7'],
            'sql_safe_updates' => ['@@sql_safe_updates', 'SET SESSION sql_safe_updates = 1 - @@sql_safe_updates'],
            'изоляция' => ['ISOLATION', 'SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE'],
            'autocommit' => ['@@autocommit', 'SET autocommit = 0'],
            'foreign_key_checks' => ['@@foreign_key_checks', 'SET foreign_key_checks = 0'],
            'unique_checks' => ['@@unique_checks', 'SET unique_checks = 0'],
            'sql_mode' => ['@@sql_mode', "SET sql_mode = 'ANSI_QUOTES,NO_BACKSLASH_ESCAPES'"],
            'collation' => ['@@collation_connection', 'SET NAMES latin1'],
            'time_zone' => ['@@time_zone', "SET time_zone = '+05:00'"],
            'база' => ['DATABASE()', 'USE information_schema'],
        ];
    }

    /** @dataProvider settings */
    public function testSettingDoesNotReachNextMigration(string $name, string $change): void
    {
        if ($name === 'ISOLATION') {
            $names = $this->pdo->query("SHOW VARIABLES LIKE 't%_isolation'")->fetchAll(\PDO::FETCH_COLUMN);
            $name = '@@' . (in_array('transaction_isolation', $names, true) ? 'transaction_isolation' : 'tx_isolation');
        }
        $show = '$s = $modx->query("SELECT ' . $name . '"); echo "=" . $s->fetchColumn(); $s->closeCursor();';
        $this->migration('20260101_0001__a.php', $show . ' $modx->exec(' . var_export($change, true) . '); ' . $show);
        $this->migration('20260101_0002__b.php', $show);

        $this->assertCode(0, $this->mx('up'));
        [, $before, $changed] = explode('=', $this->output('20260101_0001__a.php'));
        self::assertNotSame($before, $changed, 'миграция настройку не сменила');
        self::assertSame('=' . $before, $this->output('20260101_0002__b.php'));
    }

    /** Транзакцию открыли запросом: PDO о ней не знает, откатывает её сервер. */
    public function testTransactionOpenedByQueryIsRolledBack(): void
    {
        $table = $this->prefix . 'mxmt_tx';
        $this->pdo->exec('CREATE TABLE ' . $table . ' (a INT) ENGINE=InnoDB');
        $this->migration('20260101_0001__a.php', '$modx->exec("START TRANSACTION"); $modx->exec("INSERT INTO ' . $table . ' VALUES (1)");');

        $this->assertCode(1, $this->mx('up'));
        self::assertStringContainsString('открытую транзакцию', $this->output('20260101_0001__a.php'));
        self::assertSame(['20260101_0001__a.php' => 'failed'], $this->statuses());
        self::assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn());
    }

    public function testServiceConnectionKeepsItsOwnSettings(): void
    {
        $pdo = ServiceConnection::open($this->databaseConfig());
        $row = $pdo->query('SELECT @@lock_wait_timeout, @@innodb_lock_wait_timeout, @@wait_timeout, @@autocommit, @@sql_mode')
            ->fetch(\PDO::FETCH_NUM);

        self::assertSame(['30', '30', '604800', '1'], array_map('strval', array_slice($row, 0, 4)));
        self::assertStringContainsString('STRICT_ALL_TABLES', $row[4]);
        self::assertStringContainsString('NO_ENGINE_SUBSTITUTION', $row[4]);
    }

    public function testMigrationConnectionSurvivesIdleTime(): void
    {
        $this->migration('20260101_0001__a.php', '$s = $modx->query("SELECT @@wait_timeout"); echo $s->fetchColumn(); $s->closeCursor();');
        $this->assertCode(0, $this->mx('up'));
        self::assertSame('604800', $this->output('20260101_0001__a.php'));
    }
}
