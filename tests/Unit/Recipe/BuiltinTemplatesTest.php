<?php

/**
 * Тесты шаблонов миграций (#2608-40).
 *
 * Главное, что проверяется: сгенерированный файл — валидный PHP, возвращающий
 * callable нужной сигнатуры. Ошибка в шаблоне иначе всплыла бы только в момент
 * применения миграции на сервере.
 */

namespace MxMigrations\Tests\Unit\Recipe;

use PHPUnit\Framework\TestCase;
use MxMigrations\Recipe\BuiltinTemplates;

class BuiltinTemplatesTest extends TestCase
{
    /** @var array<int, string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->written = [];
    }

    /**
     * @dataProvider recipes
     *
     * @param array<string, mixed> $params
     */
    public function testEveryRecipeProducesValidPhp(string $recipe, array $params): void
    {
        $body = (new BuiltinTemplates())->render($recipe, '20260807_1030__example.php', $params);

        $this->assertSyntaxValid($body, $recipe);
        $this->assertStringContainsString('эталон структуры базы проекта', $body);
    }

    public function testListsIgnoreSpacesAndEmptyItems(): void
    {
        $body = (new BuiltinTemplates())->render('drop-settings', 'x.php', ['keys' => ' a , ,b,a,']);

        self::assertStringContainsString("[\n        'a',\n        'b',\n    ]", $body);
    }

    /**
     * @testWith ["int  not null", "int not null"]
     *           ["timestamp", "timestamp NULL"]
     *           ["varchar(10) null after id", "varchar(10) null after id"]
     */
    public function testColumnDefinitionIsWrittenWithoutExtraSpaces(string $type, string $expected): void
    {
        $body = (new BuiltinTemplates())->render('add-column', 'x.php', ['table' => 't', 'column' => 'c', 'type' => $type]);

        self::assertStringContainsString('$definition = ' . var_export($expected, true) . ';', $body);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public function recipes(): array
    {
        return [
            'empty' => ['empty', []],
            'drop-settings' => ['drop-settings', ['keys' => 'warehouse_handler,show_dap_warning']],
            'drop-settings контекстные' => ['drop-settings', [
                'keys' => 'a',
                'class' => '\\MODX\\Revolution\\modContextSetting',
            ]],
            'drop-tables' => ['drop-tables', ['tables' => 'sleepandglow_remains']],
            'drop-elements' => ['drop-elements', [
                'names' => 'OldPlugin',
                'class' => '\\MODX\\Revolution\\modPlugin',
            ]],
            'add-column' => ['add-column', [
                'table' => 'sleepandglow_reviews',
                'column' => 'is_pinned',
                'type' => 'TINYINT(1) NOT NULL DEFAULT 0',
            ]],
            'modify-column' => ['modify-column', [
                'table' => 'sleepandglow_delivery_countries',
                'column' => 'phone_code',
                'type' => 'VARCHAR(10) NULL DEFAULT NULL',
            ]],
            'drop-column' => ['drop-column', ['table' => 'sleepandglow_reviews', 'column' => 'old_flag']],
            'add-index' => ['add-index', [
                'table' => 'site_content',
                'name' => 'idx_product_filter',
                'columns' => 'class_key,context_key,published',
            ]],
            'add-index уникальный' => ['add-index', [
                'table' => 'sleepandglow_warehouses',
                'name' => 'code',
                'columns' => 'code',
                'unique' => true,
            ]],
            'drop-index' => ['drop-index', ['table' => 'site_content', 'name' => 'idx_product_filter']],
            'create-tables' => ['create-tables', [
                'package' => 'Example\\Model',
                'model-path' => '/var/www/core/components/example/src/',
                'namespace-prefix' => 'Example\\',
                'classes' => 'Example\\Model\\Review,Example\\Model\\Warehouse',
            ]],
        ];
    }

    /** Тело возвращает именно callable — раннер вызывает его с $modx. */
    public function testRenderedMigrationReturnsCallable(): void
    {
        $body = (new BuiltinTemplates())->render('empty', '20260807_1030__example.php');
        $path = $this->write($body);

        $migration = require $path;

        $this->assertIsCallable($migration);
    }

    public function testModx3RecipesUseNamespacedApi(): void
    {
        $templates = new BuiltinTemplates();
        $settings = $templates->render('drop-settings', '20260807_1030__settings.php', ['keys' => 'old']);
        $tables = $templates->render('create-tables', '20260807_1031__tables.php', [
            'package' => 'Example\\Model',
            'model-path' => '/var/www/core/components/example/src/',
            'namespace-prefix' => 'Example\\',
            'classes' => 'Example\\Model\\Review',
        ]);

        $this->assertStringContainsString('\\MODX\\Revolution\\modX $modx', $settings);
        $this->assertStringContainsString(var_export('\\MODX\\Revolution\\modSystemSetting', true), $settings);
        $this->assertStringContainsString('getCacheManager()->refresh()', $settings);
        $this->assertStringContainsString('addPackage($package, $modelPath, null, $namespacePrefix)', $tables);
    }

    /** Прежние свойства, о которых новое определение молчит, миграция обязана перенести. */
    public function testModifyColumnListsPropertiesToKeep(): void
    {
        $keep = function (string $type): array {
            $body = (new BuiltinTemplates())->render('modify-column', 'x', ['table' => 't', 'column' => 'c', 'type' => $type]);
            preg_match('~\$keep = (\[.*?\]);~s', $body, $match);

            return eval('return ' . $match[1] . ';');
        };

        self::assertSame(['unsigned', 'null', 'default', 'auto_increment', 'comment'], $keep('BIGINT'));
        self::assertSame(['unsigned', 'auto_increment', 'comment'], $keep('INT NOT NULL DEFAULT 0'));
        self::assertSame(['null', 'comment', 'charset'], $keep('VARCHAR(10) DEFAULT NULL'));
        self::assertSame(['null', 'default', 'on update', 'comment'], $keep('DATETIME'));
        self::assertSame(['null', 'comment', 'charset'], $keep('TEXT'), 'у TEXT значения по умолчанию нет');
        self::assertContains('comment', $keep("VARCHAR(20) DEFAULT 'comment'"), 'слово внутри значения — не свойство');
    }

    /**
     * @dataProvider badNames
     *
     * @param array<string, mixed> $params
     */
    public function testNamesOutsideLatinDigitsUnderscoreAreRejected(string $recipe, array $params): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('~Недопустимое имя~');

        (new BuiltinTemplates())->render($recipe, 'x', $params);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public function badNames(): array
    {
        return [
            'таблица' => ['drop-column', ['table' => 'a`b', 'column' => 'c']],
            'колонка' => ['drop-column', ['table' => 'a', 'column' => "c\n"  . 'd']],
            'индекс' => ['drop-index', ['table' => 'a', 'name' => 'i-1']],
            'колонка индекса' => ['add-index', ['table' => 'a', 'name' => 'i', 'columns' => 'a b(10)']],
            'список таблиц' => ['drop-tables', ['tables' => 'a,b;c']],
            'класс' => ['drop-elements', ['names' => 'a', 'class' => 'mod Plugin']],
        ];
    }

    /** Текст описания не закрывает докблок и не становится аннотацией. */
    public function testPurposeStaysInsideComment(): void
    {
        $body = (new BuiltinTemplates())->render('empty', 'x.php', [
            'purpose' => "первая */ echo 1; /*\n@depends 20260101_0000__no.php",
        ]);

        $this->assertSyntaxValid($body, 'empty');
        self::assertStringNotContainsString('@depends', $body);
        $comments = array_filter(token_get_all($body), static function ($token): bool {
            return is_array($token) && $token[0] === T_DOC_COMMENT;
        });
        self::assertStringContainsString('echo 1;', (string)reset($comments)[1]);
    }

    /** Имя элемента ищется в том поле, где оно хранится. */
    public function testElementNameFieldDependsOnClass(): void
    {
        $templates = new BuiltinTemplates();
        $field = ['modTemplate' => 'templatename', 'modCategory' => 'category', 'modChunk' => 'name', 'modMenu' => 'text'];
        foreach ($field as $class => $name) {
            $body = $templates->render('drop-elements', 'x', ['names' => 'a', 'class' => 'MODX\\Revolution\\' . $class]);
            self::assertStringContainsString("\$field = '" . $name . "'", $body);
        }
    }

    public function testUniqueFlagIsStrict(): void
    {
        $params = ['table' => 't', 'name' => 'i', 'columns' => 'a,b(20)'];
        $templates = new BuiltinTemplates();

        self::assertStringNotContainsString('ADD UNIQUE', $templates->render('add-index', 'x', $params + ['unique' => 'false']));
        self::assertStringContainsString("['a' => 0, 'b' => 20]", $templates->render('add-index', 'x', $params));
        $this->expectException(\InvalidArgumentException::class);
        $templates->render('add-index', 'x', $params + ['unique' => 'нет']);
    }

    /** У уникального индекса перед созданием ищутся дубликаты. */
    public function testUniqueIndexChecksDuplicatesFirst(): void
    {
        $params = ['table' => 'sleepandglow_warehouses', 'name' => 'code', 'columns' => 'code'];
        $templates = new BuiltinTemplates();

        $plain = $templates->render('add-index', '20260807_1030__a.php', $params);
        $unique = $templates->render('add-index', '20260807_1030__b.php', $params + ['unique' => true]);

        $this->assertStringNotContainsString('дубликат', $plain);
        $this->assertStringContainsString('ADD UNIQUE INDEX', $unique);
        $this->assertStringContainsString('HAVING COUNT(*) > 1', $unique);
    }

    public function testUnknownRecipeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new BuiltinTemplates())->render('drop-database', '20260807_1030__example.php');
    }

    public function testRecipeWithoutRequiredParamsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('~--keys~');

        (new BuiltinTemplates())->render('drop-settings', '20260807_1030__example.php');
    }

    private function assertSyntaxValid(string $body, string $recipe): void
    {
        $path = $this->write($body);
        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);

        $this->assertSame(0, $code, "Рецепт «{$recipe}» дал невалидный PHP: " . implode("\n", $output));
    }

    private function write(string $body): string
    {
        $path = sys_get_temp_dir() . '/sg-template-' . uniqid('', true) . '.php';
        file_put_contents($path, $body);
        $this->written[] = $path;

        return $path;
    }
}
