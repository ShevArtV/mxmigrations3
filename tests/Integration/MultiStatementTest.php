<?php

namespace MxMigrations\Tests\Integration;

/**
 * Несколько запросов в одном вызове: PDO сообщает об ошибке только первого, поэтому раннер
 * останавливает миграцию до того, как остальные останутся незамеченными.
 */
final class MultiStatementTest extends CliTestCase
{
    private const CALLS = [
        'query' => '$s = $modx->query(SQL);',
        'pdo->query' => '$s = $modx->pdo->query(SQL);',
        'prepare' => '$s = $modx->prepare(SQL); $s->execute();',
        'pdo->prepare' => '$s = $modx->pdo->prepare(SQL); $s->execute();',
        'closeCursor' => '$s = $modx->query(SQL); $s->closeCursor();',
        'параметры' => '$s = $modx->prepare("SET @a = ?; " . SQL); $s->execute([1]); $s->closeCursor();',
    ];

    private function call(string $body, string $sql): string
    {
        return str_replace('SQL', var_export($sql, true), $body);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public function several(): array
    {
        $cases = [];
        foreach (['direct', 'all'] as $mode) {
            foreach (self::CALLS as $name => $body) {
                foreach (['ошибка во втором' => 'DO 1; UPDATE nope SET a = 1', 'без ошибки' => 'DO 1; DO 2'] as $kind => $sql) {
                    $cases["$mode, $name, $kind"] = [$mode, $body, $sql];
                }
            }
        }

        return $cases;
    }

    /** @dataProvider several */
    public function testSeveralStatementsStopTheMigration(string $mode, string $body, string $sql): void
    {
        $this->config['sql_errors'] = $mode;
        $this->migration('20260101_0001__a.php', $this->call($body, $sql) . $this->mark('after'));
        $this->migration('20260101_0002__b.php', $this->mark('next'));

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertStringContainsString('[FAILED] 20260101_0001__a', $result[1] . $result[2]);
        self::assertStringContainsString('Несколько запросов в одном вызове', $this->output('20260101_0001__a.php'));
        self::assertStringContainsString('(20260101_0001__a.php:4)', $this->output('20260101_0001__a.php'));
        self::assertSame(['20260101_0001__a.php' => 'failed'], $this->statuses());
        self::assertSame([], $this->marks());
    }

    /** @return array<string, array{0: string}> */
    public function modes(): array
    {
        return ['direct' => ['direct'], 'all' => ['all'], 'off' => ['off']];
    }

    /** @dataProvider modes */
    public function testSemicolonInsideOneStatementIsAllowed(string $mode): void
    {
        $this->config['sql_errors'] = $mode;
        $number = 0;
        foreach (self::CALLS as $name => $body) {
            if ($name !== 'параметры') {
                $sql = "SELECT 'a;b' /* c; d */;";
                $this->migration(sprintf('20260101_%04d__a.php', ++$number), $this->call($body, $sql)
                    . ' $s->closeCursor(); echo ' . $number . ';');
            }
        }
        $table = $this->prefix . 'mxmt_multi';
        $this->pdo->exec('DROP PROCEDURE IF EXISTS ' . $table);
        $this->migration(sprintf('20260101_%04d__a.php', ++$number), '$modx->exec("CREATE TABLE ' . $table . ' (a INT, b INT)");'
            . ' $modx->query("CREATE PROCEDURE ' . $table . '()'
            . ' BEGIN INSERT INTO ' . $table . ' VALUES (1, 0); UPDATE ' . $table . ' SET b = 2; END");');

        $result = $this->mx('up');

        $this->assertCode(0, $result);
        self::assertStringNotContainsString('[WARN]', $result[1] . $result[2]);
        self::assertCount($number, $this->statuses());
        $this->pdo->exec('CALL ' . $table . '()');
        $this->pdo->exec('DROP PROCEDURE ' . $table);
        self::assertSame(['1', '2'], array_map('strval', $this->pdo->query('SELECT a, b FROM ' . $table)->fetch(\PDO::FETCH_NUM)));
    }

    /** `@` — «проверено», как и для ошибок; `off` отключает слежение целиком. */
    public function testSilencedCallAndOffModePass(): void
    {
        $this->migration('20260101_0001__a.php', '$s = @$modx->query("DO 1; DO 2"); $s->closeCursor();');
        $this->assertCode(0, $this->mx('up'));

        $this->config['sql_errors'] = 'off';
        foreach (array_values(self::CALLS) as $number => $body) {
            $this->migration(sprintf('20260101_%04d__b.php', $number + 2), $this->call($body, 'DO 1; DO 2') . ' $s->closeCursor(); echo ' . $number . ';');
        }
        $this->assertCode(0, $this->mx('up'));
    }

    /** exec() забирает итоги всех запросов сам: ошибка второго видна и без разделения. */
    public function testExecReportsErrorOfAnyStatement(): void
    {
        $this->migration('20260101_0001__a.php', '$modx->exec("DO 1; DO 2");');
        $this->migration('20260101_0002__b.php', '$modx->exec("DO 1; UPDATE nope SET a = 1");' . $this->mark('after'));

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertStringContainsString('nope', $this->output('20260101_0002__b.php'));
        self::assertSame(['applied', 'failed'], array_values($this->statuses()));
        self::assertSame([], $this->marks());
    }

    /** Код пакетов не под нашим контролем: предупреждаем, а останавливаем только в режиме `all`. */
    public function testForeignCodeIsReported(): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/Mover.php', '<?php class MxmMover { static function run($modx) {'
            . ' $modx->query("DO 1; DO 2")->closeCursor(); } }');
        $body = 'require_once ' . var_export($this->dir . '/lib/Mover.php', true) . '; MxmMover::run($modx);';
        $this->migration('20260101_0001__a.php', $body);
        $this->assertCode(0, $this->mx('up'));
        self::assertStringContainsString('[WARN] Несколько запросов в одном вызове', $this->output('20260101_0001__a.php'));

        $this->config['sql_errors'] = 'all';
        $this->migration('20260101_0002__b.php', $body . ' echo 2;');
        $this->assertCode(1, $this->mx('up'));
    }

    public function testNoBackslashEscapesIsRespected(): void
    {
        $this->migration('20260101_0001__a.php', '$modx->exec("SET sql_mode = \'NO_BACKSLASH_ESCAPES\'");'
            . ' $modx->query("SELECT \'a\\\\\'; DO 2");');

        $this->assertCode(1, $this->mx('up'));
        self::assertStringContainsString('Несколько запросов', $this->output('20260101_0001__a.php'));
    }

    /** Подменённый класс запросов — потеря слежения: предупреждение, а следующая миграция снова под присмотром. */
    public function testReplacedStatementClassIsReported(): void
    {
        $this->migration('20260101_0001__a.php', '$modx->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);');
        $this->migration('20260101_0002__b.php', '$modx->query("DO 1; DO 2");');

        $this->assertCode(1, $this->mx('up'));
        self::assertStringContainsString('класс запросов PDO', $this->output('20260101_0001__a.php'));
        self::assertSame(['applied', 'failed'], array_values($this->statuses()));
    }
}
