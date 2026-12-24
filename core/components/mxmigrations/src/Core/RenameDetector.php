<?php

/**
 * Распознавание переименованных миграций («призраков» в журнале).
 *
 * Ключ журнала — имя файла, поэтому переименованная в git применённая миграция для
 * раннера выглядит как новая: запись остаётся под старым именем, а файл под новым в
 * журнале не значится. Файл признаётся переименованием и не выполняется, если:
 *  - его имя записано в журнале как прежнее (старый файл остался на диске);
 *  - в файле есть метка `@renamed-from <старое имя>`;
 *  - содержимое совпало с применённой миграцией, файла которой больше нет.
 *
 * Чего детектор не решает сам, а возвращает ошибкой:
 *  - содержимое совпало с применённой миграцией, чей файл лежит рядом: это может быть и
 *    новая миграция с тем же текстом;
 *  - `@renamed-from` указывает на имя, которого журнал не знает;
 *  - у нескольких неприменённых файлов одинаковое содержимое.
 * Пустые файлы в сравнении содержимого не участвуют.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class RenameDetector
{
    /** Заметка о прежнем имени в output записи. */
    public const NOTE_PREFIX = 'renamed-from: ';

    private RunPolicy $policy;

    /** @var array<string, MigrationRecord> */
    private array $records = [];
    /** @var array<string, MigrationRecord> прежнее имя => запись */
    private array $aliases = [];
    /** @var array<string, bool> */
    private array $fileNames = [];
    /** @var array<string, string> имя записи => имя файла, который её занял */
    private array $claimed = [];

    public function __construct(?RunPolicy $policy = null)
    {
        $this->policy = $policy ?: new RunPolicy();
    }

    /**
     * @param array<int, MigrationFile>      $files   все файлы каталога
     * @param array<string, MigrationRecord> $records весь журнал
     *
     * @return array{
     *     renamed: array<int, array{file: MigrationFile, record: MigrationRecord, extra: bool}>,
     *     blocked: array<string, bool>,
     *     errors: array<int, string>
     * } `blocked` — имена файлов, судьбу которых решает человек
     */
    public function detect(array $files, array $records): array
    {
        $this->records = $records;
        $this->claimed = [];
        $this->aliases = [];
        foreach ($records as $record) {
            foreach ($record->getPreviousNames() as $name) {
                $this->aliases[$name] = $record;
            }
        }
        $this->fileNames = [];
        foreach ($files as $file) {
            $this->fileNames[$file->getName()] = true;
        }

        $renamed = [];
        $errors = [];
        $blocked = [];
        $rest = [];
        foreach ($files as $file) {
            $name = $file->getName();
            if (isset($records[$name])) {
                continue;
            }
            if (isset($this->aliases[$name])) {
                $renamed[] = ['file' => $file, 'record' => $this->aliases[$name], 'extra' => true];
                continue;
            }
            [$record, $error] = $this->matchByAnnotation($file);
            if ($error !== null) {
                $errors[] = $error;
                $blocked[$name] = true;
            } elseif ($record) {
                $renamed[] = ['file' => $file, 'record' => $record, 'extra' => false];
            } else {
                $rest[] = $file;
            }
        }

        foreach ($this->duplicates($rest) as $group) {
            foreach ($group as $name) {
                $blocked[$name] = true;
            }
            $errors[] = 'У неприменённых миграций одинаковое содержимое: ' . implode(', ', $group)
                . '. Это дубликаты одной миграции (например, файл переименован, а на сервере остались оба имени) '
                . 'либо разным миграциям нужно различие в содержимом; прогон отменён, пока остаётся один файл.';
        }

        foreach ($rest as $file) {
            if (isset($blocked[$file->getName()]) || trim($file->getContents()) === '') {
                continue;
            }
            $record = $this->matchByChecksum($file);
            if (!$record) {
                continue;
            }
            $fileRemains = isset($this->fileNames[$record->getName()]);
            if ($this->policy->renamesByContent($fileRemains)) {
                $this->claimed[$record->getName()] = $file->getName();
                $renamed[] = ['file' => $file, 'record' => $record, 'extra' => false];
                continue;
            }
            $blocked[$file->getName()] = true;
            $errors[] = 'Миграция ' . $file->getName() . ' совпадает по содержимому с применённой '
                . $record->getName() . '. Если это переименование — '
                . ($fileRemains ? 'удалите старый файл или ' : '') . 'добавьте в новый строку // @renamed-from '
                . $record->getName() . '; если новая миграция — добавьте в неё любой комментарий.';
        }

        return ['renamed' => $renamed, 'blocked' => $blocked, 'errors' => $errors];
    }

    /** @return array{0: MigrationRecord|null, 1: string|null} запись и текст ошибки */
    private function matchByAnnotation(MigrationFile $file): array
    {
        $from = $file->getRenamedFrom();
        if ($from === null) {
            return [null, null];
        }
        $record = $this->records[$from] ?? $this->aliases[$from] ?? null;
        if (!$record) {
            /* Пустой журнал — новая площадка: старого имени на ней не было никогда. */
            if (!$this->records || !$this->policy->rejectsUnknownRename()) {
                return [null, null];
            }

            return [null, 'Миграция ' . $file->getName() . ' помечена @renamed-from ' . $from
                . ', но такой записи в журнале нет: она выполнилась бы заново. Исправьте имя или уберите метку; '
                . 'если старая миграция здесь не применялась — unknown_rename = run в конфиге.'];
        }
        if (!$record->isDone()) {
            return [null, null];
        }
        $owner = $this->claimed[$record->getName()] ?? null;
        if ($owner !== null) {
            return [null, 'Миграции ' . $owner . ' и ' . $file->getName()
                . ' обе помечены как переименование ' . $from . '. Оставьте метку в одной.'];
        }
        $this->claimed[$record->getName()] = $file->getName();

        return [$record, null];
    }

    /**
     * @param array<int, MigrationFile> $files
     *
     * @return array<int, array<int, string>> группы имён с одинаковым содержимым
     */
    private function duplicates(array $files): array
    {
        $groups = [];
        foreach ($files as $file) {
            if (trim($file->getContents()) !== '') {
                $groups[$file->getChecksum()][] = $file->getName();
            }
        }

        return array_values(array_filter($groups, static function (array $group): bool {
            return count($group) > 1;
        }));
    }

    /** Запись с той же суммой: сначала призрак (файла нет), затем та, чей файл лежит рядом. */
    private function matchByChecksum(MigrationFile $file): ?MigrationRecord
    {
        $match = null;
        foreach ($this->records as $record) {
            if (
                !$record->isDone()
                || $record->getChecksum() !== $file->getChecksum()
                || isset($this->claimed[$record->getName()])
            ) {
                continue;
            }
            if (!isset($this->fileNames[$record->getName()])) {
                return $record;
            }
            $match = $match ?: $record;
        }

        return $match;
    }
}
