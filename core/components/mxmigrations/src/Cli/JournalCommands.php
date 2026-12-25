<?php

/**
 * Команды, которые меняют журнал, не выполняя миграций. Без `--apply` только показывают.
 */

namespace MxMigrations\Cli;

use MxMigrations\Core\MigrationRunner;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class JournalCommands
{
    private MigrationRunner $runner;
    private string $appliedBy;
    private bool $apply;

    public function __construct(MigrationRunner $runner, string $appliedBy, bool $apply)
    {
        MigrationRunner::assertAppliedBy($appliedBy);
        $this->runner = $runner;
        $this->appliedBy = $appliedBy;
        $this->apply = $apply;
    }

    /** @param array<int, string> $names */
    public function baseline(array $names, bool $failed): int
    {
        $result = $this->runner->editor()->baseline($names, $failed, $this->appliedBy, $this->apply);
        foreach ($result['marked'] as $name) {
            echo '[BASELINE] ' . $name . PHP_EOL;
        }
        foreach ($result['failed'] as $name) {
            echo '[SKIP] ' . $name . ' — завершилась ошибкой; чтобы пометить применённой, добавьте --failed' . PHP_EOL;
        }
        if (!$result['marked']) {
            echo 'Нечего помечать.' . PHP_EOL;

            return 0;
        }
        if ($this->apply) {
            echo 'Baseline: ' . implode(', ', $result['marked']) . PHP_EOL;
        }

        return $this->done();
    }

    /** @param array<int, string> $names */
    public function accept(array $names): int
    {
        foreach ($this->runner->editor()->accept($names, $this->appliedBy, $this->apply) as $name) {
            echo '[ACCEPTED] ' . $name . PHP_EOL;
        }

        return $this->done();
    }

    public function resolve(string $name, string $as): int
    {
        echo '[RESOLVED] ' . $this->runner->editor()->resolve($name, $as, $this->appliedBy, $this->apply)
            . ' — ' . $as . PHP_EOL;

        return $this->done();
    }

    /** @param array<int, string> $names записи без файла; пусто — переименования и обзор */
    public function clean(array $names): int
    {
        if ($names) {
            foreach ($this->runner->editor()->forget($names, $this->apply) as $name) {
                echo '[REMOVED] ' . $name . ' — запись убрана из журнала' . PHP_EOL;
            }

            return $this->done();
        }
        $result = $this->runner->cleanGhosts($this->apply, $this->appliedBy);
        foreach ($result['renamed'] as $pair) {
            echo ($this->apply ? '[RENAMED] ' : '[GHOST] ') . $pair['from'] . ' -> ' . $pair['to']
                . ($pair['fileRemains'] ? ' (старый файл ещё в каталоге)' : '') . PHP_EOL;
        }
        foreach ($result['extra'] as $name) {
            echo '[EXTRA] ' . $name . ' — лишний файл, удалите его из каталога миграций' . PHP_EOL;
        }
        foreach ($result['unmatched'] as $name) {
            echo '[MISSING] ' . $name . ' — файла нет, переименование не распознано (нужен @renamed-from);'
                . ' удалён намеренно — journal:clean ' . $name . ' --apply' . PHP_EOL;
        }
        if (!$result['renamed'] && !$result['extra'] && !$result['unmatched']) {
            echo 'Призраков нет.' . PHP_EOL;

            return 0;
        }

        return $result['renamed'] ? $this->done() : 0;
    }

    private function done(): int
    {
        if (!$this->apply) {
            echo 'Сухой прогон: журнал не изменён. Для записи добавьте --apply.' . PHP_EOL;
        }

        return 0;
    }
}
