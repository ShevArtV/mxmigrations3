<?php

namespace MxMigrations\Tests\Unit\Cli;

use MxMigrations\Cli\CommandLine;
use MxMigrations\Cli\UsageException;
use MxMigrations\Cli\UserCheck;
use MxMigrations\Cli\WebGuard;
use PHPUnit\Framework\TestCase;

final class CommandLineTest extends TestCase
{
    /** Команды в том виде, в каком их пишут скрипты выкладки: `--config` — где угодно. */
    public function testDeployCommandsAreAccepted(): void
    {
        foreach (
            ['status --config=/c', 'up --dry-run --config=/c', '--config=/c up --allow-out-of-order --by=deploy',
            'status --strict --config=/c', 'journal:clean --config=/c --apply', 'baseline --config=/c'] as $line
        ) {
            $parsed = new CommandLine(explode(' ', $line));
            self::assertSame('/c', $parsed->get('config'), $line);
            self::assertNull($parsed->getHelp(), $line);
        }
    }

    /** @dataProvider mistakes */
    public function testMistakeIsRefused(string ...$argv): void
    {
        $this->expectException(UsageException::class);
        new CommandLine($argv);
    }

    /** @return array<string, array<int, string>> */
    public static function mistakes(): array
    {
        return [
            'опечатка' => ['up', '--dryrun'],
            'значение у флага' => ['up', '--dry-run=0'],
            'без значения' => ['up', '--by'],
            'дважды' => ['up', '--by=a', '--by=b'],
            'лишнее слово' => ['status', 'now'],
            'без обязательного имени' => ['journal:accept'],
            'неизвестная команда' => ['down'],
        ];
    }

    public function testHelpIsAnswerForAnyCommand(): void
    {
        foreach ([['--help'], ['up', '--help'], ['help'], []] as $argv) {
            self::assertNotNull((new CommandLine($argv))->getHelp(), implode(' ', $argv));
        }
    }

    public function testForeignUserIsRefusedOnlyWhenCacheExists(): void
    {
        $dir = sys_get_temp_dir();
        UserCheck::assert($dir . '/mxm-absent-' . uniqid(), 1);
        UserCheck::assert($dir, (int)fileowner($dir));

        $this->expectException(UsageException::class);
        $this->expectExceptionMessage('--allow-any-user');
        UserCheck::assert($dir, (int)fileowner($dir) + 12345);
    }

    public function testMigrationsDirectoryIsClosedFromWebOnce(): void
    {
        $dir = sys_get_temp_dir() . '/mxm-web-' . uniqid();
        mkdir($dir);
        try {
            self::assertSame($dir . '/.htaccess', WebGuard::protect($dir));
            file_put_contents($dir . '/.htaccess', 'свои правила');
            self::assertNull(WebGuard::protect($dir));
            self::assertSame('свои правила', file_get_contents($dir . '/.htaccess'));
        } finally {
            unlink($dir . '/.htaccess');
            rmdir($dir);
        }
    }
}
