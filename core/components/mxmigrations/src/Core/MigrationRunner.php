<?php

/**
 * Ядро раннера миграций.
 *
 * Отвечает на три вопроса: что применено, что осталось, что изменилось задним
 * числом. Всё, что зависит от MODX (журнал, исполнение, блокировка), спрятано за
 * интерфейсами — сам класс тестируется без БД.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class MigrationRunner
{
    /** Миграция выполнена раннером. */
    public const STATUS_APPLIED = 'applied';

    /** Миграция помечена применённой без выполнения (`baseline`). */
    public const STATUS_BASELINE = 'baseline';

    /** Миграция упала: считается неприменённой и будет предложена снова. */
    public const STATUS_FAILED = 'failed';

    /** Миграция запущена; если запись осталась такой, процесс прервали — решает человек. */
    public const STATUS_STARTED = 'started';

    /** Длина поля «кто применил» в журнале. */
    public const MAX_APPLIED_BY = 100;

    private string $dir;
    private JournalInterface $journal;
    private ExecutorInterface $executor;
    private LockInterface $lock;
    private bool $strictOrder;
    private PlanBuilder $builder;
    private SecretMasker $masker;

    /**
     * @param bool $strictOrder `order = strict` из конфига проекта: миграция с меткой
     *                          раньше применённых отказывает прогон. По умолчанию она
     *                          применяется, а в вывод уходит предупреждение.
     */
    public function __construct(
        string $dir,
        JournalInterface $journal,
        ExecutorInterface $executor,
        LockInterface $lock,
        ?MigrationScanner $scanner = null,
        bool $strictOrder = false,
        ?RunPolicy $policy = null,
        ?SecretMasker $masker = null
    ) {
        $this->dir = $dir;
        $this->journal = $journal;
        $this->executor = $executor;
        $this->lock = $lock;
        $this->strictOrder = $strictOrder;
        $this->builder = new PlanBuilder($dir, $journal, $scanner ?: new MigrationScanner(), $policy ?: new RunPolicy());
        $this->masker = $masker ?: new SecretMasker();
    }

    /**
     * Текущее состояние: что применено, что ждёт, что разошлось, что встало не по порядку.
     * Журнал не меняется, таблица не создаётся.
     *
     * @return array{
     *     pending: array<int, MigrationFile>,
     *     applied: array<int, array{file: MigrationFile, record: MigrationRecord}>,
     *     drifted: array<int, array{file: MigrationFile, record: MigrationRecord}>,
     *     missing: array<int, MigrationRecord>,
     *     interrupted: array<int, MigrationRecord>,
     *     outOfOrder: array<int, MigrationFile>,
     *     renamed: array<int, array{file: MigrationFile, record: MigrationRecord, extra: bool}>,
     *     ignored: array<int, string>,
     *     warnings: array<int, string>,
     *     errors: array<int, string>
     * }
     *
     * `pending` упорядочен по `@depends`, затем по имени. `renamed` — файлы, признанные
     * переименованием применённой миграции: они не выполняются и в `pending` не входят.
     * `errors` — то, из-за чего прогон невозможен: зависимость, цикл, дубликаты файлов,
     * прерванная миграция, файл, который нельзя выполнить.
     */
    public function plan(): array
    {
        return $this->builder->build();
    }

    /**
     * Применяет недостающие миграции по порядку имён.
     *
     * @param bool $ignoreChecksum больше не поддерживается: изменённые файлы принимаются
     *                             поимённо через `accept()`
     *
     * @return array{
     *     dryRun: bool,
     *     warnings: array<int, string>,
     *     errors: array<int, string>,
     *     renamed: array<int, string>,
     *     executed: array<int, array{name: string, duration: int, output: string}>,
     *     failed: array{name: string, error: string}|null,
     *     skipped: array<int, string>
     * }
     *
     * @throws PlanException     если обнаружен дрейф checksum, не сошлись зависимости или
     *                           (при `order = strict`) новая миграция встаёт раньше
     *                           применённых. В сухом прогоне эти причины, кроме дрейфа,
     *                           возвращаются в `errors` вместе со всем списком очереди.
     * @throws \RuntimeException если прогон уже идёт или потеряна блокировка
     */
    public function up(
        bool $dryRun = false,
        bool $ignoreChecksum = false,
        string $appliedBy = '',
        bool $allowOutOfOrder = false
    ): array {
        if ($ignoreChecksum) {
            throw new PlanException('Принять все изменённые миграции разом нельзя: '
                . 'укажите их по именам — journal:accept <имя…> --apply, затем запустите up.');
        }
        self::assertAppliedBy($appliedBy);

        $plan = $this->plan();
        $this->assertNoDrift($plan['drifted']);
        /* Сухой прогон не бросает исключение, но возвращает те же ошибки, что вызвали бы
           отказ настоящего: он служит предпроверкой до выкладки. */
        $errors = PlanReport::blockers($plan, $this->strictOrder, $allowOutOfOrder);
        if ($errors && !$dryRun) {
            if ($plan['interrupted']) {
                /* Незаконченная миграция может выполняться прямо сейчас: это не ошибка плана. */
                $this->acquireLock();
                $this->lock->release();
            }
            throw new PlanException(implode(PHP_EOL, $errors));
        }

        $result = [
            'dryRun' => $dryRun,
            'warnings' => $this->warnings($plan, $allowOutOfOrder),
            'errors' => $errors,
            'renamed' => PlanReport::renamedLines($plan['renamed']),
            'executed' => [],
            'failed' => null,
            'skipped' => [],
        ];

        if ($dryRun) {
            foreach ($plan['pending'] as $file) {
                $result['executed'][] = ['name' => $file->getName(), 'duration' => 0, 'output' => ''];
            }

            return $result;
        }

        $moves = array_filter($plan['renamed'], static function (array $item): bool {
            return !$item['extra'];
        });
        if (!$plan['pending'] && !$moves) {
            return $result;
        }

        $this->acquireLock();

        try {
            $this->journal->ensureTable();
            /* Список пересчитываем под блокировкой: пока ждали лок, параллельный
               прогон мог часть миграций уже применить. */
            $plan = $this->plan();
            $this->assertNoDrift($plan['drifted']);
            $errors = PlanReport::blockers($plan, $this->strictOrder, $allowOutOfOrder);
            if ($errors) {
                throw new PlanException(implode(PHP_EOL, $errors));
            }
            $result['warnings'] = $this->warnings($plan, $allowOutOfOrder);
            $result['renamed'] = PlanReport::renamedLines($plan['renamed']);
            /* Записи переносим сразу: правка файла под новым именем иначе сделала бы его
               неузнаваемым, и миграция выполнилась бы второй раз. */
            foreach ($plan['renamed'] as $item) {
                if (!$item['extra']) {
                    GhostCleaner::move($this->journal, $item['record'], $item['file'], 'up', $appliedBy);
                }
            }

            $run = (new QueueRunner($this->journal, $this->executor, $this->lock, $this->masker))
                ->run($plan['pending'], $appliedBy);
        } finally {
            $this->lock->release();
        }

        return array_merge($result, $run);
    }

    /**
     * Помечает недостающие миграции применёнными, ничего не выполняя.
     *
     * Нужно там, где изменения уже в базе: на первом сервере, который поднимается из дампа.
     * Упавшие миграции не помечаются, пока их не попросили включить.
     *
     * @param array<int, string> $names имена; пусто — все неприменённые
     *
     * @return array<int, string> Имена помеченных файлов.
     */
    public function baseline(string $appliedBy = '', array $names = [], bool $includeFailed = false): array
    {
        self::assertAppliedBy($appliedBy);

        return $this->editor()->baseline($names, $includeFailed, $appliedBy, true)['marked'];
    }

    /** Решения о записях журнала с предпросмотром; см. `JournalEditor`. */
    public function editor(): JournalEditor
    {
        return new JournalEditor($this->journal, $this->lock, function (): array {
            return $this->plan();
        });
    }

    /**
     * Чистка журнала от призраков переименований (`journal:clean`); см. `GhostCleaner`.
     *
     * @return array{
     *     apply: bool,
     *     renamed: array<int, array{from: string, to: string, fileRemains: bool}>,
     *     extra: array<int, string>,
     *     unmatched: array<int, string>
     * }
     */
    public function cleanGhosts(bool $apply = false, string $appliedBy = ''): array
    {
        self::assertAppliedBy($appliedBy);

        return (new GhostCleaner($this->dir, $this->journal, $this->lock, function (): array {
            return $this->plan();
        }))->clean($apply, $appliedBy);
    }

    public static function assertAppliedBy(string $appliedBy): void
    {
        if (mb_strlen($appliedBy, 'UTF-8') > self::MAX_APPLIED_BY || !mb_check_encoding($appliedBy, 'UTF-8')) {
            throw new PlanException('Поле «кто применил» (--by) — не длиннее ' . self::MAX_APPLIED_BY . ' символов, в UTF-8.');
        }
    }

    private function acquireLock(): void
    {
        if (!$this->lock->acquire()) {
            throw new \RuntimeException('Миграции уже выполняет другой процесс — прогон отменён.');
        }
    }

    /**
     * @param array<string, mixed> $plan
     *
     * @return array<int, string>
     */
    private function warnings(array $plan, bool $allowOutOfOrder): array
    {
        return array_merge(
            PlanReport::warnings($plan, $this->strictOrder, $allowOutOfOrder),
            PlanReport::missing($plan)
        );
    }

    /**
     * @param array<int, array{file: MigrationFile, record: MigrationRecord}> $drifted
     */
    private function assertNoDrift(array $drifted): void
    {
        if (!$drifted) {
            return;
        }

        $names = array_map(
            static function (array $item): string {
                return $item['file']->getName();
            },
            $drifted
        );

        throw new PlanException(
            'Применённые миграции изменены после применения: ' . implode(', ', $names) . '. '
            . 'Верните файлы в прежний вид или, если расхождение осознанное, примите их по именам: '
            . 'journal:accept <имя…> --apply.'
        );
    }
}
