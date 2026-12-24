<?php

/**
 * Команда `model:build`: сборка классов модели по схеме.
 */

namespace MxMigrations\Cli;

use MxMigrations\Config\ModelConfig;
use MxMigrations\Config\ProjectConfig;
use MxMigrations\Core\MigrationRunner;
use MxMigrations\Model\SchemaCoordinator;
use MxMigrations\Model\SchemaDocument;
use MxMigrations\Platform\Modx3\ModelBuilder;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ModelBuildCommand
{
    private const LABELS = ['added' => 'новый', 'changed' => 'изменён', 'removed' => 'удалён'];

    private ProjectConfig $config;
    private MigrationRunner $runner;
    private ModelBuilder $builder;

    public function __construct(ProjectConfig $config, MigrationRunner $runner, ModelBuilder $builder)
    {
        $this->config = $config;
        $this->runner = $runner;
        $this->builder = $builder;
    }

    public function run(?string $selected, bool $write): int
    {
        $models = $selected === null ? $this->config->getModels() : [$selected => $this->config->getModel($selected)];
        if (!$models) {
            throw new UsageException('В конфиге нет моделей. Добавьте раздел models.');
        }

        $applied = [];
        foreach ($this->runner->plan()['applied'] as $item) {
            $applied[$item['file']->getName()] = true;
        }
        $store = (new SchemaCoordinator($this->config))->getStore();

        foreach ($models as $name => $model) {
            $changes = $store->forModel($name);
            foreach ($changes as $change) {
                if (!isset($applied[(string)$change['migration']])) {
                    throw new \RuntimeException(
                        'Модель ' . $name . ' не собрана: сначала примените миграцию ' . $change['migration'] . '.'
                    );
                }
            }
            $this->report($name, $this->build($model, $changes, $write));
        }
        if (!$write) {
            echo 'Для записи модели добавьте --apply.' . PHP_EOL;
        }

        return 0;
    }

    /**
     * @param array<int, array<string, mixed>> $changes
     *
     * @return array{added: array<int, string>, changed: array<int, string>, removed: array<int, string>}
     */
    private function build(ModelConfig $model, array $changes, bool $write): array
    {
        if (!$model->usesOverlay()) {
            return $this->builder->build($model->getSchemaPath(), $model->getModelPath(), $write);
        }

        $temporary = tempnam(sys_get_temp_dir(), 'mxmigrations-schema-');
        if ($temporary === false) {
            throw new \RuntimeException('Не удалось создать временную схему.');
        }
        try {
            $schema = new SchemaDocument($model->getSchemaPath());
            foreach ($changes as $change) {
                $schema->apply($change);
            }
            $schema->save($temporary);

            return $this->builder->build($temporary, $model->getModelPath(), $write);
        } finally {
            @unlink($temporary);
        }
    }

    /** @param array{added: array<int, string>, changed: array<int, string>, removed: array<int, string>} $diff */
    private function report(string $name, array $diff): void
    {
        echo $name . ':' . PHP_EOL;
        foreach (self::LABELS as $group => $label) {
            foreach ($diff[$group] as $file) {
                echo '  ' . $label . ': ' . $file . PHP_EOL;
            }
        }
        if (!array_filter($diff)) {
            echo '  модель соответствует схеме' . PHP_EOL;
        }
    }
}
