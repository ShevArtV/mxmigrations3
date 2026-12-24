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
            'проверка через или' => ["PHP_SAPI === 'cli' || exit(1);\n" . $boot, 'legacy', true],
            'проверка через or die' => ["\\php_sapi_name() == 'cli' or die('x');\n" . $boot, 'legacy', true],
            'проверка с отрицанием' => ["declare(strict_types=1);\nif (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {\n"
                . " http_response_code(403); echo \"{\$_SERVER['x']}\"; exit; }\n" . $boot, 'legacy', true],
            'проверка без скобок' => ["if ('cli' !== PHP_SAPI) exit(1);\n" . $boot, 'legacy', true],
            'проверка двух консолей' => ["if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { throw new Exception(); }\n" . $boot, 'legacy', true],
            'проверка в невызванной функции' => ["function g() { if (PHP_SAPI !== 'cli') { exit(1); } }\n" . $boot, 'legacy'],
            'проверка только упомянута' => ["echo PHP_SAPI;\n" . $boot, 'legacy'],
            'проверка не прерывает' => ["if (PHP_SAPI !== 'cli') { echo 'нельзя'; }\n" . $boot, 'legacy'],
            'проверка прерывает не всегда' => ["if (PHP_SAPI !== 'cli') { if (\$x) { exit; } }\n" . $boot, 'legacy'],
            'проверка наоборот' => ["if (PHP_SAPI === 'cli') { exit(1); }\n" . $boot, 'legacy'],
            'проверка с лазейкой' => ["if (PHP_SAPI !== 'cli' && !isset(\$_GET['go'])) { exit(1); }\n" . $boot, 'legacy'],
            'проверка после MODX' => [$boot . " if (PHP_SAPI !== 'cli') { exit(1); }", 'legacy'],
            'проверка во вложенном условии' => ["if (false) { if (PHP_SAPI !== 'cli') { exit(1); } }\n" . $boot, 'legacy'],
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

    public function testShortPasswordIsMaskedOnlyAsSeparateWord(): void
    {
        $masker = SecretMasker::fromSettings([], ['modx']);

        self::assertSame("пароль ***! user:***@db 'modx_site' модельmodx", $masker->mask("пароль modx! user:modx@db 'modx_site' модельmodx"));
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
