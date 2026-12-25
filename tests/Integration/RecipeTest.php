<?php

namespace MxMigrations\Tests\Integration;

/** Рецепты: миграция создаётся командой `new` и выполняется на живой базе. */
final class RecipeTest extends CliTestCase
{
    private const TABLE = 'mxmt_things';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('CREATE TABLE `' . $this->prefix . self::TABLE . '` ('
            . "id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'x' COMMENT 'имя, NOT NULL'"
            . ', stamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) DEFAULT CHARSET=utf8mb4');
    }

    public function testModifyColumnNoticesEveryDifference(): void
    {
        $this->recipe('modify-column', ['column' => 'name', 'type' => "VARCHAR(20) NULL DEFAULT 'zz'"]);

        $column = $this->column('name');
        self::assertSame(['YES', 'zz'], [$column['Null'], $column['Default']]);
    }

    /** @dataProvider keptProperties */
    public function testModifyColumnKeepsWhatDefinitionOmits(string $column, string $type, array $expected): void
    {
        $this->recipe('modify-column', ['column' => $column, 'type' => $type]);

        $actual = $this->column($column);
        self::assertStringStartsWith(strtolower(strtok($type, '(')), $actual['Type']);
        self::assertSame($expected, array_intersect_key($actual, $expected));
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, string|null>}> */
    public static function keptProperties(): array
    {
        return [
            'счётчик' => ['id', 'BIGINT', ['Null' => 'NO', 'Extra' => 'auto_increment']],
            'строка' => ['name', 'VARCHAR(50)', [
                'Collation' => 'utf8mb4_bin', 'Null' => 'NO', 'Default' => 'x', 'Comment' => 'имя, NOT NULL',
            ]],
        ];
    }

    public function testModifyColumnRefusesToCutData(): void
    {
        $this->pdo->exec('INSERT INTO `' . $this->prefix . self::TABLE . "` (name) VALUES ('abcdefghij')");

        $this->recipe('modify-column', ['column' => 'name', 'type' => 'VARCHAR(5)'], 1);

        self::assertSame('varchar(20)', $this->column('name')['Type']);
        self::assertSame('abcdefghij', $this->pdo->query('SELECT name FROM `' . $this->prefix . self::TABLE . '`')->fetchColumn());
    }

    public function testModifyColumnRequiresColumn(): void
    {
        $this->recipe('modify-column', ['column' => 'nothing', 'type' => 'INT'], 1);
    }

    public function testAddColumnIsRepeatableButNotBlind(): void
    {
        $this->recipe('add-column', ['column' => 'flag', 'type' => 'TINYINT(1) NOT NULL DEFAULT 0']);
        $this->recipe('add-column', ['column' => 'flag', 'type' => 'TINYINT(1) NOT NULL DEFAULT 0']);
        $this->recipe('add-column', ['column' => 'flag', 'type' => "VARCHAR(9) NOT NULL DEFAULT ''"], 1);

        self::assertSame(['NO', '0'], [$this->column('flag')['Null'], $this->column('flag')['Default']]);
    }

    /** Проба осталась от прерванной миграции в том же соединении: рецепт начинает с чистой. */
    public function testLeftoverProbeDoesNotBreakRecipe(): void
    {
        $this->migration('20250101_0001__probe.php', '$modx->exec("CREATE TEMPORARY TABLE mxm_probe (z INT)");');
        $this->recipe('add-column', ['column' => 'flag', 'type' => 'VARCHAR(5) NULL']);

        self::assertSame('varchar(5)', $this->column('flag')['Type']);
    }

    public function testDropColumn(): void
    {
        $this->recipe('drop-column', ['column' => 'name']);

        self::assertNull($this->column('name'));
    }

    public function testIndexIsCreatedOnceAndDropped(): void
    {
        $this->recipe('add-index', ['name' => 'by_name', 'columns' => 'name,stamp']);
        $this->recipe('add-index', ['name' => 'by_name', 'columns' => 'name,stamp']);
        self::assertSame(['name', 'stamp'], $this->indexColumns('by_name'));

        $this->recipe('add-index', ['name' => 'by_name', 'columns' => 'stamp'], 1);

        $this->recipe('drop-index', ['name' => 'by_name']);
        self::assertSame([], $this->indexColumns('by_name'));
    }

    public function testDropTablesReportsNothingDropped(): void
    {
        $output = $this->recipe('drop-tables', ['tables' => 'mxmt_absent'], 0, false);
        self::assertStringContainsString('Не удалено ничего', $output);

        $this->recipe('drop-tables', ['tables' => $this->prefix . self::TABLE], 1, false);
        self::assertTrue($this->hasTable(self::TABLE));

        $this->recipe('drop-tables', ['tables' => self::TABLE], 0, false);
        self::assertFalse($this->hasTable(self::TABLE));
    }

    public function testDropSettingsRemovesAndWarns(): void
    {
        $this->pdo->exec('REPLACE INTO `' . $this->prefix . "system_settings` (`key`, value, xtype, namespace, area) VALUES ('mxmt_key', '1', 'textfield', 'core', '')");

        $output = $this->recipe('drop-settings', ['keys' => 'mxmt_key'], 0, false);
        self::assertStringContainsString('удалено записей — 1', $output);

        $output = $this->recipe('drop-settings', ['keys' => 'mxmt_key'], 0, false);
        self::assertStringContainsString('Не удалено ничего', $output);
    }

    public function testDropElementsUsesNameFieldOfTheClass(): void
    {
        $this->pdo->exec('INSERT INTO `' . $this->prefix . "site_templates` (templatename, description, content) VALUES ('mxmt_tpl', '', '')");

        $output = $this->recipe('drop-elements', ['class' => $this->templateClass(), 'names' => 'mxmt_tpl'], 0, false);
        self::assertStringContainsString('удалено записей — 1', $output);

        $this->recipe('drop-elements', ['class' => 'mxmtNoSuchClass', 'names' => 'a'], 1, false);
    }

    /**
     * @param array<string, string> $params
     *
     * @return string вывод прогона
     */
    private function recipe(string $recipe, array $params, int $code = 0, bool $withTable = true): string
    {
        static $number = 0;
        $slug = 'step' . (++$number);
        $arguments = ['new', $slug, '--recipe=' . $recipe, '--apply'];
        foreach ($withTable ? ['table' => self::TABLE] + $params : $params as $key => $value) {
            $arguments[] = '--' . $key . '=' . $value;
        }
        $this->assertCode(0, $this->mx(...$arguments));
        /* Метки одной минуты сортируются по слагу, поэтому неудачную попытку убираем сразу. */
        $result = $this->mx('up');
        $this->assertCode($code, $result);
        if ($code !== 0) {
            self::assertStringContainsString('[FAILED]', $result[1] . $result[2]);
            foreach ((array)glob($this->dir . '/migrations/*__' . $slug . '.php') as $path) {
                unlink($path);
            }
            $this->pdo->exec('DELETE FROM ' . $this->journal() . " WHERE status <> 'applied'");
        }

        return $result[1];
    }

    private function templateClass(): string
    {
        return class_exists('MxMigrations\Platform\Modx3\Site') ? 'MODX\Revolution\modTemplate' : 'modTemplate';
    }

    /** @return array<string, string|null>|null */
    private function column(string $name): ?array
    {
        return $this->pdo->query('SHOW FULL COLUMNS FROM `' . $this->prefix . self::TABLE . "` WHERE Field = '" . $name . "'")
            ->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<int, string> */
    private function indexColumns(string $name): array
    {
        return $this->pdo->query('SHOW INDEX FROM `' . $this->prefix . self::TABLE . "` WHERE Key_name = '" . $name . "'")
            ->fetchAll(\PDO::FETCH_COLUMN, 4);
    }
}
