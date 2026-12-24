<?php

/**
 * Команда `new`: миграция по рецепту и, если нужно, изменение модели.
 */

namespace MxMigrations\Cli;

use MxMigrations\Config\ProjectConfig;
use MxMigrations\Core\MigrationWriter;
use MxMigrations\Model\SchemaCoordinator;
use MxMigrations\Recipe\MigrationGenerator;
use MxMigrations\Recipe\RecipeRegistry;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class GenerateCommand
{
    private ProjectConfig $config;
    private RecipeRegistry $recipes;

    public function __construct(ProjectConfig $config, RecipeRegistry $recipes)
    {
        $this->config = $config;
        $this->recipes = $recipes;
    }

    /** @param array<string, string|true> $options ключи рецепта и purpose */
    public function run(string $slug, string $recipe, ?string $model, array $options, bool $write): int
    {
        $this->assertOptions($recipe, $options);
        $writer = new MigrationWriter($this->config->getMigrationsPath(), null, $this->config->getLabelTimezone());
        $result = (new MigrationGenerator($writer, $this->recipes))->generate($slug, $recipe, $options, false);
        $schemaArguments = $options;
        if ($model !== null) {
            $schemaArguments['model'] = $model;
        }
        $coordinator = new SchemaCoordinator($this->config);
        $prepared = $coordinator->prepare($result['name'], $recipe, $schemaArguments);

        if (!$write) {
            echo 'Будет создана: ' . $result['name'] . PHP_EOL . PHP_EOL . $result['body'];
            echo PHP_EOL . 'Для записи добавьте --apply.' . PHP_EOL;

            return 0;
        }

        $path = $writer->writeNamed($result['name'], $result['body']);
        try {
            if ($prepared !== null) {
                $coordinator->commit($prepared);
            }
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        echo 'Создана миграция: ' . $path . PHP_EOL;
        $guard = WebGuard::protect($this->config->getMigrationsPath());
        if ($guard !== null) {
            echo 'Каталог закрыт от запросов из браузера: ' . $guard . ' (добавьте файл в репозиторий).' . PHP_EOL;
        }
        if ($prepared !== null) {
            echo 'Изменение модели: ' . $prepared['model']->getName()
                . ($prepared['model']->usesOverlay() ? ' (проектное наложение)' : ' (XML-схема)') . PHP_EOL;
            echo 'После успешного up выполните model:build --model='
                . $prepared['model']->getName() . ' --apply.' . PHP_EOL;
        }

        return 0;
    }

    /** @param array<string, string|true> $options */
    private function assertOptions(string $recipe, array $options): void
    {
        $known = $this->recipes->get($recipe)->getOptions();
        $unknown = array_diff(array_keys($options), array_keys($known), ['purpose']);
        if ($unknown) {
            throw new UsageException('Рецепт ' . $recipe . ' не знает ключ --' . reset($unknown) . '. '
                . ($known ? 'Его ключи: --' . implode(', --', array_keys($known)) . '.' : 'Своих ключей у него нет.'));
        }
    }
}
