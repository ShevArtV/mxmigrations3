<?php

namespace MxMigrations\Tests\Integration;

/** Сборка классов модели и таблицы по схеме. */
final class ModelBuildTest extends CliTestCase
{
    private const NAMED = '<?xml version="1.0"?><model package="Mxmt\\Model" baseClass="xPDO\\Om\\xPDOObject" platform="mysql" version="3.0">'
        . '<object class="%s" table="mxmt_named" extends="xPDO\\Om\\xPDOSimpleObject"/></model>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->config['models'] = ['mxmt' => ['schema_path' => $this->dir . '/mxmt.xml', 'model_path' => $this->dir . '/src/Model']];
        mkdir($this->dir . '/src/Model', 0775, true);
        $this->schema(['Item' => 'mxmt_items', 'Old' => 'mxmt_olds']);
        $this->assertCode(0, $this->mx('model:build', '--apply'));
        self::assertFileExists($this->path('Old.php'));
    }

    public function testOnlyClassesRemovedFromSchemaDisappear(): void
    {
        file_put_contents($this->path('Custom.php'), '<?php // свой');
        $this->schema(['Item' => 'mxmt_items']);

        $this->assertCode(0, $this->mx('model:build'));
        self::assertFileExists($this->path('Old.php'));

        $this->assertCode(0, $this->mx('model:build', '--apply'));

        self::assertFileDoesNotExist($this->path('Old.php'));
        self::assertFileExists($this->path('Item.php'));
        self::assertFileExists($this->path('Custom.php'));
        self::assertSame([], glob($this->dir . '/src/Model/*/*.mxm-*'));
    }

    /** @dataProvider unusableSchemas */
    public function testUnusableSchemaChangesNothing(string $schema): void
    {
        file_put_contents($this->dir . '/mxmt.xml', $schema);
        $before = $this->snapshot();

        $result = $this->mx('model:build', '--apply');

        self::assertNotSame(0, $result[0], $result[1]);
        self::assertSame($before, $this->snapshot());
    }

    /** @return array<string, array{0: string}> */
    public static function unusableSchemas(): array
    {
        return [
            'без объектов' => ['<?xml version="1.0"?><model package="Mxmt\\Model" baseClass="xPDO\\Om\\xPDOObject" platform="mysql" version="3.0"/>'],
            'имя класса с путём' => [str_replace('%s', '../Escaped', self::NAMED)],
            'имя класса с кодом' => [str_replace('%s', 'A{}', self::NAMED)],
            'имя таблицы с кавычкой' => [str_replace('mxmt_named', 'mxmt`named', str_replace('%s', 'Named', self::NAMED))],
            'битый XML' => ['<?xml version="1.0"?><model package="Mxmt\\Model"><object'],
        ];
    }

    public function testLinkedFileIsNotOverwritten(): void
    {
        $outside = $this->dir . '/outside.php';
        file_put_contents($outside, 'чужое');
        unlink($this->path('Item.php'));
        symlink($outside, $this->path('Item.php'));

        $result = $this->mx('model:build', '--apply');

        self::assertNotSame(0, $result[0], $result[1]);
        self::assertSame('чужое', file_get_contents($outside));
    }

    public function testCreateTablesRecipe(): void
    {
        $new = ['new', 'tables', '--recipe=create-tables', '--package=Mxmt\\Model', '--namespace-prefix=Mxmt\\',
            '--model-path=' . $this->dir . '/src/', '--apply'];
        $this->assertCode(0, $this->mx(...array_merge($new, ['--classes=Mxmt\\Model\\Item,Mxmt\\Model\\Old'])));

        $this->assertCode(0, $this->mx('up'));

        self::assertTrue($this->hasTable('mxmt_items'));
        self::assertTrue($this->hasTable('mxmt_olds'));
    }

    /** @param array<string, string> $objects класс => таблица */
    private function schema(array $objects): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<model package="Mxmt\\Model" baseClass="xPDO\\Om\\xPDOObject" platform="mysql" defaultEngine="InnoDB" version="3.0">';
        foreach ($objects as $class => $table) {
            $xml .= '<object class="' . $class . '" table="' . $table . '" extends="xPDO\\Om\\xPDOSimpleObject">'
                . '<field key="name" dbtype="varchar" precision="50" phptype="string" null="false" default=""/></object>';
        }
        file_put_contents($this->dir . '/mxmt.xml', $xml . '</model>');
    }

    private function path(string $file): string
    {
        return $this->dir . '/src/Model/mysql/' . $file;
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        foreach (array_merge((array)glob($this->dir . '/src/Model/*.php'), (array)glob($this->path('*'))) as $path) {
            $files[$path] = (string)md5_file($path);
        }

        return $files;
    }
}
