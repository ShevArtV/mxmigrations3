<?php

namespace MxMigrations\Tests\Unit\Config;

use MxMigrations\Config\JournalName;
use MxMigrations\Config\ProjectConfig;
use PHPUnit\Framework\TestCase;

final class ConfigErrorsTest extends TestCase
{
    private const BASE = ['id' => 'site', 'migrations_path' => 'migrations'];

    public function testUnknownKeyIsReportedWithNearestName(): void
    {
        $config = new ProjectConfig(self::BASE + [
            'sql_error' => 'all', 'check-user' => false, 'zzz' => 1,
            'models' => ['shop' => ['schema_path' => 'a', 'model_path' => 'b', 'overlai' => true]],
        ], '/site');

        $warnings = $config->getWarnings();
        self::assertCount(4, $warnings);
        self::assertStringContainsString('sql_error не действует, похоже на sql_errors.', $warnings[0]);
        self::assertStringContainsString('check-user не действует, похоже на check_user.', $warnings[1]);
        self::assertStringEndsWith('zzz не действует.', $warnings[2]);
        self::assertStringContainsString('models.shop.overlai не действует, похоже на overlay.', $warnings[3]);
    }

    public function testDocumentedKeysAreKnown(): void
    {
        $data = require dirname(__DIR__, 3) . '/core/components/mxmigrations/docs/config.example.php';
        unset($data['sql_errors_paths']);

        self::assertSame([], (new ProjectConfig($data, '/site'))->getWarnings());
    }

    /**
     * @dataProvider broken
     *
     * @param array<string, mixed> $data
     */
    public function testMistakeNamesTheKey(array $data, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        new ProjectConfig($data, '/site');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function broken(): array
    {
        return [
            'нет id' => [['migrations_path' => 'm'], 'Не задан id'],
            'нет каталога' => [['id' => 'site'], 'migrations_path'],
            'id не строка' => [['id' => ['site']] + self::BASE, 'id в конфиге — строка'],
            'модель без схемы' => [self::BASE + ['models' => ['shop' => ['model_path' => 'b']]], 'models.shop.schema_path'],
        ];
    }

    public function testJournalNameLimitCountsPrefix(): void
    {
        $core = sys_get_temp_dir() . '/mxm-core-' . bin2hex(random_bytes(4));
        mkdir($core . '/config', 0775, true);
        file_put_contents($core . '/config/config.inc.php', "<?php\n\$table_prefix = 'modx_';\n");
        try {
            JournalName::assertFits(str_repeat('a', 48), $core);
            JournalName::assertFits(str_repeat('a', 53), '/nope');
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('49 симв. при пределе 48');
            JournalName::assertFits(str_repeat('a', 49), $core);
        } finally {
            exec('rm -rf ' . escapeshellarg($core));
        }
    }
}
