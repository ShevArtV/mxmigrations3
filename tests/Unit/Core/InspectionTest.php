<?php

namespace MxMigrations\Tests\Unit\Core;

use MxMigrations\Core\MigrationAnnotations;
use MxMigrations\Core\MigrationInspector;
use MxMigrations\Core\OutputText;
use MxMigrations\Core\SecretMasker;
use PHPUnit\Framework\TestCase;

final class InspectionTest extends TestCase
{
    /** @dataProvider files */
    public function testKindIsReadFromCodeNotFromText(string $code, string $kind, bool $guard = false): void
    {
        $result = (new MigrationInspector())->inspect("<?php\n" . $code);

        self::assertSame([$kind, $guard], [$result['kind'], $result['webGuard']], (string)$result['problem']);
        self::assertSame($kind === MigrationInspector::KIND_UNKNOWN, $result['problem'] !== null);
    }

    /** @return array<string, array<int, mixed>> */
    public static function files(): array
    {
        $boot = "define('MODX_API_MODE', true); require 'index.php';";

        return [
            'функция' => ['return function ($modx) {};', 'callable'],
            'стрелочная' => ['return static fn($modx) => 1;', 'callable'],
            'слово в комментарии' => ["// MODX_API_MODE\nreturn function (\$modx) {};", 'callable'],
            'слово в строке' => ['return function ($modx) { echo "define(\'MODX_API_MODE\', true)"; };', 'callable'],
            'старый с проверкой' => ["if (PHP_SAPI !== 'cli') { exit(1); }\n" . $boot, 'legacy', true],
            'старый с php_sapi_name' => ["if (php_sapi_name() !== 'cli') { exit(1); }\n" . $boot, 'legacy', true],
            'старый без проверки' => [$boot, 'legacy'],
            'и то и другое' => [$boot . ' return function ($modx) {};', 'unknown'],
            'ничего' => ['echo 1;', 'unknown'],
            'ошибка синтаксиса' => ['return function ($modx) {', 'unknown'],
        ];
    }

    public function testDependencyListIsReadCompletely(): void
    {
        $contents = "<?php\n// @depends 20260101_1000__a.php, 20260101_1100__b\n// @depends 20260101_1200__c.php — после переноса\n";

        self::assertSame(
            ['20260101_1000__a.php', '20260101_1100__b.php', '20260101_1200__c.php'],
            MigrationAnnotations::names($contents, MigrationAnnotations::DEPENDS)
        );
        self::assertSame(['errors' => [], 'warnings' => []], MigrationAnnotations::check($contents));
    }

    public function testMistypedAnnotationIsError(): void
    {
        $check = MigrationAnnotations::check("<?php\n// @depend 20260101_1000__a.php\n");
        self::assertCount(1, $check['errors']);

        $check = MigrationAnnotations::check("<?php\n// @depends — после переноса\n/** @deprecated */\n");
        self::assertSame([], $check['errors']);
        self::assertCount(1, $check['warnings']);
    }

    public function testSecretsAreMaskedLongestFirst(): void
    {
        $masker = SecretMasker::fromSettings([
            'mail_smtp_pass' => 'letters', 'some_token' => 'letters-and-more', 'password_min_length' => '123456',
            'site_name' => 'Example', 'short_secret' => 'abc',
        ]);

        self::assertSame('*** *** 123456 Example abc', $masker->mask('letters letters-and-more 123456 Example abc'));
    }

    public function testOutputFitsJournalAndKeepsBothEnds(): void
    {
        $short = OutputText::shorten('начало' . str_repeat('я', 90000) . 'конец');

        self::assertSame(OutputText::MAX_LENGTH, mb_strlen($short, 'UTF-8'));
        self::assertStringStartsWith('начало', $short);
        self::assertStringEndsWith('конец', $short);
        self::assertTrue(mb_check_encoding(OutputText::utf8("до\xFFпосле"), 'UTF-8'));
    }
}
