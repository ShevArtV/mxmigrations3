<?php

/**
 * Файл миграции: имя, тип и контрольная сумма.
 *
 * Ключ идемпотентности — имя файла, оно же попадает в журнал. Порядок применения
 * задаётся именем (конвенция `YYYYMMDD_HHMM__slug.php`). Переименованную применённую
 * миграцию раннер узнаёт по checksum содержимого или по метке `@renamed-from` в файле
 * (см. `RenameDetector`) и повторно не выполняет.
 *
 * Метки в комментариях файла: `@depends <имя миграции>` — миграция выполнится только
 * после указанных (через запятую или отдельными строками); `@renamed-from <старое имя>` — файл есть та же миграция под новым
 * именем (нужна, если при переименовании менялось и содержимое).
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class MigrationFile
{
    public const TYPE_PHP = 'php';

    private string $path;
    private string $name;
    private string $type;

    /** Содержимое читается лениво и один раз: нужно и для checksum, и для выполнения. */
    private ?string $contents = null;

    /** @var array{kind: string, webGuard: bool, problem: string|null}|null */
    private ?array $inspection = null;

    public function __construct(string $path)
    {
        $this->path = $path;
        $this->name = basename($path);
        $this->type = self::TYPE_PHP;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Содержимое файла с нормализованными переводами строк.
     *
     * CRLF и BOM срезаются до расчёта checksum: файлы правятся и из Windows, и из
     * Linux, и одна лишь смена окончаний строк не должна выглядеть как «миграцию
     * поменяли задним числом».
     */
    public function getContents(): string
    {
        if ($this->contents === null) {
            $this->contents = $this->read();
        }

        return $this->contents;
    }

    /**
     * Файл на диске тот же, по которому построен план.
     *
     * @throws PlanException если файл заменили после начала прогона
     */
    public function assertUnchanged(): void
    {
        if (hash('sha256', $this->read()) !== $this->getChecksum()) {
            throw new PlanException(
                'Файл миграции ' . $this->name . ' изменился во время прогона. '
                . 'Дождитесь конца выкладки файлов и повторите запуск.'
            );
        }
    }

    private function read(): string
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            throw new \RuntimeException('Не удалось прочитать файл миграции: ' . $this->path);
        }
        $raw = preg_replace('~^\xEF\xBB\xBF~', '', $raw) ?? $raw;

        return str_replace(["\r\n", "\r"], "\n", $raw);
    }

    public function getChecksum(): string
    {
        return hash('sha256', $this->getContents());
    }

    /**
     * Метка времени из имени (`20260806_2100`) или null у файлов вне конвенции.
     *
     * Вне конвенции — три baseline-файла, написанные до раннера. Их имена начинаются с
     * буквы, а буквы в ASCII больше цифр, поэтому в общей сортировке они всегда стоят
     * последними. Для порядка применения это безразлично (они помечены применёнными и
     * не выполняются), но сравнивать с ними метки нельзя: любая новая миграция окажется
     * «раньше» такого файла.
     */
    public function getLabel(): ?string
    {
        return preg_match('~^(\d{8}_\d{4})__~', $this->name, $match) ? $match[1] : null;
    }

    /** Имя соответствует конвенции `ГГГГММДД_ЧЧММ__имя.php`: только такие файлы — миграции. */
    public function isConventional(): bool
    {
        return (bool)preg_match('~^\d{8}_\d{4}__[A-Za-z0-9_.\-]+\.php$~', $this->name);
    }

    /**
     * Имена миграций из `@depends` (с расширением `.php`, без повторов).
     *
     * @return array<int, string>
     */
    public function getDepends(): array
    {
        return MigrationAnnotations::names($this->getContents(), MigrationAnnotations::DEPENDS);
    }

    /** Старое имя из `@renamed-from` или null. */
    public function getRenamedFrom(): ?string
    {
        return MigrationAnnotations::names($this->getContents(), MigrationAnnotations::RENAMED_FROM)[0] ?? null;
    }

    /**
     * Вид миграции и причина, по которой её нельзя выполнить; см. `MigrationInspector`.
     *
     * @return array{kind: string, webGuard: bool, problem: string|null}
     */
    public function inspect(): array
    {
        if ($this->inspection === null) {
            $this->inspection = (new MigrationInspector())->inspect($this->getContents());
        }

        return $this->inspection;
    }

    /**
     * Миграция сама поднимает MODX (`define('MODX_API_MODE'); require index.php`).
     *
     * Так написаны файлы, созданные до появления раннера, и так же — миграции снятия
     * пакетов: снятие идёт через mgr-процессор, которому нужны контекст `mgr` и
     * пользователь, а раннер работает в `web`. Включить такой файл в уже работающий
     * процесс нельзя — второй `require index.php` роняет всё на повторном объявлении
     * классов ядра, поэтому раннер запускает их отдельным процессом.
     */
    public function isLegacyBootstrap(): bool
    {
        return $this->inspect()['kind'] === MigrationInspector::KIND_LEGACY;
    }
}
