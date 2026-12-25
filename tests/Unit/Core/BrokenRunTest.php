<?php

namespace MxMigrations\Tests\Unit\Core;

use MxMigrations\Core\MigrationRecord;
use MxMigrations\Tests\Fixtures\FakeJournal;

/** Прогон оборвал не сбой миграции, а журнал: применённое до обрыва видно в ошибке. */
final class BrokenRunTest extends RunnerTestCase
{
    public function testAppliedBeforeTheBreakAreNamed(): void
    {
        foreach (['a', 'b', 'c'] as $index => $letter) {
            $this->write('2026010' . ($index + 1) . '_1000__' . $letter . '.php');
        }
        $this->breakJournalAt('20260103_1000__c.php');

        $error = $this->failure();
        self::assertSame(
            'журнал недоступен' . PHP_EOL . 'До неё применены: 20260101_1000__a.php, 20260102_1000__b.php',
            $error->getMessage()
        );
        self::assertSame(0, $error->getCode());
        self::assertInstanceOf(\LogicException::class, $error->getPrevious());
    }

    public function testBreakOnTheFirstMigrationIsReportedAsIs(): void
    {
        $this->write('20260101_1000__a.php');
        $this->breakJournalAt('20260101_1000__a.php');

        $error = $this->failure();
        self::assertInstanceOf(\LogicException::class, $error);
        self::assertSame('журнал недоступен', $error->getMessage());
    }

    private function failure(): \Throwable
    {
        try {
            $this->runner()->up();
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('Обрыв журнала не остановил прогон.');
    }

    private function breakJournalAt(string $name): void
    {
        $this->journal = new class ($name) extends FakeJournal {
            private string $name;

            public function __construct(string $name)
            {
                $this->name = $name;
            }

            public function record(MigrationRecord $record): void
            {
                if ($record->getName() === $this->name) {
                    throw new \LogicException('журнал недоступен');
                }
                parent::record($record);
            }
        };
    }
}
