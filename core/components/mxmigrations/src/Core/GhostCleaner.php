<?php

/**
 * Чистка журнала от призраков переименований.
 *
 * Для каждого признанного переименования запись журнала получает новое имя файла
 * (статус и время сохраняются, checksum — от нового файла). Файлы каталога не удаляются: лишний старый
 * файл только перечисляется — его убирает выкладка сайта. Без `$apply` ничего не
 * пишется и блокировка не берётся.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class GhostCleaner
{
    private string $dir;
    private JournalInterface $journal;
    private LockInterface $lock;
    /** @var callable(): array<string, mixed> */
    private $planner;

    /** @param callable(): array<string, mixed> $planner источник актуального плана раннера */
    public function __construct(string $dir, JournalInterface $journal, LockInterface $lock, callable $planner)
    {
        $this->dir = $dir;
        $this->journal = $journal;
        $this->lock = $lock;
        $this->planner = $planner;
    }

    /**
     * @return array{
     *     apply: bool,
     *     renamed: array<int, array{from: string, to: string, fileRemains: bool}>,
     *     extra: array<int, string>,
     *     unmatched: array<int, string>
     * }
     */
    public function clean(bool $apply = false, string $appliedBy = ''): array
    {
        $result = ['apply' => $apply, 'renamed' => [], 'extra' => [], 'unmatched' => []];
        $plan = ($this->planner)();

        if ($apply && !$this->lock->acquire()) {
            throw new \RuntimeException('Миграции уже выполняет другой процесс — чистка журнала отменена.');
        }

        try {
            if ($apply) {
                $this->journal->ensureTable();
                $plan = ($this->planner)();
            }
            foreach ($plan['renamed'] as $item) {
                if ($item['extra']) {
                    $result['extra'][] = $item['file']->getName();
                    continue;
                }
                $from = $item['record']->getName();
                $to = $item['file']->getName();
                $result['renamed'][] = [
                    'from' => $from,
                    'to' => $to,
                    'fileRemains' => is_file($this->dir . '/' . $from),
                ];
                if ($apply) {
                    self::move($this->journal, $item['record'], $item['file'], 'journal:clean', $appliedBy);
                }
            }
            foreach ($plan['missing'] as $record) {
                $result['unmatched'][] = $record->getName();
            }
        } finally {
            if ($apply) {
                $this->lock->release();
            }
        }

        foreach ($result['renamed'] as $pair) {
            if ($pair['fileRemains']) {
                $result['extra'][] = $pair['from'];
            }
        }

        return $result;
    }

    /** Переносит запись журнала на новое имя файла. */
    public static function move(
        JournalInterface $journal,
        MigrationRecord $record,
        MigrationFile $file,
        string $command,
        string $appliedBy
    ): void {
        $journal->rename(
            $record->getName(),
            $file->getName(),
            RenameDetector::NOTE_PREFIX . $record->getName() . sprintf(
                ' (%s %s, %s)',
                $command,
                date('Y-m-d H:i'),
                $appliedBy !== '' ? $appliedBy : 'неизвестно кем'
            ),
            $file->getChecksum()
        );
    }
}
