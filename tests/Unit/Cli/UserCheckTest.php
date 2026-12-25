<?php

namespace MxMigrations\Tests\Unit\Cli;

use MxMigrations\Cli\UsageException;
use MxMigrations\Cli\UserCheck;
use PHPUnit\Framework\TestCase;

final class UserCheckTest extends TestCase
{
    public function testOwnerPassesSilently(): void
    {
        self::assertNull(UserCheck::assert(__DIR__, (int)fileowner(__DIR__)));
        self::assertNull(UserCheck::assert(__DIR__ . '/no-such-directory', 1));
    }

    public function testStrangerIsRefused(): void
    {
        $this->expectException(UsageException::class);
        $this->expectExceptionMessage('check_user => false');
        UserCheck::assert(__DIR__, (int)fileowner(__DIR__) + 1);
    }
}
