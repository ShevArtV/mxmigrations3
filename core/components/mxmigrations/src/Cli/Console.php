<?php

/**
 * Запуск из командной строки: аргументы — в команду, исключение — в текст и код возврата.
 */

namespace MxMigrations\Cli;

use MxMigrations\Config\ProjectConfig;
use MxMigrations\Core\PlanException;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class Console
{
    /** @param array<int, string> $arguments */
    public static function run(array $arguments): int
    {
        try {
            $line = new CommandLine($arguments);
            $help = $line->getHelp();
            if ($help !== null) {
                echo $help;

                return 0;
            }
            $configPath = $line->get('config') ?? (string)getenv('MXMIGRATIONS_CONFIG');
            if ($configPath === '') {
                throw new UsageException('Укажите --config=/path/to/migrations.php или MXMIGRATIONS_CONFIG.');
            }

            return (new Application(ProjectConfig::fromFile($configPath)))->execute($line);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);

            return $e instanceof PlanException || $e instanceof \InvalidArgumentException ? 2 : 1;
        }
    }
}
