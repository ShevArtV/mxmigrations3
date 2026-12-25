<?php

namespace MxMigrations\Tests\Unit\Platform;

use MxMigrations\Platform\Pdo\SqlStatements;
use PHPUnit\Framework\TestCase;

final class SqlStatementsTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public function single(): array
    {
        return array_map(static function (string $sql): array {
            return [$sql];
        }, [
            'без точки с запятой' => 'SELECT 1',
            'в конце' => 'SELECT 1;',
            'несколько в конце' => "SELECT 1; ;\n\t; ",
            'в начале' => '; SELECT 1',
            'в значении' => "UPDATE t SET a = 'x; DROP y'",
            'в двойных кавычках' => 'UPDATE t SET a = "x; DROP y"',
            'в имени' => 'SELECT `a;b` FROM t',
            'удвоенная кавычка' => "SELECT 'it''s; ok'",
            'экранированная кавычка' => "SELECT 'it\\'s; ok'",
            'обратная черта в конце значения' => "SELECT 'a\\\\', 'b; c'",
            'обратная черта в имени' => 'SELECT `a\\`, `b;c` FROM t',
            'незакрытая кавычка' => "SELECT 'a; b",
            'незакрытая после черты' => "SELECT 'a; b\\",
            'комментарий' => 'SELECT 1 /* a; b */ + 1',
            'комментарий после' => 'SELECT 1; /* конец */',
            'незакрытый комментарий' => 'SELECT 1; /* конец',
            'две черты' => "SELECT 1; -- a; b",
            'две черты и перевод строки' => "SELECT 1 -- a; b\n + 1",
            'только две черты' => 'SELECT 1; --',
            'решётка' => "SELECT 1 # a; b\n + 1",
            'процедура' => 'CREATE PROCEDURE p() BEGIN SELECT 1; SELECT 2; END',
            'процедура с точкой' => 'CREATE PROCEDURE p() BEGIN SELECT 1; SELECT 2; END;',
            'имя тела с меткой' => 'CREATE PROCEDURE p() BEGIN BEGIN SELECT 1; END; SELECT 2; END',
            'функция от имени' => 'CREATE DEFINER = `a`@`b` FUNCTION f() RETURNS INT BEGIN DECLARE x INT; SET x = 1; RETURN x; END',
            'триггер' => 'create trigger t before insert on a for each row begin set new.a = 1; set new.b = 2; end',
            'событие' => 'CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO BEGIN DELETE FROM a; DELETE FROM b; END',
            'условие в теле' => 'CREATE PROCEDURE p() BEGIN IF 1 THEN SELECT 1; END IF; SELECT 2; END',
            'цикл в теле' => 'CREATE PROCEDURE p() BEGIN WHILE 0 DO SELECT 1; END WHILE; SELECT 2; END',
            'выбор в теле' => 'CREATE PROCEDURE p() BEGIN CASE 1 WHEN 1 THEN SELECT 1; END CASE; SELECT 2; END',
            'выбор в выражении' => 'CREATE PROCEDURE p() BEGIN SELECT CASE 1 WHEN 1 THEN 2 END; SELECT 2; END',
            'процедура из условия' => 'CREATE PROCEDURE p() IF 1 THEN SELECT 1; SELECT 2; END IF',
            'блок MariaDB' => 'BEGIN NOT ATOMIC SELECT 1; SELECT 2; END',
            'условие MariaDB' => 'IF 1 THEN SELECT 1; SELECT 2; END IF',
            'изменение события' => 'ALTER EVENT e DO BEGIN DELETE FROM a; DELETE FROM b; END',
            'процедура после комментария' => "/* a */\n CREATE PROCEDURE p() BEGIN SELECT 1; SELECT 2; END",
        ]);
    }

    /** @dataProvider single */
    public function testSingleStatement(string $sql): void
    {
        self::assertFalse(SqlStatements::isMultiple($sql));
    }

    /** @return array<string, array{0: string}> */
    public function multiple(): array
    {
        return array_map(static function (string $sql): array {
            return [$sql];
        }, [
            'два' => 'SELECT 1; SELECT 2',
            'слитно' => 'SELECT 1;SELECT 2',
            'пустой между ними' => 'SELECT 1; ; SELECT 2',
            'после значения' => "UPDATE t SET a = 'x;'; DELETE FROM t",
            'после черты в значении' => "SELECT 'a\\\\'; SELECT 2",
            'после имени с чертой' => 'SELECT `a\\`; SELECT 2',
            'после комментария' => 'SELECT 1; /* a */ SELECT 2',
            'после строчного комментария' => "SELECT 1; -- a\nSELECT 2",
            'после решётки' => "SELECT 1; # a\nSELECT 2",
            'две черты без пробела' => 'SELECT 1--1; SELECT 2',
            'деление и умножение' => 'SELECT 4/2*3-1; SELECT 2',
            'выполняемый комментарий' => 'SELECT 1; /*!40101 SELECT 2 */',
            'выполняемый комментарий MariaDB' => 'SELECT 1; /*M!100100 SELECT 2 */',
            'начинается точкой с запятой' => '; SELECT 1; SELECT 2',
            'таблица с триггером в имени поля' => 'CREATE TABLE t (event INT); DROP TABLE a',
            'изменение таблицы' => 'ALTER TABLE t ADD a INT; UPDATE event SET a = 1',
            'после процедуры' => 'CREATE PROCEDURE p() BEGIN SELECT 1; END; DROP TABLE a',
            'после простой процедуры' => 'CREATE PROCEDURE p() SELECT 1; DROP TABLE a',
            'после процедуры из условия' => 'CREATE PROCEDURE p() IF 1 THEN SELECT 1; END IF; DROP TABLE a',
            'после условия MariaDB' => 'IF 1 THEN SELECT 1; END IF; DROP TABLE a',
            'транзакция' => 'BEGIN; UPDATE t SET a = 1; COMMIT',
        ]);
    }

    /** @dataProvider multiple */
    public function testSeveralStatements(string $sql): void
    {
        self::assertTrue(SqlStatements::isMultiple($sql));
    }

    /** В режиме NO_BACKSLASH_ESCAPES черта — обычный знак, и кавычка после неё закрывает значение. */
    public function testBackslashDependsOnServerMode(): void
    {
        self::assertTrue(SqlStatements::isMultiple("SELECT 'a\\'; SELECT 2", false));
        self::assertFalse(SqlStatements::isMultiple("SELECT 'a\\'; SELECT 2", true));
    }

    /** Значения в мегабайты: предел шагов PCRE не должен прятать второй запрос. */
    public function testHugeValue(): void
    {
        /* Своё значение: прежние вызовы могли уже оставить чужой предел. */
        $limit = '900000';
        $previous = (string)ini_set('pcre.backtrack_limit', $limit);
        $sql = "INSERT INTO t VALUES ('" . str_repeat("a\\'b;", 1100000) . "')";

        self::assertFalse(SqlStatements::isMultiple($sql));
        self::assertTrue(SqlStatements::isMultiple($sql . '; DO 1'));
        $left = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', $previous);
        self::assertSame($limit, $left);
    }
}
