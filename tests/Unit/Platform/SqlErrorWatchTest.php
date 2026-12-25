<?php

namespace MxMigrations\Tests\Unit\Platform;

use MxMigrations\Platform\Pdo\SqlError;
use MxMigrations\Platform\Pdo\SqlErrorWatch;
use PHPUnit\Framework\TestCase;

/** Без MODX: PDO на SQLite сообщает об ошибках так же. «Чужой код» — каталог миграции не совпадает. */
final class SqlErrorWatchTest extends TestCase
{
    private const SEVERAL = 'SELECT 1; SELECT 2';

    private \PDO $pdo;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Нужен pdo_sqlite.');
        }
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    }

    private function watch(string $mode): SqlErrorWatch
    {
        return new SqlErrorWatch($this->pdo, $mode);
    }

    private function foreign(): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/config.php';
    }

    /** @return array<string, array{0: string}> */
    public function modes(): array
    {
        return ['direct' => [SqlErrorWatch::DIRECT], 'all' => [SqlErrorWatch::ALL]];
    }

    /** @dataProvider modes */
    public function testSeveralStatementsOfMigrationAreRefused(string $mode): void
    {
        $watch = $this->watch($mode);
        try {
            $watch->during(__FILE__, function (): void {
                $this->pdo->query(self::SEVERAL);
            });
            self::fail('Исключения нет');
        } catch (SqlError $e) {
            self::assertStringStartsWith('Несколько запросов в одном вызове', $e->getMessage());
            self::assertStringContainsString('(' . basename(__FILE__) . ':' . (__LINE__ - 5) . ')', $e->getMessage());
            self::assertSame($e, $watch->getFirstError());
        }
        self::assertSame([], $watch->getWarnings());
        self::assertSame(\PDOStatement::class, $this->pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS)[0]);
        self::assertSame(\PDO::ERRMODE_SILENT, $this->pdo->getAttribute(\PDO::ATTR_ERRMODE));
    }

    public function testSingleSilencedAndUnwatchedPass(): void
    {
        $watch = $this->watch(SqlErrorWatch::ALL);
        self::assertSame('1', $watch->during(__FILE__, function (): string {
            @$this->pdo->query(self::SEVERAL);
            $prepared = $this->pdo->prepare("SELECT ';' || ? /* ; */;");
            self::assertTrue($prepared->execute([1]));

            return (string)$this->pdo->query('SELECT 1')->fetchColumn();
        }));
        self::assertSame([], $watch->getWarnings());
        self::assertNull($watch->getFirstError());

        $off = $this->watch(SqlErrorWatch::OFF);
        self::assertSame(\PDOStatement::class, $off->during(__FILE__, function (): string {
            return get_class($this->pdo->query(self::SEVERAL));
        }));
    }

    public function testForeignCodeIsWarnedInDirectAndStoppedInAll(): void
    {
        $direct = $this->watch(SqlErrorWatch::DIRECT);
        error_clear_last();
        $direct->during($this->foreign(), function (): void {
            $this->pdo->query(self::SEVERAL);
            $this->pdo->exec('DELETE FROM nope');
        });
        self::assertNull(error_get_last(), 'PHP не должен показывать ту же ошибку вторым предупреждением.');
        self::assertCount(2, $direct->getWarnings());
        self::assertStringStartsWith('Несколько запросов', $direct->getWarnings()[0]);
        self::assertStringStartsWith('Ошибка SQL: SQLSTATE', $direct->getWarnings()[1]);
        self::assertNull($direct->getFirstError());

        foreach ([self::SEVERAL, 'SELECT * FROM nope'] as $sql) {
            $all = $this->watch(SqlErrorWatch::ALL);
            try {
                $all->during($this->foreign(), function () use ($sql): void {
                    $this->pdo->query($sql);
                });
                self::fail('Исключения нет: ' . $sql);
            } catch (SqlError $e) {
                self::assertSame([$e->getMessage()], $all->getWarnings());
            }
        }
    }

    /** Соединение само бросало исключения: чужой код на них рассчитывает. */
    public function testExceptionModeOfConnectionStopsForeignCode(): void
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $watch = $this->watch(SqlErrorWatch::DIRECT);
        try {
            $watch->during($this->foreign(), function (): void {
                $this->pdo->exec('DELETE FROM nope');
            });
            self::fail('Исключения нет');
        } catch (SqlError $e) {
            self::assertStringContainsString('nope', $e->getMessage());
        }
        self::assertSame(\PDO::ERRMODE_EXCEPTION, $this->pdo->getAttribute(\PDO::ATTR_ERRMODE));
    }

    public function testFirstOfTwoErrorsIsKept(): void
    {
        $watch = $this->watch(SqlErrorWatch::DIRECT);
        $watch->during(__FILE__, function (): void {
            foreach (['first', 'second'] as $table) {
                try {
                    $this->pdo->exec('DELETE FROM ' . $table);
                } catch (SqlError $e) {
                }
            }
        });
        self::assertStringContainsString('first', (string)$watch->getFirstError()->getMessage());

        $watch->during(__FILE__, static function (): void {
        });
        self::assertNull($watch->getFirstError());
    }

    /** Уровень без E_WARNING: на время миграции предупреждения нужны, после — всё как было. */
    public function testReportingLevelIsRestored(): void
    {
        $before = error_reporting(E_ERROR);
        try {
            $watch = $this->watch(SqlErrorWatch::DIRECT);
            $watch->during($this->foreign(), function (): void {
                self::assertSame(E_ERROR | E_WARNING, error_reporting());
                $this->pdo->exec('DELETE FROM nope');
            });
            self::assertSame(E_ERROR, error_reporting());
            self::assertCount(1, $watch->getWarnings());
        } finally {
            error_reporting($before);
        }
    }

    public function testUserErrorStopsTheMigration(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessageMatches('~^Ошибка PHP: беда \(' . preg_quote(basename(__FILE__), '~') . ':\d+\)$~u');
        $this->watch(SqlErrorWatch::DIRECT)->during(__FILE__, static function (): void {
            trigger_error('беда', E_USER_ERROR);
        });
    }

    /** Остальные сообщения PHP уходят прежнему обработчику, если площадка их показывала. */
    public function testOtherMessagesGoToPreviousHandler(): void
    {
        $seen = [];
        set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });
        $before = error_reporting(E_ALL & ~E_USER_NOTICE);
        try {
            $this->watch(SqlErrorWatch::DIRECT)->during(__FILE__, static function (): void {
                trigger_error('видно', E_USER_WARNING);
                trigger_error('скрыто', E_USER_NOTICE);
            });
        } finally {
            error_reporting($before);
            restore_error_handler();
        }
        self::assertSame(['видно'], $seen);
    }

    public function testOwnStatementClassIsLeftAlone(): void
    {
        $own = get_class(new class extends \PDOStatement {
        });
        $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [$own]);
        $watch = $this->watch(SqlErrorWatch::DIRECT);
        self::assertSame($own, $watch->during(__FILE__, function (): string {
            return get_class($this->pdo->query('SELECT 1'));
        }));
        self::assertSame(
            ['Соединение MODX постоянное или со своим классом запросов: несколько запросов в одном вызове'
                . ' раннер не заметит — отправляйте их по одному.'],
            $watch->getWarnings()
        );
        self::assertSame($own, $this->pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS)[0]);
    }

    public function testReplacedStatementClassIsReported(): void
    {
        $watch = $this->watch(SqlErrorWatch::DIRECT);
        $watch->during(__FILE__, function (): void {
            $this->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        });
        self::assertStringStartsWith('Во время миграции изменены: класс запросов PDO.', $watch->getWarnings()[0]);
    }
}
