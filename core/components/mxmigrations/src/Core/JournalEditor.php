<?php

/**
 * Решения человека о записях журнала: пометить без выполнения, принять изменённый файл,
 * закрыть прерванную миграцию, убрать запись без файла. Код миграций здесь не выполняется.
 *
 * Каждое действие сначала можно посмотреть: без `$apply` журнал не меняется.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class JournalEditor
{
    public const RESOLVE_APPLIED = 'applied';
    public const RESOLVE_RETRY = 'retry';

    private JournalInterface $journal;
    private LockInterface $lock;
    /** @var callable(): array<string, mixed> */
    private $planner;

    /** @param callable(): array<string, mixed> $planner источник актуального плана */
    public function __construct(JournalInterface $journal, LockInterface $lock, callable $planner)
    {
        $this->journal = $journal;
        $this->lock = $lock;
        $this->planner = $planner;
    }

    /**
     * Помечает неприменённые миграции применёнными.
     *
     * @param array<int, string> $names  имена; пусто — все
     * @param bool               $failed включить упавшие миграции
     *
     * @return array{marked: array<int, string>, failed: array<int, string>} помеченные и оставленные упавшие
     */
    public function baseline(array $names, bool $failed, string $appliedBy, bool $apply): array
    {
        return $this->locked($apply, function () use ($names, $failed, $appliedBy, $apply): array {
            $plan = ($this->planner)();
            if ($plan['errors']) {
                throw new PlanException(implode(PHP_EOL, $plan['errors']));
            }
            $records = $this->journal->all();
            $names = $this->normalize($names);
            $available = [];
            $skipped = [];
            foreach ($plan['pending'] as $file) {
                /* Запись под этим именем есть, а миграция в очереди — значит, она упала. */
                if (!$failed && isset($records[$file->getName()])) {
                    $skipped[] = $file->getName();
                } else {
                    $available[$file->getName()] = $file;
                }
            }
            $refused = array_intersect($names, $skipped);
            if ($refused) {
                throw new PlanException('Миграции завершились ошибкой: ' . implode(', ', $refused)
                    . '. Чтобы пометить их применёнными, добавьте --failed.');
            }
            $this->assertKnown($names, array_keys($available), 'Среди неприменённых нет миграций');
            $selected = $names ? array_intersect_key($available, array_flip($names)) : $available;

            foreach ($apply ? $selected : [] as $file) {
                $this->journal->record(new MigrationRecord(
                    $file->getName(),
                    $file->getChecksum(),
                    MigrationRunner::STATUS_BASELINE,
                    time(),
                    $appliedBy,
                    0,
                    'Помечено как применённое без выполнения (baseline).'
                ));
            }

            return ['marked' => array_keys($selected), 'failed' => $names ? [] : $skipped];
        });
    }

    /**
     * Принимает новое содержимое применённых миграций как эталон. Статус записи и время
     * применения сохраняются.
     *
     * @param array<int, string> $names
     *
     * @return array<int, string> принятые имена
     */
    public function accept(array $names, string $appliedBy, bool $apply): array
    {
        return $this->locked($apply, function () use ($names, $appliedBy, $apply): array {
            $names = $this->normalize($names);
            $drifted = [];
            foreach (($this->planner)()['drifted'] as $item) {
                $drifted[$item['record']->getName()] = $item;
            }
            $this->assertKnown($names, array_keys($drifted), 'Среди изменённых после применения нет миграций');
            foreach ($apply ? $names : [] as $name) {
                $record = $drifted[$name]['record'];
                $this->journal->record($record->amended(
                    $record->getStatus(),
                    $drifted[$name]['file']->getChecksum(),
                    'Изменение файла принято без выполнения (journal:accept) ' . $this->signature($appliedBy)
                ));
            }

            return $names;
        });
    }

    /**
     * Убирает записи о миграциях, файлов которых в каталоге больше нет.
     *
     * @param array<int, string> $names
     *
     * @return array<int, string> убранные имена
     */
    public function forget(array $names, bool $apply): array
    {
        return $this->locked($apply, function () use ($names, $apply): array {
            $names = $this->normalize($names);
            $missing = array_map(static function (MigrationRecord $record): string {
                return $record->getName();
            }, ($this->planner)()['missing']);
            $this->assertKnown($names, $missing, 'Среди записей без файла нет миграций');
            foreach ($apply ? $names : [] as $name) {
                $this->journal->delete($name);
            }

            return $names;
        });
    }

    /** Закрывает прерванную миграцию: `applied` — изменения внесены, `retry` — выполнить заново. */
    public function resolve(string $name, string $as, string $appliedBy, bool $apply): string
    {
        if (!in_array($as, [self::RESOLVE_APPLIED, self::RESOLVE_RETRY], true)) {
            throw new PlanException('Решение по прерванной миграции — applied или retry.');
        }

        return $this->locked($apply, function () use ($name, $as, $appliedBy, $apply): string {
            $name = $this->normalize([$name])[0];
            $interrupted = [];
            foreach (($this->planner)()['interrupted'] as $record) {
                $interrupted[$record->getName()] = $record;
            }
            $this->assertKnown([$name], array_keys($interrupted), 'Среди прерванных нет миграций');
            if ($apply) {
                $record = $interrupted[$name];
                $this->journal->record($record->amended(
                    $as === self::RESOLVE_APPLIED ? MigrationRunner::STATUS_APPLIED : MigrationRunner::STATUS_FAILED,
                    $record->getChecksum(),
                    'Прерванная миграция: решение ' . $as . ' (journal:resolve) ' . $this->signature($appliedBy)
                ));
            }

            return $name;
        });
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    private function locked(bool $apply, callable $action)
    {
        if (!$apply) {
            return $action();
        }
        if (!$this->lock->acquire()) {
            throw new \RuntimeException('Миграции уже выполняет другой процесс — журнал не изменён.');
        }
        try {
            $this->journal->ensureTable();

            return $action();
        } finally {
            $this->lock->release();
        }
    }

    private function signature(string $appliedBy): string
    {
        return date('Y-m-d H:i') . ', ' . ($appliedBy !== '' ? $appliedBy : 'неизвестно кем') . '.';
    }

    /**
     * @param array<int, string> $names
     *
     * @return array<int, string>
     */
    private function normalize(array $names): array
    {
        return array_values(array_unique(array_map(static function (string $name): string {
            return substr($name, -4) === '.php' ? $name : $name . '.php';
        }, $names)));
    }

    /**
     * @param array<int, string> $names
     * @param array<int, string> $known
     */
    private function assertKnown(array $names, array $known, string $message): void
    {
        $unknown = array_diff($names, $known);
        if ($unknown) {
            throw new PlanException($message . ': ' . implode(', ', $unknown) . '. '
                . ($known ? 'Есть: ' . implode(', ', $known) . '.' : 'Список пуст — команда status покажет состояние.'));
        }
    }
}
