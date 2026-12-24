<?php

namespace MxMigrations\Config;

use MxMigrations\Core\RunPolicy;

final class ProjectConfig
{
    /** Новая миграция с меткой раньше применённых допустима: в лог уходит предупреждение. */
    public const ORDER_ALLOW = 'allow';

    /** Новая миграция с меткой раньше применённых — отказ всего прогона. */
    public const ORDER_STRICT = 'strict';

    private string $id;
    private string $migrationsPath;
    private string $modxRoot;
    /** @var array<string, ModelConfig> */
    private array $models;
    private string $order;
    private string $labelTimezone;
    /** @var array<int, string> */
    private array $recipeProviders;
    /** @var array<int, string> */
    private array $autoload;
    private RunPolicy $policy;
    /** @var array<int, string> */
    private array $warnings;

    /** @param array<string, mixed> $data */
    public function __construct(array $data, string $baseDir)
    {
        $this->warnings = ConfigKeys::warnings($data);
        $this->id = $this->identifier($this->string($data, 'id'), 'id');
        $this->migrationsPath = $this->path($this->string($data, 'migrations_path'), $baseDir, 'migrations_path');
        $this->modxRoot = $this->path($this->string($data, 'modx_root', $baseDir), $baseDir, 'modx_root');
        $this->models = [];
        foreach ((array)($data['models'] ?? []) as $name => $model) {
            if (!is_array($model)) {
                throw new \InvalidArgumentException('Описание модели ' . $name . ' должно быть массивом.');
            }
            $name = $this->identifier((string)$name, 'models');
            $this->models[$name] = new ModelConfig(
                $name,
                $this->path($this->string($model, 'schema_path'), $baseDir, 'models.' . $name . '.schema_path'),
                $this->path($this->string($model, 'model_path'), $baseDir, 'models.' . $name . '.model_path'),
                !empty($model['overlay'])
            );
        }
        $this->order = $this->string($data, 'order', self::ORDER_ALLOW);
        if (!in_array($this->order, [self::ORDER_ALLOW, self::ORDER_STRICT], true)) {
            throw new \InvalidArgumentException("order должен быть 'allow' или 'strict'.");
        }
        $this->labelTimezone = $this->string($data, 'label_timezone', \MxMigrations\Core\MigrationWriter::DEFAULT_TIMEZONE);
        $this->recipeProviders = array_values(array_map('strval', (array)($data['recipe_providers'] ?? [])));
        $this->autoload = $this->paths($data, 'autoload', $baseDir);
        $this->policy = new RunPolicy(array_merge($data, ['sql_errors_paths' => $this->paths($data, 'sql_errors_paths', $baseDir)]));
    }

    public static function fromFile(string $path): self
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new \InvalidArgumentException('Конфиг миграций не найден: ' . $path);
        }
        try {
            $data = require $real;
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(sprintf(
                'Конфиг миграций %s не прочитан: %s (%s:%d)',
                $real,
                $e->getMessage(),
                basename($e->getFile()),
                $e->getLine()
            ), 0, $e);
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Конфиг миграций должен возвращать массив: ' . $real);
        }

        return new self($data, dirname($real));
    }

    /** @return array<int, string> замечания к самому конфигу */
    public function getWarnings(): array { return $this->warnings; }
    public function getId(): string { return $this->id; }
    public function getMigrationsPath(): string { return $this->migrationsPath; }
    public function getJournalTable(): string { return $this->id . '_migrations'; }
    public function getLockName(): string { return $this->id . '_migrations'; }
    public function getModxRoot(): string { return $this->modxRoot; }
    /** @return array<string, ModelConfig> */
    public function getModels(): array { return $this->models; }
    public function getModel(string $name): ModelConfig
    {
        if (!isset($this->models[$name])) {
            throw new \InvalidArgumentException('Модель «' . $name . '» не настроена.');
        }

        return $this->models[$name];
    }
    public function getModelChangesPath(): string
    {
        return $this->migrationsPath . '/.mxmigrations/model-changes.php';
    }
    /** `allow` (по умолчанию) или `strict`: отказ прогона при метке раньше применённых. */
    public function getOrder(): string { return $this->order; }
    public function isStrictOrder(): bool { return $this->order === self::ORDER_STRICT; }
    /** Часовой пояс меток новых миграций; по умолчанию `Europe/Moscow`. */
    public function getLabelTimezone(): string { return $this->labelTimezone; }
    /** @return array<int, string> */
    public function getRecipeProviders(): array { return $this->recipeProviders; }
    /** @return array<int, string> */
    public function getAutoload(): array { return $this->autoload; }
    /** Развилки поведения раннера: `sql_errors`, `legacy_web_guard` и другие. */
    public function getPolicy(): RunPolicy { return $this->policy; }

    private function identifier(string $value, string $key): string
    {
        if (!preg_match('~^[a-zA-Z][a-zA-Z0-9_]*$~', $value)) {
            throw new \InvalidArgumentException($value === '' ? 'Не задан ' . $key . ' в конфиге.'
                : $key . ' должен содержать только латиницу, цифры и подчёркивание.');
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private function string(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? $default;
        if (!is_string($value)) {
            throw new \InvalidArgumentException($key . ' в конфиге — строка, а не ' . gettype($value) . '.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<int, string>
     */
    private function paths(array $data, string $key, string $baseDir): array
    {
        $paths = [];
        foreach ((array)($data[$key] ?? []) as $path) {
            if (!is_string($path)) {
                throw new \InvalidArgumentException($key . ' в конфиге — список путей.');
            }
            $paths[] = $this->path($path, $baseDir, $key);
        }

        return $paths;
    }

    private function path(string $path, string $baseDir, string $key): string
    {
        if ($path === '') {
            throw new \InvalidArgumentException('Не задан путь ' . $key . ' в конфиге.');
        }
        if ($path[0] !== '/') {
            $path = $baseDir . '/' . $path;
        }

        return rtrim($path, '/\\');
    }
}
