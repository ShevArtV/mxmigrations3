<?php

/**
 * Команды `status` и `up`.
 */

namespace MxMigrations\Cli;

use MxMigrations\Core\MigrationRunner;
use MxMigrations\Core\PlanReport;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class RunCommands
{
    private MigrationRunner $runner;
    private bool $strictOrder;

    public function __construct(MigrationRunner $runner, bool $strictOrder)
    {
        $this->runner = $runner;
        $this->strictOrder = $strictOrder;
    }

    public function status(bool $strict): int
    {
        $plan = $this->runner->plan();
        foreach (['pending', 'drifted', 'missing', 'outOfOrder', 'renamed', 'interrupted', 'applied'] as $group) {
            echo $group . ': ' . count($plan[$group]) . PHP_EOL;
        }
        foreach ($plan['drifted'] as $item) {
            echo '[DRIFTED] ' . $item['record']->getName() . ' — файл изменён после применения' . PHP_EOL;
        }
        foreach (PlanReport::recordNames($plan['missing']) as $name) {
            echo '[MISSING] ' . $name . ' — запись есть, файла нет' . PHP_EOL;
        }
        foreach (PlanReport::warnings($plan, $this->strictOrder, false) as $warning) {
            echo '[WARN] ' . $warning . PHP_EOL;
        }
        foreach ($plan['errors'] as $error) {
            echo '[ERR] ' . $error . PHP_EOL;
        }
        if ($plan['errors']) {
            return 2;
        }
        /* Порядок — проблема только в строгом режиме. */
        $problems = $plan['pending'] || $plan['drifted'] || $plan['missing']
            || ($plan['outOfOrder'] && $this->strictOrder);

        return $strict && $problems ? 2 : 0;
    }

    public function up(bool $dryRun, bool $allowOutOfOrder, string $appliedBy): int
    {
        $result = $this->runner->up($dryRun, false, $appliedBy, $allowOutOfOrder);
        foreach ($result['warnings'] as $warning) {
            echo '[WARN] ' . $warning . PHP_EOL;
        }
        foreach ($result['renamed'] as $line) {
            echo '[RENAMED] ' . $line . PHP_EOL;
        }
        foreach ($result['executed'] as $migration) {
            echo ($result['dryRun'] ? '[DRY] ' : '[OK] ') . $migration['name'] . PHP_EOL;
            if ($migration['output'] !== '') {
                echo '    ' . str_replace("\n", "\n    ", $migration['output']) . PHP_EOL;
            }
        }
        /* Ошибки сухого прогона идут в stdout: deploy-скрипты читают его и глушат stderr. */
        foreach ($result['errors'] as $error) {
            echo '[ERR] ' . $error . PHP_EOL;
        }
        if ($result['errors']) {
            return 2;
        }
        if ($result['failed'] !== null) {
            fwrite(STDERR, '[FAILED] ' . $result['failed']['name'] . ': ' . $result['failed']['error'] . PHP_EOL);
            if ($result['skipped']) {
                fwrite(STDERR, 'Не запускались: ' . implode(', ', $result['skipped']) . PHP_EOL);
            }

            return 1;
        }
        if (!$result['executed']) {
            echo 'Нечего применять.' . PHP_EOL;
        }

        return 0;
    }
}
