<?php

/**
 * Поднимает MODX проекта и собирает для него раннер.
 */

namespace MxMigrations\Platform\Modx3;

use MODX\Revolution\Error\modError;
use MODX\Revolution\modX;
use MxMigrations\Config\JournalName;
use MxMigrations\Config\ProjectConfig;
use MxMigrations\Core\MigrationRunner;
use MxMigrations\Core\SecretMasker;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class Site
{
    private ProjectConfig $config;
    private ?modX $modx = null;

    public function __construct(ProjectConfig $config)
    {
        $this->config = $config;
    }

    /** Каталог core сайта без завершающей черты; MODX при этом не поднимается. */
    public function corePath(): string
    {
        $file = $this->config->getModxRoot() . '/config.core.php';
        if (!defined('MODX_CORE_PATH') && is_file($file)) {
            require_once $file;
        }

        return rtrim(defined('MODX_CORE_PATH') ? MODX_CORE_PATH : $this->config->getModxRoot() . '/core', '/\\');
    }

    public function runner(): MigrationRunner
    {
        $modx = $this->modx();
        $policy = $this->config->getPolicy();

        return new MigrationRunner(
            $this->config->getMigrationsPath(),
            new PdoJournal($modx, $this->config->getJournalTable()),
            new ModxExecutor($modx, PHP_BINARY, $policy),
            new MysqlLock($modx, $this->config->getLockName()),
            null,
            $this->config->isStrictOrder(),
            $policy,
            SecretMasker::fromSettings((array)$modx->config, [(string)($modx->connection->config['password'] ?? '')])
        );
    }

    public function modx(): modX
    {
        if ($this->modx === null) {
            $this->assertJournalName();
            $this->modx = $this->boot();
        }

        return $this->modx;
    }

    /** До обращения к базе: иначе вместо причины пользователь увидит ошибку MySQL. */
    private function assertJournalName(): void
    {
        $core = $this->corePath();
        JournalName::assertFits($this->config->getId(), $core, defined('MODX_CONFIG_KEY') ? MODX_CONFIG_KEY : 'config');
    }

    private function boot(): modX
    {
        $config = $this->config->getModxRoot() . '/config.core.php';
        if (!is_file($config)) {
            throw new \InvalidArgumentException('По пути modx_root нет MODX: ' . $config);
        }
        if (!defined('MODX_API_MODE')) {
            define('MODX_API_MODE', true);
        }
        require_once $config;

        $autoload = null;
        foreach ([$this->config->getModxRoot() . '/vendor/autoload.php', MODX_CORE_PATH . 'vendor/autoload.php'] as $candidate) {
            if (is_file($candidate)) {
                $autoload = $candidate;
                break;
            }
        }
        if ($autoload === null) {
            throw new \RuntimeException('Composer autoload MODX не найден ни в корне сайта, ни в core/.');
        }
        require_once $autoload;

        $modx = new modX();
        $modx->initialize('mgr');
        $modx->getService('error', modError::class);
        $modx->setLogLevel(modX::LOG_LEVEL_ERROR);

        return $modx;
    }
}
