<?php

namespace MxMigrations\Tests\Unit\Core;

use MxMigrations\Core\RunPolicy;
use PHPUnit\Framework\TestCase;

final class RunPolicyTest extends TestCase
{
    public function testDefaultsAreSafe(): void
    {
        $policy = new RunPolicy(['id' => 'site']);

        self::assertTrue($policy->requiresWebGuard());
        self::assertTrue($policy->rejectsJournalMismatch());
        self::assertTrue($policy->rejectsUnknownRename());
        self::assertTrue($policy->checksUser());
        self::assertTrue($policy->renamesByContent(false));
        self::assertFalse($policy->renamesByContent(true));
        self::assertSame(3600, $policy->getLegacyTimeout());
    }

    /** @dataProvider mistakes */
    public function testMistakeInConfigIsNotIgnored(string $key, $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($key);
        new RunPolicy([$key => $value]);
    }

    /** @return array<int, array{0: string, 1: mixed}> */
    public static function mistakes(): array
    {
        return [
            ['sql_errors', 'none'], ['legacy_web_guard', false], ['rename_by_content', ''],
            ['legacy_timeout', '60'], ['legacy_timeout', -1], ['check_user', 'no'],
        ];
    }
}
