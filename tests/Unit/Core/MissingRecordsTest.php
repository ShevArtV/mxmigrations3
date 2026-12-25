<?php

namespace MxMigrations\Tests\Unit\Core;

use MxMigrations\Core\MigrationRecord;
use MxMigrations\Core\PlanException;
use MxMigrations\Core\PlanReport;

/** Записи журнала без файла: показать все имена и убрать по имени. */
final class MissingRecordsTest extends RunnerTestCase
{
    private const FIRST = '20260101_1000__a.php';
    private const SECOND = '20260102_1000__b.php';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::FIRST, self::SECOND] as $name) {
            $this->journal->record(new MigrationRecord($name, 'x' . $name, 'applied', 1));
        }
    }

    public function testEveryMissingFileIsNamedWithTheCommand(): void
    {
        self::assertSame([], PlanReport::missing(['missing' => []]));
        self::assertSame(
            ['В журнале есть миграции, файлов которых нет: ' . self::FIRST . ', ' . self::SECOND
                . '. Верните файлы; если они удалены намеренно — уберите записи командой journal:clean '
                . self::FIRST . ' ' . self::SECOND . ' --apply'],
            PlanReport::missing($this->runner()->plan())
        );
    }

    public function testForgetRemovesOnlyNamedRecordAndOnlyWhenApplied(): void
    {
        $editor = $this->runner()->editor();

        self::assertSame([self::FIRST], $editor->forget([self::FIRST], false));
        self::assertCount(2, $this->journal->records, 'Пробный прогон ничего не пишет.');
        self::assertSame([self::FIRST], $editor->forget([self::FIRST], true));
        self::assertSame([self::SECOND], array_keys($this->journal->records));
    }

    public function testForgetReturnsEveryRemovedName(): void
    {
        self::assertSame([self::FIRST, self::SECOND], $this->runner()->editor()->forget([self::FIRST, self::SECOND], true));
        self::assertSame([], $this->journal->records);
    }

    public function testRecordWithFileIsNotForgotten(): void
    {
        $this->write(self::FIRST);
        try {
            $this->runner()->editor()->forget([self::SECOND, self::FIRST], true);
            self::fail('Запись с файлом на месте убрана.');
        } catch (PlanException $e) {
            self::assertStringContainsString('Среди записей без файла нет миграций', $e->getMessage());
            self::assertStringContainsString(self::FIRST, $e->getMessage());
        }
        self::assertCount(2, $this->journal->records);
    }

    /** Строка журнала прежних версий — без previous_names. */
    public function testPreviousNamesAreReadFromTheJournalRow(): void
    {
        $row = ['name' => 'b.php', 'previous_names' => "a.php\n\nold.php\n"];

        self::assertSame(['a.php', 'old.php'], MigrationRecord::fromArray($row)->getPreviousNames());
        self::assertSame([], MigrationRecord::fromArray(['name' => 'b.php'])->getPreviousNames());
    }
}
