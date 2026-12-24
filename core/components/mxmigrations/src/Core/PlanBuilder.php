<?php

/**
 * Состояние миграций: сверяет файлы каталога с журналом. Ничего не меняет и не создаёт.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class PlanBuilder
{
    /** Длина имени в журнале. */
    public const MAX_NAME_LENGTH = 191;

    private string $dir;
    private JournalInterface $journal;
    private MigrationScanner $scanner;
    private RunPolicy $policy;

    public function __construct(string $dir, JournalInterface $journal, MigrationScanner $scanner, RunPolicy $policy)
    {
        $this->dir = $dir;
        $this->journal = $journal;
        $this->scanner = $scanner;
        $this->policy = $policy;
    }

    /** @return array<string, mixed> состав описан в `MigrationRunner::plan()` */
    public function build(): array
    {
        $records = $this->journal->all();
        $errors = [];
        $warnings = [];
        $ignored = [];
        $files = [];
        foreach ($this->scanner->scan($this->dir) as $file) {
            if ($file->isConventional() || isset($records[$file->getName()])) {
                $files[] = $file;
            } else {
                $ignored[] = $file->getName();
            }
        }
        if ($ignored) {
            $warnings[] = 'Файлы не похожи на миграции и не выполняются: ' . implode(', ', $ignored)
                . '. Имя миграции — ГГГГММДД_ЧЧММ__имя.php.';
        }

        $detected = (new RenameDetector($this->policy))->detect($files, $records);
        $errors = array_merge($errors, $detected['errors']);
        $blocked = $detected['blocked'];
        $renamedNames = [];
        $claimed = [];
        foreach ($detected['renamed'] as $item) {
            $renamedNames[$item['file']->getName()] = true;
            $claimed[$item['record']->getName()] = true;
        }

        $pending = $applied = $drifted = $interrupted = [];
        /* Новые для журнала файлы. Упавшая миграция сюда не входит: её имя уже стояло в
           очереди на своём месте, и «пришельцем из прошлого» она не является. */
        $unknown = [];
        $seen = [];
        foreach ($files as $file) {
            $name = $file->getName();
            $seen[$name] = true;
            $record = $records[$name] ?? null;
            if (!$record && (isset($renamedNames[$name]) || isset($blocked[$name]))) {
                continue;
            }
            if ($record && $record->getStatus() === MigrationRunner::STATUS_STARTED) {
                $interrupted[] = $record;
                continue;
            }
            /* Упавшая миграция — не применённая: повторный `up` продолжит с неё. */
            if (!$record || !$record->isDone()) {
                $pending[] = $file;
                if (!$record) {
                    $unknown[] = $file;
                }
                continue;
            }
            if ($record->getChecksum() !== '' && $record->getChecksum() !== $file->getChecksum()) {
                $drifted[] = ['file' => $file, 'record' => $record];
                continue;
            }
            $applied[] = ['file' => $file, 'record' => $record];
        }

        $missing = [];
        $satisfied = $renamedNames;
        foreach ($records as $name => $record) {
            if (!isset($seen[$name]) && $record->getStatus() === MigrationRunner::STATUS_STARTED) {
                $interrupted[] = $record;
            } elseif (!isset($seen[$name]) && !isset($claimed[$name])) {
                $missing[] = $record;
            }
            if ($record->isDone()) {
                $satisfied[$name] = true;
                $satisfied += array_fill_keys($record->getPreviousNames(), true);
            }
        }

        foreach ($interrupted as $record) {
            $errors[] = $this->interruptedText($record);
            /* Об этих миграциях уже сказано; ошибки зависимых от них только зашумят вывод. */
            $satisfied[$record->getName()] = true;
        }
        foreach ($pending as $file) {
            $checked = $this->checkFile($file);
            $errors = array_merge($errors, $checked['errors']);
            $warnings = array_merge($warnings, $checked['warnings']);
        }
        $errors = array_merge($errors, $this->caseConflicts($files, $records));

        /* Файл, совпавший с записью по содержимому или метке, — тоже признак своего журнала. */
        $mismatch = $blocked
            ? null
            : $this->mismatch($records, $applied, $drifted, $detected['renamed'], $interrupted, $files);
        if ($mismatch !== null) {
            if ($this->policy->rejectsJournalMismatch()) {
                $errors[] = $mismatch;
            } else {
                $warnings[] = $mismatch;
            }
        }

        $resolved = (new DependencyResolver())->resolve($pending, $satisfied + $blocked, $seen);

        return [
            'renamed' => $detected['renamed'],
            'errors' => array_merge($errors, $resolved['errors']),
            'warnings' => $warnings,
            'ignored' => $ignored,
            'pending' => $resolved['ordered'],
            'applied' => $applied,
            'drifted' => $drifted,
            'missing' => $missing,
            'interrupted' => $interrupted,
            'outOfOrder' => $this->outOfOrder($unknown, $applied, $drifted),
        ];
    }

    private function interruptedText(MigrationRecord $record): string
    {
        $name = $record->getName();

        return 'Миграция ' . $name . ' начата ' . date('Y-m-d H:i', $record->getAppliedAt())
            . ', но не закончена: прогон ещё идёт или был прерван. Если он не идёт, проверьте базу и решите: journal:resolve ' . $name
            . ' --as=applied --apply (изменения внесены) или --as=retry --apply (выполнить заново).';
    }

    /**
     * Всё, что можно узнать о неприменённой миграции до её запуска.
     *
     * @return array{errors: array<int, string>, warnings: array<int, string>}
     */
    private function checkFile(MigrationFile $file): array
    {
        $name = $file->getName();
        $errors = [];
        if (strlen($name) > self::MAX_NAME_LENGTH) {
            $errors[] = 'имя длиннее ' . self::MAX_NAME_LENGTH . ' символов, в журнал не поместится — сократите';
        }
        $inspection = $file->inspect();
        if ($inspection['problem'] !== null) {
            $errors[] = $inspection['problem'];
        } elseif (
            $inspection['kind'] === MigrationInspector::KIND_LEGACY
            && !$inspection['webGuard']
            && $this->policy->requiresWebGuard()
        ) {
            $errors[] = 'файл сам поднимает MODX и выполнится при открытии по ссылке. Добавьте в начало '
                . "`if (PHP_SAPI !== 'cli') { exit(1); }` или задайте legacy_web_guard = ignore в конфиге";
        }
        $annotations = MigrationAnnotations::check($file->getContents());
        $describe = static function (string $text) use ($name): string {
            return 'Миграция ' . $name . ': ' . $text . '.';
        };

        return [
            'errors' => array_map($describe, array_merge($errors, $annotations['errors'])),
            'warnings' => array_map($describe, $annotations['warnings']),
        ];
    }

    /**
     * Имена, различающиеся только регистром, в старой таблице журнала — одна запись.
     *
     * @param array<int, MigrationFile>      $files
     * @param array<string, MigrationRecord> $records
     *
     * @return array<int, string>
     */
    private function caseConflicts(array $files, array $records): array
    {
        $errors = [];
        $seen = [];
        foreach (array_keys($records) as $name) {
            $seen[strtolower((string)$name)] = (string)$name;
        }
        foreach ($files as $file) {
            $name = $file->getName();
            $other = $seen[strtolower($name)] ?? $name;
            if ($other !== $name) {
                $errors[] = 'Имена миграций ' . $other . ' и ' . $name
                    . ' различаются только регистром букв. Дайте одной из них другое имя.';
            }
            $seen[strtolower($name)] = $name;
        }

        return $errors;
    }

    /**
     * Журнал не пуст, а с каталогом не совпало ничего: чужой каталог, чужой `id` или
     * невыложенные файлы.
     *
     * @param array<string, MigrationRecord> $records
     * @param array<int, mixed>              ...$matched
     */
    private function mismatch(array $records, array ...$matched): ?string
    {
        $files = array_pop($matched);
        $records = array_filter($records, static function (MigrationRecord $record): bool {
            return $record->isDone();
        });
        if (!$records || array_filter($matched)) {
            return null;
        }
        foreach ($files as $file) {
            if (isset($records[$file->getName()])) {
                return null;
            }
        }

        return ($files ? 'Ни одна миграция каталога ' : 'В каталоге нет миграций: ') . $this->dir
            . ($files ? ' не встречается в журнале' : '') . ', а в журнале записей: ' . count($records)
            . '. Проверьте migrations_path и id в конфиге (у каждого проекта в одной базе свой id) и полноту выкладки; '
            . 'если так и задумано — journal_mismatch = warn в конфиге.';
    }

    /**
     * Новые миграции, которые встают в очередь раньше уже применённых.
     *
     * Разработчик A написал `_1200` и применил; разработчик B написал `_1100` и влил
     * позже. Здесь миграция B применится последней, а на сервере, поднятом с нуля, —
     * в середине. Один и тот же набор файлов даёт разный порядок на разных серверах,
     * и идемпотентность от этого не спасает: «удалить колонку», проехавшая раньше
     * «добавить колонку», нигде не упадёт, а состояние баз разойдётся.
     *
     * Что с этим делать, решает `order` в конфиге проекта: по умолчанию миграция
     * применяется, а раннер предупреждает; в строгом режиме прогон отказывает. Если
     * порядок важен, зависимость задают явно — `@depends`.
     *
     * Файлы без метки в имени в расчёте не участвуют: буквы в ASCII больше цифр, и по
     * ним «раньше применённых» оказалась бы любая новая миграция.
     *
     * @param array<int, MigrationFile>                                       $unknown
     * @param array<int, array{file: MigrationFile, record: MigrationRecord}> $applied
     * @param array<int, array{file: MigrationFile, record: MigrationRecord}> $drifted
     *
     * @return array<int, MigrationFile>
     */
    private function outOfOrder(array $unknown, array $applied, array $drifted): array
    {
        $last = null;
        foreach (array_merge($applied, $drifted) as $item) {
            $name = $item['file']->getName();
            if ($item['file']->getLabel() !== null && ($last === null || strcmp($name, $last) > 0)) {
                $last = $name;
            }
        }

        return $last === null ? [] : array_values(array_filter(
            $unknown,
            static function (MigrationFile $file) use ($last): bool {
                return $file->getLabel() !== null && strcmp($file->getName(), $last) < 0;
            }
        ));
    }
}
