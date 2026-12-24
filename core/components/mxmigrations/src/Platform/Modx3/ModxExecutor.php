<?php

/**
 * Выполнение миграций в контексте MODX.
 *
 * Две ветки исполнения:
 *   1. `.php` новой конвенции — файл возвращает `callable(\MODX\Revolution\modX $modx)`, раннер его
 *      вызывает: MODX уже поднят, второй бутстрап не нужен;
 *   2. `.php` старого образца, который сам делает `define('MODX_API_MODE'); require
 *      index.php` — запускается отдельным процессом, потому что повторный require
 *      ядра в уже работающем процессе роняет всё на переобъявлении классов.
 *
 * Ветки `.sql` больше нет: за всё время работы раннера её не использовала
 * ни одна миграция — идемпотентность, которой раннер требует, в SQL почти невыразима.
 */

namespace MxMigrations\Platform\Modx3;

use MODX\Revolution\modX;
use MxMigrations\Core\AbortableExecutorInterface;
use MxMigrations\Core\MigrationFile;
use MxMigrations\Core\RunPolicy;
use MxMigrations\Platform\Pdo\CallableMigration;
use MxMigrations\Platform\Pdo\LegacyProcess;
use MxMigrations\Platform\Pdo\ServiceConnection;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ModxExecutor implements AbortableExecutorInterface
{
    private modX $modx;
    private string $phpBinary;
    private RunPolicy $policy;
    private ?CallableMigration $running = null;

    public function __construct(modX $modx, string $phpBinary = PHP_BINARY, ?RunPolicy $policy = null)
    {
        $this->modx = $modx;
        $this->phpBinary = $phpBinary;
        $this->policy = $policy ?: new RunPolicy();
    }

    public function execute(MigrationFile $file): string
    {
        if ($file->isLegacyBootstrap()) {
            return $this->executeLegacy($file);
        }

        $modx = $this->modx;
        if (!$modx->connect() || !$modx->pdo instanceof \PDO) {
            throw new \RuntimeException('MODX не подключился к базе данных.');
        }
        /* Старая миграция или другая работа без запросов может длиться дольше простоя соединения. */
        ServiceConnection::keepAlive($modx->pdo);

        $this->running = new CallableMigration(
            $modx->pdo,
            $this->policy,
            (bool)$modx->getOption('auto_create_tables'),
            static function () use ($modx) {
                return $modx->pdo;
            }
        );

        return $this->running->run(
            $file,
            static function (string $path) use ($modx) {
                return require $path;
            },
            static function (callable $migration) use ($modx) {
                return $migration($modx);
            }
        );
    }

    public function abort(): void
    {
        if ($this->running !== null) {
            $this->running->abort();
        }
    }

    private function executeLegacy(MigrationFile $file): string
    {
        $file->assertUnchanged();
        $output = (new LegacyProcess($this->phpBinary, $this->policy->getLegacyTimeout()))
            ->run($file->getPath(), (string)$this->modx->getOption('base_path'));
        $file->assertUnchanged();

        return trim($output . PHP_EOL
            . '[WARN] Миграция старого образца: ошибки SQL раннер не отслеживает, проверьте вывод.');
    }
}
