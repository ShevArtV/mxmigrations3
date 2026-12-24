<?php

namespace MxMigrations\Tests\Unit\Core;

use MxMigrations\Core\MigrationRecord;
use MxMigrations\Core\MigrationRunner;
use MxMigrations\Core\PlanException;

/** Незаконченные миграции и потеря блокировки посреди прогона. */
final class InterruptedRunTest extends RunnerTestCase
{
    private const NAME = '20260101_1000__a.php';

    public function testUnfinishedMigrationIsNotRepeatedUntilDecision(): void
    {
        $this->interrupt();
        try {
            $this->runner()->up();
            self::fail('Незаконченная миграция не остановила прогон.');
        } catch (PlanException $e) {
            self::assertStringContainsString('journal:resolve ' . self::NAME, $e->getMessage());
        }
        self::assertSame($this->lock->acquired, $this->lock->released);

        $this->runner()->editor()->resolve(self::NAME, 'retry', '', true);
        self::assertSame([self::NAME], array_column($this->runner()->up()['executed'], 'name'));
    }

    public function testRunningMigrationIsReportedAsBusyNotAsInterrupted(): void
    {
        $this->interrupt();
        $this->lock->free = false;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('другой процесс');
        $this->runner()->up();
    }

    public function testRunStopsWhenLockIsLost(): void
    {
        $this->write(self::NAME);
        $this->write('20260101_1100__b.php');
        $this->lock->heldTimes = 1;

        try {
            $this->runner()->up();
            self::fail('Потеря блокировки не замечена.');
        } catch (\RuntimeException $e) {
            self::assertArrayNotHasKey('20260101_1100__b.php', $this->journal->records);
        }
    }

    private function interrupt(): void
    {
        $this->write(self::NAME);
        $this->journal->record(new MigrationRecord(
            self::NAME,
            (string)hash_file('sha256', $this->dir . '/' . self::NAME),
            MigrationRunner::STATUS_STARTED,
            time()
        ));
    }
}
