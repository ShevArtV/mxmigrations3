<?php

namespace MxMigrations\Tests\Integration;

/**
 * После рецепта, `up` и `model:build` модель описывает то, что стало в базе.
 *
 * Сравниваются карта собранного класса и `SHOW FULL COLUMNS`, а не текст схемы.
 */
final class SchemaSyncTest extends CliTestCase
{
    /** Колонка: определение в базе, поле в схеме, новый тип, ожидаемый phptype. */
    private const COLUMNS = [
        'num_text' => ["INT NOT NULL DEFAULT 0", 'dbtype="int" precision="10" phptype="integer" null="false" default="0"', 'VARCHAR(20)', 'string'],
        'uns_big' => ["INT UNSIGNED NOT NULL DEFAULT 3 COMMENT 'c'", 'dbtype="int" attributes="unsigned" phptype="integer" null="false" default="3"', 'BIGINT', 'integer'],
        'uns_text' => ["INT UNSIGNED NULL", 'dbtype="int" precision="10" attributes="unsigned" phptype="integer" null="true"', 'VARCHAR(30)', 'string'],
        'uns_signed' => ["INT UNSIGNED NOT NULL", 'dbtype="int" attributes="unsigned" phptype="integer" null="false"', 'INT SIGNED', 'integer'],
        'str_wide' => ["VARCHAR(20) NOT NULL DEFAULT 'x'", 'dbtype="varchar" precision="20" phptype="string" null="false" default="x" index="index"', 'VARCHAR(60)', 'string'],
        'str_null' => ["VARCHAR(20) NOT NULL DEFAULT 'x'", 'dbtype="varchar" precision="20" phptype="string" null="false" default="x"', 'VARCHAR(20) NULL', 'string'],
        'str_must' => ["VARCHAR(20) NULL", 'dbtype="varchar" precision="20" phptype="string" null="true" default="NULL"', 'VARCHAR(20) NOT NULL', 'string'],
        'str_num' => ["VARCHAR(20) NOT NULL DEFAULT '7'", 'dbtype="varchar" precision="20" phptype="string" null="false" default="7"', 'DECIMAL(12,2)', 'float'],
        'str_text' => ["VARCHAR(20) NOT NULL DEFAULT ''", 'dbtype="varchar" precision="20" phptype="string" null="false" default=""', 'TEXT', 'string'],
        'json_wide' => ["TEXT NULL", 'dbtype="text" phptype="json" null="true"', 'MEDIUMTEXT', 'json'],
        'arr_must' => ["TEXT NULL", 'dbtype="text" phptype="array" null="true"', "MEDIUMTEXT NOT NULL", 'array'],
        'flag' => ["TINYINT(1) UNSIGNED NOT NULL DEFAULT 1", 'dbtype="tinyint" precision="1" attributes="unsigned" phptype="boolean" null="false" default="1"', 'TINYINT(1)', 'boolean'],
        'flag_num' => ["TINYINT(1) NOT NULL DEFAULT 1", 'dbtype="tinyint" precision="1" phptype="boolean" null="false" default="1"', 'INT', 'integer'],
        'note' => ["VARCHAR(20) NOT NULL DEFAULT 'x'", 'dbtype="varchar" precision="20" phptype="string" null="false" default="x"', "VARCHAR(40) COMMENT 'это null default 9 unsigned'", 'string'],
        'quoted' => ["VARCHAR(20) NULL COMMENT 'NOT NULL DEFAULT ''5'''", 'dbtype="varchar" precision="20" phptype="string" null="true"', "VARCHAR(40) DEFAULT 'it''s not null'", 'string'],
        'stamp' => ["DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP", 'dbtype="datetime" phptype="datetime" null="true" default="CURRENT_TIMESTAMP" extra="on update current_timestamp"', 'TIMESTAMP', 'datetime'],
        'day' => ["DATETIME NULL", 'dbtype="datetime" phptype="datetime" null="true"', 'DATE', 'date'],
        'floaty' => ["INT NOT NULL DEFAULT 5", 'dbtype="int" phptype="integer" null="false" default="5"', 'DECIMAL(10,2) UNSIGNED', 'float'],
    ];
    private const ADDED = [
        'n_flag' => ['BOOL NOT NULL DEFAULT TRUE', 'boolean'],
        'n_time' => ['TIMESTAMP', 'timestamp'],
        'n_auto' => ['DATETIME DEFAULT NOW() ON UPDATE NOW()', 'datetime'],
        'n_enum' => ["ENUM('a','not null') DEFAULT 'not null' COMMENT 'default 1' AFTER note", 'string'],
        /* Поле уже описано в схеме, а в базе колонки ещё нет. */
        'n_known' => ['VARCHAR(10)', 'json'],
    ];

    /** @return array<string, array{0: bool}> */
    public static function overlay(): array
    {
        return ['схема' => [false], 'наложение' => [true]];
    }

    /** @dataProvider overlay */
    public function testModelDescribesDatabaseAfterRecipes(bool $overlay): void
    {
        $table = $this->prefix . 'mxmt_sync';
        $sql = $fields = '';
        foreach (self::COLUMNS as $name => [$definition, $attributes]) {
            $sql .= ', `' . $name . '` ' . $definition;
            $fields .= '<field key="' . $name . '" ' . $attributes . ' my="' . $name . '"/>' . "\n";
        }
        $fields .= '<field key="n_known" dbtype="varchar" precision="99" phptype="json" null="false" default="q" my="n_known"/>'
            . '<index alias="str_must" name="str_must" primary="false" unique="false" type="BTREE">'
            . '<column key="str_must" length="" collation="A" null="true"/></index>';
        $this->pdo->exec('CREATE TABLE ' . $table . ' (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' . $sql
            . ', KEY str_must (str_must)) DEFAULT CHARSET=utf8mb4');
        $this->pdo->exec('INSERT INTO ' . $table . " (id, str_must, uns_signed, arr_must) VALUES (1, 'x', 1, 'a')");
        $this->useSchema($fields, $overlay);

        foreach (self::COLUMNS as $name => [, , $type]) {
            $this->recipe('modify-column', ['column' => $name, 'type' => $type]);
        }
        foreach (self::ADDED as $name => [$type]) {
            $this->recipe('add-column', ['column' => $name, 'type' => $type]);
        }
        $this->assertCode(0, $this->mx('up'));

        $model = $this->builtModel();
        $columns = array_column($model['columns'], null, 'Field');
        foreach (self::COLUMNS + self::ADDED as $name => $case) {
            $meta = $model['fields'][$name];
            self::assertSame($this->describeColumn($columns[$name]), $this->describeField($meta, $columns[$name]), $name);
            self::assertSame(end($case), $meta['phptype'], $name);
            if (isset(self::COLUMNS[$name]) || $name === 'n_known') {
                self::assertSame($name, $meta['my'], $name . ': свой атрибут потерян');
            }
        }
        self::assertSame('c', $columns['uns_big']['Comment']);
        self::assertSame("NOT NULL DEFAULT '5'", $columns['quoted']['Comment']);
        self::assertSame('index', $model['fields']['str_wide']['index']);
        self::assertFalse((bool)filter_var($model['indexes']['str_must']['columns']['str_must']['null'], FILTER_VALIDATE_BOOLEAN));
    }

    /** @dataProvider overlay */
    public function testIndexesFollowDatabase(bool $overlay): void
    {
        $table = $this->prefix . 'mxmt_sync';
        $this->pdo->exec('CREATE TABLE ' . $table . ' (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, a VARCHAR(200) NULL,'
            . ' b INT NOT NULL, c INT NOT NULL, KEY ab (a(20), b), KEY only_b (b))');
        $this->useSchema('<field key="a" dbtype="varchar" precision="200" phptype="string" null="true"/>'
            . '<field key="b" dbtype="int" phptype="integer" null="false"/><field key="c" dbtype="int" phptype="integer" null="false"/>'
            . '<index alias="ab" name="ab" primary="false" unique="false" type="BTREE"><column key="a" length="20" collation="A" null="true"/>'
            . '<column key="b" length="" collation="A" null="false"/></index>'
            . '<index alias="only_b" name="only_b" primary="false" unique="false" type="BTREE"><column key="b" length="" collation="A" null="false"/></index>', $overlay);

        $this->recipe('add-index', ['name' => 'part', 'columns' => 'a(50),c', 'unique' => 'no']);
        $this->recipe('add-index', ['name' => 'uni', 'columns' => 'c,id', 'unique' => 'true']);
        $this->recipe('drop-column', ['column' => 'b']);
        $this->assertCode(0, $this->mx('up'));

        $expected = [];
        foreach ($this->pdo->query('SHOW INDEX FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($row['Key_name'] !== 'PRIMARY') {
                $expected[$row['Key_name']][] = [$row['Column_name'], (int)$row['Sub_part'], $row['Null'] === 'YES', !$row['Non_unique']];
            }
        }
        $actual = [];
        foreach ($this->builtModel()['indexes'] as $name => $index) {
            foreach ($index['columns'] as $column => $options) {
                if ($name !== 'PRIMARY') {
                    $actual[$name][] = [$column, (int)$options['length'], filter_var($options['null'], FILTER_VALIDATE_BOOLEAN),
                        filter_var($index['unique'], FILTER_VALIDATE_BOOLEAN)];
                }
            }
        }
        ksort($expected);
        ksort($actual);
        self::assertSame(['ab', 'part', 'uni'], array_keys($expected));
        self::assertSame($expected, $actual);
    }

    public function testUnknownFieldAndKeysAreRefusedBeforeWriting(): void
    {
        $this->useSchema('<field key="a" dbtype="int" phptype="integer" null="false"/>', false);
        $schema = file_get_contents($this->dir . '/mxmt.xml');
        foreach ([
            ['modify-column', 'zzz', 'BIGINT', 'нет у объекта'],
            ['modify-column', 'a', 'INT UNIQUE', 'add-index'],
            ['add-column', 'b', "INT COMMENT 'x", 'кавычка'],
        ] as [$recipe, $column, $type, $message]) {
            $result = $this->mx('new', 'x', '--recipe=' . $recipe, '--table=mxmt_sync', '--column=' . $column, '--type=' . $type, '--apply');
            self::assertNotSame(0, $result[0], $type);
            self::assertStringContainsString($message, $result[1] . $result[2]);
        }
        self::assertSame([], glob($this->dir . '/migrations/*__x.php'));
        self::assertSame($schema, file_get_contents($this->dir . '/mxmt.xml'));
    }

    private function useSchema(string $fields, bool $overlay): void
    {
        $this->config['models'] = ['mxmt' => [
            'schema_path' => $this->dir . '/mxmt.xml', 'model_path' => $this->dir . '/src/Model', 'overlay' => $overlay,
        ]];
        mkdir($this->dir . '/src/Model', 0775, true);
        file_put_contents($this->dir . '/mxmt.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<model package="Mxmt\\Model" baseClass="xPDO\\Om\\xPDOObject" platform="mysql" defaultEngine="InnoDB" version="3.0">'
            . '<object class="Sync" table="mxmt_sync" extends="xPDO\\Om\\xPDOSimpleObject">' . $fields . '</object></model>');
    }

    /** @param array<string, string> $params */
    private function recipe(string $recipe, array $params): void
    {
        static $number = 100;
        $arguments = ['new', 'sync' . (++$number), '--recipe=' . $recipe, '--table=mxmt_sync', '--apply'];
        foreach ($params as $key => $value) {
            $arguments[] = '--' . $key . '=' . $value;
        }
        $this->assertCode(0, $this->mx(...$arguments));
    }

    /** @return array{fields: array<string, array<string, mixed>>, indexes: array<string, array<string, mixed>>, columns: array<int, array<string, mixed>>} */
    private function builtModel(): array
    {
        $this->assertCode(0, $this->mx('model:build', '--apply'));
        $file = $this->dir . '/model.json';
        $this->migration('20990101_0001__dump.php', '$modx->addPackage("Mxmt\\\\Model", ' . var_export($this->dir . '/src/', true) . ', null, "Mxmt\\\\");'
            . 'file_put_contents(' . var_export($file, true) . ', json_encode(["fields" => $modx->getFieldMeta("Mxmt\\\\Model\\\\Sync"),'
            . '"indexes" => $modx->getIndexMeta("Mxmt\\\\Model\\\\Sync"), "columns" => $modx->query("SHOW FULL COLUMNS FROM ' . $this->prefix
            . 'mxmt_sync")->fetchAll(PDO::FETCH_ASSOC)]));');
        $this->assertCode(0, $this->mx('up'));

        return json_decode((string)file_get_contents($file), true);
    }

    /** @return array<string, mixed> */
    private function describeColumn(array $column): array
    {
        preg_match('~^(\w+)(?:\((.*)\))?( unsigned)?~', $column['Type'], $match);

        return [
            'type' => $match[1],
            'precision' => $match[2] ?? '',
            'unsigned' => !empty($match[3]),
            'null' => $column['Null'] === 'YES',
            'default' => $this->value($column['Default']),
            'on update' => stripos($column['Extra'], 'on update') !== false,
        ];
    }

    /** @return array<string, mixed> */
    private function describeField(array $meta, array $column): array
    {
        $real = $this->describeColumn($column);

        return [
            'type' => $meta['dbtype'],
            'precision' => $this->isWidthHidden($meta, $real) ? $real['precision'] : (string)($meta['precision'] ?? ''),
            'unsigned' => stripos($meta['attributes'] ?? '', 'unsigned') !== false,
            'null' => filter_var($meta['null'], FILTER_VALIDATE_BOOLEAN),
            'default' => $this->value(isset($meta['default']) ? (string)$meta['default'] : null),
            'on update' => stripos(($meta['extra'] ?? '') . ($meta['attributes'] ?? ''), 'on update') !== false,
        ];
    }

    /** Ширину целых сервер приписывает сам, а MySQL 8.0.19 и новее — не показывает. */
    private function isWidthHidden(array $meta, array $real): bool
    {
        return strpos($meta['dbtype'], 'int') !== false && (!isset($meta['precision']) || $real['precision'] === '');
    }

    private function value(?string $value): ?string
    {
        if ($value === null || strcasecmp($value, 'null') === 0) {
            return null;
        }

        return is_numeric($value) ? (string)(float)$value : (preg_match('~^current_timestamp~i', $value) ? 'now' : $value);
    }
}
