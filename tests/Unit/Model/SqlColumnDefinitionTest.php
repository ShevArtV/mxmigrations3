<?php

namespace MxMigrations\Tests\Unit\Model;

use MxMigrations\Model\SqlColumnDefinition;
use MxMigrations\Model\SqlFieldDefinition;
use PHPUnit\Framework\TestCase;

final class SqlColumnDefinitionTest extends TestCase
{
    /**
     * @dataProvider definitions
     *
     * @param array<string, string> $expected
     */
    public function testNewColumnGetsOnlyWhatIsNamed(string $sql, array $expected): void
    {
        self::assertEquals($expected, (new SqlFieldDefinition())->merge([], new SqlColumnDefinition($sql), true));
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function definitions(): array
    {
        $string = ['dbtype' => 'varchar', 'precision' => '20', 'phptype' => 'string', 'null' => 'true'];

        return [
            'слова в комментарии' => ["VARCHAR(20) COMMENT 'это not null default 9 auto_increment'", $string],
            'слова в значении' => ["VARCHAR(20) DEFAULT 'not null'", ['default' => 'not null'] + $string],
            'удвоенная кавычка' => ["VARCHAR(20) DEFAULT 'it''s' NOT NULL", ['default' => "it's", 'null' => 'false'] + $string],
            'обратная черта' => ["VARCHAR(20) DEFAULT 'a\\' not null' COMMENT \"x\"", ['default' => "a' not null"] + $string],
            'пустая строка' => ["varchar(20) not null default ''", ['default' => '', 'null' => 'false'] + $string],
            'NULL' => ['VARCHAR(20) DEFAULT NULL', $string],
            'NULL при NOT NULL' => ['VARCHAR(20) NOT NULL DEFAULT NULL', ['null' => 'false'] + $string],
            'перечисление' => ["ENUM('a)','not null') NOT NULL", ['dbtype' => 'enum', 'precision' => "'a)','not null'", 'phptype' => 'string', 'null' => 'false']],
            'выражение' => ['CHAR(36) DEFAULT (lower(uuid())) NOT NULL', ['dbtype' => 'char', 'precision' => '36', 'phptype' => 'string', 'null' => 'false']],
            'беззнаковый' => ['int(10)unsigned NOT NULL DEFAULT -1', ['dbtype' => 'int', 'precision' => '10', 'attributes' => 'unsigned', 'phptype' => 'integer', 'null' => 'false', 'default' => '-1']],
            'логический' => ['BOOL NOT NULL DEFAULT TRUE', ['dbtype' => 'tinyint', 'precision' => '1', 'phptype' => 'boolean', 'null' => 'false', 'default' => '1']],
            'два слова' => ['DOUBLE PRECISION UNSIGNED', ['dbtype' => 'double', 'phptype' => 'float', 'null' => 'true', 'attributes' => 'unsigned']],
            'дробный' => ['NUMERIC(10, 2) DEFAULT .5', ['dbtype' => 'decimal', 'precision' => '10, 2', 'phptype' => 'float', 'null' => 'true', 'default' => '.5']],
            'время' => ['DATETIME DEFAULT NOW() ON UPDATE CURRENT_TIMESTAMP()', ['dbtype' => 'datetime', 'phptype' => 'datetime', 'null' => 'true', 'default' => 'CURRENT_TIMESTAMP', 'extra' => 'ON UPDATE CURRENT_TIMESTAMP']],
            'биты' => ["BIT(4) DEFAULT b'101'", ['dbtype' => 'bit', 'precision' => '4', 'phptype' => 'bit', 'null' => 'true', 'default' => '5']],
            'счётчик' => ['INT NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST', ['dbtype' => 'int', 'phptype' => 'integer', 'null' => 'false', 'generated' => 'native', 'index' => 'pk']],
            'ссылка' => ['INT REFERENCES t(id) ON UPDATE CASCADE', ['dbtype' => 'int', 'phptype' => 'integer', 'null' => 'true']],
        ];
    }

    /**
     * @dataProvider phpTypes
     */
    public function testPhpTypeStaysWhileItFits(string $dbtype, string $phptype, string $sql, string $expected): void
    {
        $field = (new SqlFieldDefinition())->merge(['dbtype' => $dbtype, 'phptype' => $phptype], new SqlColumnDefinition($sql), false);

        self::assertSame($expected, $field['phptype']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function phpTypes(): array
    {
        return [
            'json' => ['text', 'json', 'MEDIUMTEXT', 'json'],
            'json в JSON' => ['text', 'json', 'JSON', 'json'],
            'array в число' => ['text', 'array', 'INT', 'integer'],
            'флаг' => ['tinyint', 'boolean', 'TINYINT(1)', 'boolean'],
            'флаг стал числом' => ['tinyint', 'boolean', 'INT', 'integer'],
            'число стало строкой' => ['int', 'integer', 'VARCHAR(20)', 'string'],
            'строка стала числом' => ['varchar', 'string', 'DECIMAL(10,2)', 'float'],
            'число дробным' => ['int', 'integer', 'DECIMAL(10,2)', 'float'],
            'время в числе' => ['int', 'timestamp', 'BIGINT', 'timestamp'],
            'время строкой' => ['int', 'timestamp', 'VARCHAR(20)', 'string'],
            'дата и время' => ['datetime', 'datetime', 'TIMESTAMP', 'datetime'],
            'дата' => ['datetime', 'datetime', 'DATE', 'date'],
        ];
    }

    public function testCustomAttributesStay(): void
    {
        $field = ['key' => 'n', 'dbtype' => 'int', 'precision' => '10', 'attributes' => 'unsigned', 'phptype' => 'integer', 'null' => 'false',
            'default' => '0', 'index' => 'index', 'extra' => 'on update current_timestamp', 'my' => 'x', 'comment' => 'c', 'generated' => 'native'];
        $merge = new SqlFieldDefinition();

        self::assertEquals(['key' => 'n', 'dbtype' => 'bigint', 'attributes' => 'unsigned', 'phptype' => 'integer', 'null' => 'false',
            'default' => '0', 'index' => 'index', 'my' => 'x', 'comment' => 'c', 'generated' => 'native'],
            $merge->merge($field, new SqlColumnDefinition('BIGINT'), false));
        self::assertEquals(['key' => 'n', 'dbtype' => 'varchar', 'precision' => '9', 'phptype' => 'string', 'null' => 'false',
            'default' => '0', 'index' => 'index', 'my' => 'x', 'comment' => 'c'], $merge->merge($field, new SqlColumnDefinition('VARCHAR(9)'), false));
        self::assertArrayNotHasKey('attributes', $merge->merge($field, new SqlColumnDefinition('BIGINT SIGNED'), false));
    }

    /**
     * @dataProvider broken
     */
    public function testBrokenDefinitionIsRefused(string $sql): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqlColumnDefinition($sql);
    }

    /** @return array<int, array{0: string}> */
    public static function broken(): array
    {
        return [["INT COMMENT 'x"], ['INT(10'], ['INT)'], ['INT, ADD COLUMN x INT'], ['(1)'], ['INT DEFAULT']];
    }
}
