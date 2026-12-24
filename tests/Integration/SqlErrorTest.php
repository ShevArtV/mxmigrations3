<?php

namespace MxMigrations\Tests\Integration;

/**
 * Ошибка SQL не остаётся незамеченной, каким бы методом xPDO её ни вызвала миграция.
 */
class SqlErrorTest extends CliTestCase
{
    /** Методы, внутри которых xPDO ловит исключения сам. */
    private const SWALLOWED = ['getObject', 'getObjectGraph', 'getCollection', 'getCollectionGraph', 'getOne', 'getMany'];

    /**
     * Верный и ошибочный вызов каждого метода.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function calls(): array
    {
        $set = '$c = class_exists("modX", false) && !class_exists("MODX\\\\Revolution\\\\modX", false)'
            . ' ? "" : "MODX\\\\Revolution\\\\"; $chunk = $c . "modChunk"; $category = $c . "modCategory"; ';
        $parent = $set . '$o = $modx->newObject($category); $o->set("id", 1); ';
        $break = '$modx->loadClass($chunk); $modx->newObject($chunk);'
            . ' $m = $modx->map[$chunk]; $m["fieldMeta"]["nope"] = ["phptype" => "string"]; $m["fields"]["nope"] = "";'
            . ' $modx->map[$chunk] = $m; ';

        return [
            'getObject' => [$set . '$modx->getObject($chunk, ["name" => "x"]);', $set . '$modx->getObject($chunk, ["nope" => 1]);'],
            'getObjectGraph' => [
                $set . '$modx->getObjectGraph($chunk, ["Category" => []], ["modChunk.name" => "x"]);',
                $set . '$modx->getObjectGraph($chunk, ["Category" => []], ["nope" => 1]);',
            ],
            'getCollection' => [$set . '$modx->getCollection($chunk);', $set . '$modx->getCollection($chunk, ["nope" => 1]);'],
            'getCollectionGraph' => [
                $set . '$modx->getCollectionGraph($chunk, ["Category" => []]);',
                $set . '$modx->getCollectionGraph($chunk, ["Category" => []], ["nope" => 1]);',
            ],
            'getOne' => [
                $set . '$o = $modx->newObject($chunk); $o->set("category", 1); $o->getOne("Category");',
                $set . '$o = $modx->newObject($chunk); $o->set("category", 1);'
                    . ' $o->getOne("Category", $modx->newQuery($category, ["nope" => 1]));',
            ],
            'getIterator' => [
                $set . 'foreach ($modx->getIterator($chunk) as $o) {}',
                $set . 'foreach ($modx->getIterator($chunk, ["nope" => 1]) as $o) {}',
            ],
            'getCount' => [$set . '$modx->getCount($chunk);', $set . '$modx->getCount($chunk, ["nope" => 1]);'],
            'save' => [
                $set . '$o = $modx->newObject($chunk); $o->set("name", "mxmtest"); $o->save(); $o->remove();',
                $set . '$o = $modx->newObject($c . "modContext"); $o->set("key", "web"); $o->save();',
            ],
            'updateCollection' => [
                $set . '$modx->updateCollection($chunk, ["name" => "x"], ["name" => "mxmtest"]);',
                $set . '$modx->updateCollection($chunk, ["name" => "x"], ["nope" => 1]);',
            ],
            'removeCollection' => [
                $set . '$modx->removeCollection($chunk, ["name" => "mxmtest"]);',
                $set . '$modx->removeCollection($chunk, ["nope" => 1]);',
            ],
            'exec' => ['$modx->exec("DO 1");', '$modx->exec("UPDATE nope SET a = 1");'],
            'query' => ['$modx->query("SELECT 1")->closeCursor();', '$modx->query("SELECT nope");'],
            'execute' => [
                '$s = $modx->prepare("SELECT 1"); $s->execute(); $s->closeCursor();',
                '$s = $modx->prepare("SELECT nope"); $s->execute();',
            ],
            'pdo' => ['$modx->pdo->exec("DO 1");', '$modx->pdo->exec("UPDATE nope SET a = 1");'],
            /* Последним: портит карту модели до конца процесса. */
            'getMany' => [$parent . '$o->getMany("Chunks");', $parent . $break . '$o->getMany("Chunks");'],
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public function failing(): array
    {
        $cases = [];
        foreach (['direct', 'all'] as $mode) {
            foreach (self::calls() as $method => [, $bad]) {
                $cases[$mode . ': ' . $method] = [$mode, $method, $bad];
            }
        }

        return $cases;
    }

    /** @dataProvider failing */
    public function testErrorStopsTheMigrationWhereItHappened(string $mode, string $method, string $bad): void
    {
        $this->config['sql_errors'] = $mode;
        $this->migration('20260101_0001__bad.php', "echo 'до';\n" . $bad . "\n" . $this->mark('after'));
        $this->migration('20260101_0002__next.php', $this->mark('next'));

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertMatchesRegularExpression('~\[FAILED\] 20260101_0001__bad~', $result[1] . $result[2]);
        self::assertMatchesRegularExpression('~Ошибка SQL: SQLSTATE\[.+\(20260101_0001__bad\.php:5\)~s', $result[1] . $result[2]);
        self::assertSame('failed', $this->statuses()['20260101_0001__bad.php']);
        self::assertSame([], $this->marks());
    }

    /** @return array<string, array{0: string}> */
    public function modes(): array
    {
        return ['direct' => ['direct'], 'all' => ['all'], 'off' => ['off']];
    }

    /** @dataProvider modes */
    public function testCorrectSilencedAndCaughtCallsPass(string $mode): void
    {
        $this->config['sql_errors'] = $mode;
        $number = 0;
        foreach (self::calls() as $method => [$good, $bad]) {
            $at = 0;
            foreach (['$modx->' . $method, '$o->' . $method, '$s->' . $method, '$modx->pdo->'] as $call) {
                $at = strpos($bad, $call) ?: $at;
            }
            $bodies = [
                'good' => $good,
                'silenced' => substr_replace($bad, '@', $at, 0),
                'caught' => 'try { ' . $bad . ' } catch (\Throwable $e) {}',
            ];
            if ($method === 'getIterator') {
                /* Запрос уходит на первом шаге foreach, `@` перед вызовом его не накрывает. */
                unset($bodies['silenced']);
            }
            foreach ($bodies as $kind => $body) {
                $this->migration(sprintf('20260101_%04d__%s_%s.php', ++$number, strtolower($method), $kind), $body . ' echo "готово";');
            }
        }

        $result = $this->mx('up');

        $this->assertCode(0, $result);
        self::assertCount($number, $this->statuses());
        self::assertSame(['applied'], array_values(array_unique($this->statuses())));
        self::assertStringNotContainsString('[WARN]', $result[1] . $result[2]);
    }

    public function testCatchExceptionDoesNotHideErrorSwallowedByXpdo(): void
    {
        foreach (self::SWALLOWED as $method) {
            $this->migration('20260101_0001__bad.php', 'try { ' . self::calls()[$method][1] . ' } catch (\Exception $e) {}');
            $this->assertCode(1, $this->mx('up'));
            self::assertSame('failed', $this->statuses()['20260101_0001__bad.php'], $method);
        }
    }

    public function testOffModeDoesNotWatch(): void
    {
        $this->config['sql_errors'] = 'off';
        $number = 0;
        foreach (self::calls() as $method => [, $bad]) {
            $this->migration(sprintf('20260101_%04d__%s.php', ++$number, strtolower($method)), $bad);
        }
        $this->assertCode(0, $this->mx('up'));
    }

    public function testFirstErrorIsShownBeforeTheFinalReason(): void
    {
        $this->migration(
            '20260101_0001__bad.php',
            'try { $modx->exec("UPDATE nope SET a = 1"); } catch (\PDOException $e) { $code = $e->errorInfo[1]; }'
            . ' throw new \RuntimeException("не нашли данные, код $code");'
        );

        $result = $this->mx('up');
        $this->assertCode(1, $result);
        self::assertStringContainsString('[FAILED]', $result[1] . $result[2]);
        self::assertMatchesRegularExpression('~Ошибка SQL: .*nope.*не нашли данные, код 1146~s', $this->output('20260101_0001__bad.php'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function disabledWatch(): array
    {
        return [
            'режим PDO' => ['$modx->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);', 'режим ошибок PDO'],
            'исключения PDO' => ['$modx->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);', 'режим ошибок PDO'],
            'обработчик' => ['set_error_handler(function () { return true; });', 'обработчик ошибок PHP'],
            'снятый обработчик' => ['restore_error_handler();', 'обработчик ошибок PHP'],
            'уровень' => ['error_reporting(0);', 'уровень error_reporting'],
            'соединение' => ['$modx->connection->pdo = null; $modx->pdo = null; $modx->connect();', 'сменила соединение'],
        ];
    }

    /** @dataProvider disabledWatch */
    public function testDisabledWatchIsReportedAndDoesNotAffectNextMigration(string $body, string $expected): void
    {
        $this->migration('20260101_0001__a.php', $body);
        $this->migration('20260101_0002__b.php', self::calls()['getObject'][1]);

        $result = $this->mx('up');

        $this->assertCode(1, $result);
        self::assertSame(['applied', 'failed'], array_values($this->statuses()));
        self::assertMatchesRegularExpression('~\[WARN\].*' . $expected . '~u', $this->output('20260101_0001__a.php'));
    }

    public function testTransactionInNewConnectionIsRolledBack(): void
    {
        $this->migration(
            '20260101_0001__a.php',
            '$modx->connection->pdo = null; $modx->pdo = null; $modx->connect(); $modx->pdo->beginTransaction();'
        );

        $this->assertCode(1, $this->mx('up'));
        self::assertStringContainsString('открытую транзакцию', $this->output('20260101_0001__a.php'));
    }

    public function testErrorsOfListedDirectoriesBelongToMigration(): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/Mover.php', '<?php class MxmMover { static function run($modx) {'
            . ' $modx->exec("UPDATE nope SET a = 1"); } }');
        $body = 'require_once ' . var_export($this->dir . '/lib/Mover.php', true) . '; MxmMover::run($modx);';

        $this->migration('20260101_0001__a.php', $body);
        $this->assertCode(0, $this->mx('up'));
        self::assertStringContainsString('[WARN] Ошибка SQL', $this->output('20260101_0001__a.php'));

        $this->config['sql_errors_paths'] = ['lib'];
        $this->migration('20260101_0002__b.php', $body . ' echo 2;');
        $this->assertCode(1, $this->mx('up'));

        $this->config['sql_errors_paths'] = ['нет-такого'];
        $result = $this->mx('up');
        $this->assertCode(2, $result);
        self::assertStringContainsString('sql_errors_paths', $result[2]);
    }

    public function testErrorHiddenByForeignCodeIsReportedInAllMode(): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/Mover.php', '<?php class MxmMover { static function run($modx) {'
            . ' try { $modx->exec("UPDATE nope SET a = 1"); } catch (\Exception $e) {} } }');
        $this->config['sql_errors'] = 'all';
        $this->migration('20260101_0001__a.php', 'require_once ' . var_export($this->dir . '/lib/Mover.php', true)
            . '; MxmMover::run($modx);');

        $this->assertCode(0, $this->mx('up'));
        self::assertStringContainsString('[WARN] Ошибка SQL', $this->output('20260101_0001__a.php'));
    }
}
