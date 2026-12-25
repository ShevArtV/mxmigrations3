<?php

/**
 * Связывает команду с её исполнителем. MODX поднимается только там, где он нужен.
 */

namespace MxMigrations\Cli;

use MxMigrations\Config\ProjectConfig;
use MxMigrations\Core\MigrationRunner;
use MxMigrations\Platform\Modx3\ModelBuilder;
use MxMigrations\Platform\Modx3\Site;
use MxMigrations\Recipe\RecipeRegistry;
use MxMigrations\Recipe\RecipeRegistryFactory;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class Application
{
    private ProjectConfig $config;
    private ?RecipeRegistry $recipes = null;
    private ?Site $site = null;

    public function __construct(ProjectConfig $config)
    {
        $this->config = $config;
    }

    /** @param array<int, string> $argv аргументы без имени скрипта */
    public function run(array $argv): int
    {
        return $this->execute(new CommandLine($argv));
    }

    public function execute(CommandLine $line): int
    {
        $help = $line->getHelp();
        if ($help !== null) {
            echo $help;

            return 0;
        }

        /* В stderr: stdout разбирают deploy-скрипты. */
        foreach ($this->config->getWarnings() as $warning) {
            fwrite(STDERR, '[WARN] ' . $warning . PHP_EOL);
        }
        $names = $line->getArguments();
        switch ($line->getCommand()) {
            case 'recipe:list':
                return $this->listRecipes();
            case 'recipe:help':
                return $this->describeRecipe($names[0]);
            case 'new':
                $options = $line->getExtra();
                if ($line->has('purpose')) {
                    $options['purpose'] = (string)$line->get('purpose');
                }
                if ($line->has('apply')) {
                    $this->checkUser($line, new Site($this->config));
                }

                return (new GenerateCommand($this->config, $this->recipes()))->run(
                    $names[0],
                    $line->get('recipe') ?? 'empty',
                    $line->get('model'),
                    $options,
                    $line->has('apply')
                );
            case 'model:build':
                $runner = $this->runner($line);

                return (new ModelBuildCommand($this->config, $runner, new ModelBuilder($this->site->modx())))
                    ->run($line->get('model'), $line->has('apply'));
            case 'status':
                return $this->runCommands($line)->status($line->has('strict'));
            case 'up':
                MigrationRunner::assertAppliedBy($this->appliedBy($line));

                return $this->runCommands($line)
                    ->up($line->has('dry-run'), $line->has('allow-out-of-order'), $this->appliedBy($line));
            case 'baseline':
                return $this->journalCommands($line)->baseline($names, $line->has('failed'));
            case 'journal:clean':
                return $this->journalCommands($line)->clean($names);
            case 'journal:accept':
                return $this->journalCommands($line)->accept($names);
            case 'journal:resolve':
                if ($line->get('as') === null) {
                    throw new UsageException('Укажите решение: --as=applied — изменения внесены, --as=retry — выполнить заново.');
                }

                return $this->journalCommands($line)->resolve($names[0], (string)$line->get('as'));
        }

        throw new UsageException('Неизвестная команда: ' . $line->getCommand() . '.');
    }

    private function listRecipes(): int
    {
        foreach ($this->recipes()->all() as $recipe) {
            printf("%-32s %s\n", $recipe->getName(), $recipe->getDescription());
        }

        return 0;
    }

    private function describeRecipe(string $name): int
    {
        $recipe = $this->recipes()->get($name);
        echo $recipe->getName() . ' — ' . $recipe->getDescription() . PHP_EOL;
        foreach ($recipe->getOptions() as $option => $description) {
            echo '  --' . $option . '  ' . $description . PHP_EOL;
        }

        return 0;
    }

    private function runCommands(CommandLine $line): RunCommands
    {
        return new RunCommands($this->runner($line), $this->config->isStrictOrder());
    }

    private function journalCommands(CommandLine $line): JournalCommands
    {
        return new JournalCommands($this->runner($line), $this->appliedBy($line), $line->has('apply'));
    }

    private function runner(CommandLine $line): MigrationRunner
    {
        /* Автозагрузка проекта нужна и миграциям, не только рецептам. */
        $this->recipes();
        $this->site = new Site($this->config);
        $this->checkUser($line, $this->site);

        return $this->site->runner();
    }

    private function checkUser(CommandLine $line, Site $site): void
    {
        if ($this->config->getPolicy()->checksUser() && !$line->has('allow-any-user')) {
            $warning = UserCheck::assert($site->corePath());
            if ($warning !== null) {
                fwrite(STDERR, '[WARN] ' . $warning . PHP_EOL);
            }
        }
    }

    private function recipes(): RecipeRegistry
    {
        if ($this->recipes === null) {
            $this->recipes = (new RecipeRegistryFactory())->create($this->config);
        }

        return $this->recipes;
    }

    private function appliedBy(CommandLine $line): string
    {
        $default = trim((string)get_current_user() . '@' . (string)gethostname(), '@');

        return $line->get('by') ?? mb_substr($default, 0, MigrationRunner::MAX_APPLIED_BY, 'UTF-8');
    }
}
