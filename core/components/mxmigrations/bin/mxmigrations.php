<?php

use MxMigrations\Cli\Application;
use MxMigrations\Cli\CommandLine;
use MxMigrations\Cli\UsageException;
use MxMigrations\Config\ProjectConfig;
use MxMigrations\Core\PlanException;

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    echo 'mxMigrations запускается только из CLI: бинарём php, а не php-cgi.' . PHP_EOL;
    exit(1);
}

require_once dirname(__DIR__) . '/autoload.php';

try {
    $line = new CommandLine(array_slice($argv, 1));
    $help = $line->getHelp();
    if ($help !== null) {
        echo $help;
        exit(0);
    }
    $configPath = $line->get('config') ?? (string)getenv('MXMIGRATIONS_CONFIG');
    if ($configPath === '') {
        throw new UsageException('Укажите --config=/path/to/migrations.php или MXMIGRATIONS_CONFIG.');
    }
    exit((new Application(ProjectConfig::fromFile($configPath)))->execute($line));
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);
    exit($e instanceof PlanException || $e instanceof InvalidArgumentException ? 2 : 1);
}
