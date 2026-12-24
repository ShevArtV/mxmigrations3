<?php

/**
 * Запись журнала миграций.
 *
 * Неизменяемый объект. Журнал в основном дописывается; единственная правка записи —
 * смена имени (`JournalInterface::rename`) у призрака переименования.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class MigrationRecord
{
    private string $name;
    private string $checksum;
    private string $status;
    private int $appliedAt;
    private string $appliedBy;
    private int $duration;
    private string $output;
    /** @var array<int, string> */
    private array $previousNames;

    /** @param array<int, string> $previousNames прежние имена файла, от старого к новому */
    public function __construct(
        string $name,
        string $checksum,
        string $status,
        int $appliedAt,
        string $appliedBy = '',
        int $duration = 0,
        string $output = '',
        array $previousNames = []
    ) {
        $this->name = $name;
        $this->checksum = $checksum;
        $this->status = $status;
        $this->appliedAt = $appliedAt;
        $this->appliedBy = $appliedBy;
        $this->duration = $duration;
        $this->output = $output;
        $this->previousNames = $previousNames;
    }

    /**
     * @param array<string, mixed> $row Строка из journal-таблицы.
     */
    public static function fromArray(array $row): self
    {
        return new self(
            (string)($row['name'] ?? ''),
            (string)($row['checksum'] ?? ''),
            (string)($row['status'] ?? ''),
            (int)($row['applied_at'] ?? 0),
            (string)($row['applied_by'] ?? ''),
            (int)($row['duration'] ?? 0),
            (string)($row['output'] ?? ''),
            array_values(array_filter(explode("\n", (string)($row['previous_names'] ?? '')), 'strlen'))
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'checksum' => $this->checksum,
            'status' => $this->status,
            'applied_at' => $this->appliedAt,
            'applied_by' => $this->appliedBy,
            'duration' => $this->duration,
            'output' => $this->output,
        ];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getChecksum(): string
    {
        return $this->checksum;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getAppliedAt(): int
    {
        return $this->appliedAt;
    }

    public function getAppliedBy(): string
    {
        return $this->appliedBy;
    }

    public function getDuration(): int
    {
        return $this->duration;
    }

    public function getOutput(): string
    {
        return $this->output;
    }

    /**
     * Прежние имена миграции: из журнала и из заметок, которые оставляли версии до 1.3/2.3.
     *
     * @return array<int, string>
     */
    public function getPreviousNames(): array
    {
        $names = $this->previousNames;
        if (preg_match_all('~^' . preg_quote(RenameDetector::NOTE_PREFIX, '~') . '(\S+)~m', $this->output, $match)) {
            $names = array_merge($names, $match[1]);
        }

        return array_values(array_unique($names));
    }

    /** Миграция считается применённой: выполнена или помечена без выполнения. */
    public function isDone(): bool
    {
        return !in_array($this->status, [MigrationRunner::STATUS_FAILED, MigrationRunner::STATUS_STARTED], true);
    }

    /** Копия записи с другими статусом, суммой и примечанием в конце вывода. */
    public function amended(string $status, string $checksum, string $note): self
    {
        return new self(
            $this->name,
            $checksum,
            $status,
            $this->appliedAt,
            $this->appliedBy,
            $this->duration,
            trim($this->output . PHP_EOL . $note),
            $this->previousNames
        );
    }
}
