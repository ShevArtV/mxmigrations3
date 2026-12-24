<?php

/**
 * Выполняет очередь миграций и ведёт журнал.
 *
 * Перед запуском каждой миграции в журнал пишется `started`: если процесс убьют, следующий
 * прогон остановится и спросит человека, а не повторит наполовину выполненное. Блокировка
 * проверяется до запуска и до записи результата.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class QueueRunner
{
    private JournalInterface $journal;
    private ExecutorInterface $executor;
    private LockInterface $lock;
    private SecretMasker $masker;
    private RunGuard $guard;

    public function __construct(
        JournalInterface $journal,
        ExecutorInterface $executor,
        LockInterface $lock,
        SecretMasker $masker
    ) {
        $this->journal = $journal;
        $this->executor = $executor;
        $this->lock = $lock;
        $this->masker = $masker;
        $this->guard = new RunGuard();
    }

    /**
     * @param array<int, MigrationFile> $queue
     *
     * @return array{
     *     executed: array<int, array{name: string, duration: int, output: string}>,
     *     failed: array{name: string, error: string}|null,
     *     skipped: array<int, string>
     * }
     */
    public function run(array $queue, string $appliedBy): array
    {
        $result = ['executed' => [], 'failed' => null, 'skipped' => []];

        foreach ($queue as $file) {
            if ($result['failed'] !== null) {
                $result['skipped'][] = $file->getName();
                continue;
            }
            $this->assertLocked($file, false);

            $startedAt = microtime(true);
            $write = function (string $status, string $output) use ($file, $appliedBy, $startedAt): string {
                $output = $this->clean($output);
                $this->journal->record(new MigrationRecord(
                    $file->getName(),
                    $file->getChecksum(),
                    $status,
                    time(),
                    $appliedBy,
                    (int)round((microtime(true) - $startedAt) * 1000),
                    $output
                ));

                return $output;
            };
            $write(MigrationRunner::STATUS_STARTED, '');
            $this->guard->arm($this->abortHandler($file, $write, array_column($result['executed'], 'name')));

            $error = null;
            try {
                $output = $this->executor->execute($file);
            } catch (\Throwable $e) {
                $error = $e;
                $output = $e->getMessage();
            } finally {
                $this->guard->disarm();
            }

            $this->assertLocked($file, true);
            if ($error !== null) {
                $result['failed'] = [
                    'name' => $file->getName(),
                    'error' => $write(MigrationRunner::STATUS_FAILED, $output),
                ];
                continue;
            }
            $output = $write(MigrationRunner::STATUS_APPLIED, $output);
            $result['executed'][] = [
                'name' => $file->getName(),
                'duration' => (int)round((microtime(true) - $startedAt) * 1000),
                'output' => $output,
            ];
        }

        return $result;
    }

    private function clean(string $output): string
    {
        return OutputText::shorten($this->masker->mask(OutputText::utf8($output)));
    }

    private function assertLocked(MigrationFile $file, bool $executed): void
    {
        if ($this->lock->isHeld()) {
            return;
        }

        throw new \RuntimeException(
            'Блокировка миграций потеряна: оборвалось соединение с базой. '
            . ($executed
                ? 'Миграция ' . $file->getName() . ' выполнялась, её результат в журнал не записан — '
                    . 'следующий запуск попросит решить её судьбу.'
                : 'Миграция ' . $file->getName() . ' не запускалась, повторите прогон.')
        );
    }

    /**
     * @param callable(string, string): string $write
     * @param array<int, string>               $executed
     *
     * @return callable(string, string): void
     */
    private function abortHandler(MigrationFile $file, callable $write, array $executed): callable
    {
        return function (string $reason, string $output) use ($file, $write, $executed): void {
            $message = $this->clean(trim($output . PHP_EOL . $reason . '.'));
            if ($this->executor instanceof AbortableExecutorInterface) {
                $this->executor->abort();
            }
            try {
                if ($this->lock->isHeld()) {
                    $write(MigrationRunner::STATUS_FAILED, $message);
                }
                $this->lock->release();
            } catch (\Throwable $e) {
                $message .= PHP_EOL . 'Журнал не записан: ' . $this->clean($e->getMessage());
            }
            if (defined('STDERR')) {
                fwrite(STDERR, '[FAILED] ' . $file->getName() . ': ' . $message . PHP_EOL
                    . ($executed ? 'До неё применены: ' . implode(', ', $executed) . PHP_EOL : ''));
            }
        };
    }
}
