<?php

/**
 * Рецепты для таблиц: удалить, создать из xPDO-схемы.
 */

namespace MxMigrations\Recipe\Template;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class TableTemplates extends TemplateGroup
{
    /** Есть ли таблица: LIKE не подходит, подчёркивание в нём — любой символ. */
    private const EXISTS = <<<'PHP'
    $exists = static function (string $table) use ($modx): bool {
        $statement = $modx->query(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = ' . $modx->quote($table)
        );
        if ($statement === false) {
            throw new RuntimeException('Не удалось проверить, есть ли таблица ' . $table . '.');
        }

        return (int)$statement->fetchColumn() > 0;
    };
PHP;

    public function render(string $recipe, array $params): string
    {
        if ($recipe === 'drop-tables') {
            $tables = $this->values($params, 'tables', 'имена таблиц без префикса через запятую');
            foreach ($tables as $table) {
                $this->assertIdentifier($table, 'tables');
            }

            return $this->fill($this->dropBody(), ['exists' => self::EXISTS, 'tables' => $this->literals($tables)]);
        }

        $classes = $this->values($params, 'classes', 'классы xPDO из схемы компонента через запятую');
        foreach ($classes as $class) {
            $this->className(['class' => $class], '');
        }

        return $this->fill($this->createBody(), ['exists' => self::EXISTS, 'classes' => $this->literals($classes)]
            + $this->packageLiterals($params));
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, string>
     */
    private function packageLiterals(array $params): array
    {
        return [
            'package' => $this->literal($this->string($params, 'package', 'PSR-4 пакет модели')),
            'modelPath' => $this->literal($this->string($params, 'model-path', 'путь к каталогу src модели')),
            'namespacePrefix' => $this->literal(
                $this->string($params, 'namespace-prefix', 'корневой PSR-4 namespace модели')
            ),
        ];
    }

    private function dropBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
    $prefix = (string)$modx->getOption('table_prefix', null, 'modx_');
    $tables = {{tables}};

{{exists}}

    $dropped = 0;
    foreach ($tables as $table) {
        $full = $prefix . $table;
        if (!$exists($full)) {
            if ($prefix !== '' && strpos($table, $prefix) === 0) {
                throw new RuntimeException('Имя ' . $table . ' уже содержит префикс ' . $prefix . ' — укажите его без префикса.');
            }
            echo $full . ' — таблицы уже нет.' . PHP_EOL;

            continue;
        }

        if ($modx->exec('DROP TABLE `' . $full . '`') === false || $exists($full)) {
            throw new RuntimeException('Не удалось удалить таблицу ' . $full . '.');
        }

        echo $full . ' — удалена.' . PHP_EOL;
        $dropped++;
    }

    if ($dropped === 0) {
        echo '[WARN] Не удалено ничего. Если таблицы должны были быть, проверьте имена.' . PHP_EOL;
    }
    echo sprintf('Готово: удалено таблиц — %d.', $dropped) . PHP_EOL;
};
PHP;
    }

    private function createBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
    $classes = {{classes}};
    $package = {{package}};
    $modelPath = {{modelPath}};
    $namespacePrefix = {{namespacePrefix}};

    if (!$modx->addPackage($package, $modelPath, null, $namespacePrefix)) {
        throw new RuntimeException('Не удалось подключить xPDO-пакет ' . $package . ' из ' . $modelPath . '.');
    }

    $manager = $modx->getManager();
    if (!$manager) {
        throw new RuntimeException('xPDO manager недоступен — таблицы создать нечем.');
    }

{{exists}}

    $created = 0;
    $existed = 0;
    foreach ($classes as $class) {
        $name = $modx->getTableName($class);
        if (!$name) {
            throw new RuntimeException("Класс {$class} не найден в схеме — проверьте model/schema.");
        }
        $parts = explode('.', str_replace('`', '', $name));
        $table = (string)end($parts);

        if ($exists($table)) {
            echo '  ' . $table . ' уже есть, структура не проверялась' . PHP_EOL;
            $existed++;

            continue;
        }

        if (!$manager->createObjectContainer($class) || !$exists($table)) {
            throw new RuntimeException("Не удалось создать таблицу {$table} для {$class}.");
        }

        echo '  создана ' . $table . PHP_EOL;
        $created++;
    }

    echo sprintf('Готово: создано %d, уже было %d.', $created, $existed) . PHP_EOL;
};
PHP;
    }
}
