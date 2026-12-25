<?php

namespace MxMigrations\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Обвязка сквозных тестов: настоящий раннер отдельным процессом на живом MODX.
 *
 * MXMIGRATIONS_SMOKE_ROOT — корень MODX (без неё тесты пропускаются),
 * MXMIGRATIONS_TEST_BIN — другой `bin/mxmigrations.php`, если проверяется не эта копия.
 */
abstract class CliTestCase extends TestCase
{
    protected const ID = 'mxmtest';

    /** @var array<int, string>|null доступ к базе: конфиг MODX объявляет константы, второй раз его не подключить */
    private static ?array $database = null;

    protected string $dir;
    protected \PDO $pdo;
    protected string $prefix;
    /** @var array<string, mixed> */
    protected array $config = [];
    /** @var array<int, string> ключи PHP, с которыми запускается раннер */
    protected array $phpOptions = [];

    protected function setUp(): void
    {
        $root = (string)getenv('MXMIGRATIONS_SMOKE_ROOT');
        if ($root === '') {
            self::markTestSkipped('Нужен MODX: MXMIGRATIONS_SMOKE_ROOT.');
        }
        $this->dir = sys_get_temp_dir() . '/mxm-cli-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/migrations', 0775, true);
        $this->config = ['id' => self::ID, 'modx_root' => $root, 'migrations_path' => $this->dir . '/migrations'];
        [$this->pdo, $this->prefix] = $this->connect($root);
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }
        $this->dropTables();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Миграция с телом функции. */
    protected function migration(string $name, string $body, string $header = ''): string
    {
        return $this->file($name, "<?php\n" . $header . "\nreturn function (\$modx) {\n" . $body . "\n};\n");
    }

    protected function file(string $name, string $contents): string
    {
        $path = $this->dir . '/migrations/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    /** Миграция старого образца: сама поднимает MODX. */
    protected function legacy(string $name, string $body, string $guard = "if (PHP_SAPI !== 'cli') { exit(1); }"): void
    {
        $this->file($name, "<?php\n" . $guard . "\ndefine('MODX_API_MODE', true);\nrequire "
            . var_export($this->config['modx_root'] . '/index.php', true) . ";\n" . $body . "\n");
    }

    /**
     * Зависший раннер — падение проверки (код 124), а не вечное ожидание.
     *
     * @return array{0: int, 1: string, 2: string} код возврата, stdout, stderr
     */
    protected function mx(string ...$arguments): array
    {
        $config = $this->dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($this->config, true) . ';');
        $bin = getenv('MXMIGRATIONS_TEST_BIN')
            ?: dirname(__DIR__, 2) . '/core/components/mxmigrations/bin/mxmigrations.php';
        $command = array_merge(['timeout', '30', PHP_BINARY], $this->phpOptions, [$bin], $arguments, ['--config=' . $config]);
        $process = proc_open(
            implode(' ', array_map('escapeshellarg', $command)),
            [['file', '/dev/null', 'r'], ['file', $this->dir . '/out', 'w'], ['file', $this->dir . '/err', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $code = proc_close($process);

        return [$code, (string)file_get_contents($this->dir . '/out'), (string)file_get_contents($this->dir . '/err')];
    }

    protected function assertCode(int $expected, array $result): void
    {
        self::assertSame($expected, $result[0], "stdout:\n" . $result[1] . "\nstderr:\n" . $result[2]);
    }

    /** @return array<string, string> имя => статус */
    protected function statuses(): array
    {
        return $this->pdo->query('SELECT name, status FROM ' . $this->journal() . ' ORDER BY name')
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    protected function output(string $name): string
    {
        $statement = $this->pdo->prepare('SELECT output FROM ' . $this->journal() . ' WHERE name = ?');
        $statement->execute([$name]);

        return (string)$statement->fetchColumn();
    }

    protected function journal(): string
    {
        return '`' . $this->prefix . self::ID . '_migrations`';
    }

    protected function hasTable(string $name): bool
    {
        return (bool)$this->pdo->query('SHOW TABLES LIKE ' . $this->pdo->quote(addcslashes($this->prefix . $name, '_%')))
            ->fetchColumn();
    }

    /** Код PHP, который оставляет след выполнения. */
    protected function mark(string $name): string
    {
        return 'file_put_contents(' . var_export($this->dir . '/marks', true) . ', ' . var_export($name . "\n", true)
            . ', FILE_APPEND);';
    }

    /** @return array<int, string> */
    protected function marks(): array
    {
        return is_file($this->dir . '/marks') ? (array)file($this->dir . '/marks', FILE_IGNORE_NEW_LINES) : [];
    }

    /** @return array<string, string> доступ к базе MODX */
    protected function databaseConfig(): array
    {
        return array_combine(['dsn', 'username', 'password'], array_slice((array)self::$database, 0, 3));
    }

    /** @return array{0: \PDO, 1: string} */
    private function connect(string $root): array
    {
        $settings = (static function (string $root): array {
            require $root . '/config.core.php';
            require MODX_CORE_PATH . 'config/' . MODX_CONFIG_KEY . '.inc.php';

            return [$database_dsn, $database_user, $database_password, $table_prefix];
        });
        self::$database = self::$database ?: $settings($root);
        $loaded = self::$database;

        return [
            new \PDO($loaded[0], $loaded[1], $loaded[2], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]),
            $loaded[3],
        ];
    }

    protected function reconnect(): \PDO
    {
        return $this->connect($this->config['modx_root'])[0];
    }

    private function dropTables(): void
    {
        $tables = $this->pdo->query('SHOW TABLES LIKE ' . $this->pdo->quote(addcslashes($this->prefix . 'mxmt', '_%') . '%'))
            ->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $this->pdo->exec('DROP TABLE `' . $table . '`');
        }
    }
}
