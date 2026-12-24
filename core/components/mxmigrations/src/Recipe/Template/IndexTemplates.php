<?php

/**
 * Рецепты для индексов: создать, удалить.
 */

namespace MxMigrations\Recipe\Template;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class IndexTemplates extends TemplateGroup
{
    private const YES = [true, '1', 'true', 'yes'];
    private const NO = [false, '0', 'false', 'no'];

    public function render(string $recipe, array $params): string
    {
        $literals = [
            'table' => $this->identifier($params, 'table', 'имя таблицы без префикса'),
            'index' => $this->identifier($params, 'name', 'имя индекса'),
        ];
        if ($recipe === 'drop-index') {
            return $this->fill($this->dropBody(), $literals);
        }

        $unique = $this->isUnique($params['unique'] ?? false);
        $columns = $this->columns($this->values($params, 'columns', 'колонки индекса через запятую, можно с длиной: name(50)'));
        $literals['columns'] = $columns;
        $literals['unique'] = $unique ? 'true' : 'false';
        $literals['keyword'] = $unique ? 'ADD UNIQUE INDEX' : 'ADD INDEX';

        return $this->fill(strtr($this->addBody(), ['{{guard}}' => $unique ? $this->uniqueGuard() : '']), $literals);
    }

    /** @param mixed $value */
    private function isUnique($value): bool
    {
        if (in_array($value, self::YES, true)) {
            return true;
        }
        if (in_array($value, self::NO, true)) {
            return false;
        }

        throw new \InvalidArgumentException('Ключ --unique — без значения либо true или false.');
    }

    /**
     * Колонки как литерал PHP: имя => длина префикса, 0 — вся колонка.
     *
     * @param array<int, string> $columns
     */
    private function columns(array $columns): string
    {
        $pairs = [];
        foreach ($columns as $column) {
            if (!preg_match('~^(.*?)(?:\((\d+)\))?$~Ds', $column, $match)) {
                $match = [$column, $column];
            }
            $pairs[] = $this->literal($this->assertIdentifier($match[1], 'columns')) . ' => ' . (int)($match[2] ?? 0);
        }

        return '[' . implode(', ', $pairs) . ']';
    }

    private function addBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
{{begin}}
    $index = {{index}};
    /* Колонка => длина префикса, 0 — вся колонка. */
    $columns = {{columns}};
    $unique = {{unique}};

    $current = $run('SHOW INDEX FROM `' . $table . '` WHERE Key_name = ' . $modx->quote($index))->fetchAll(PDO::FETCH_ASSOC);
    if ($current) {
        $have = [];
        foreach ($current as $row) {
            $have[(int)$row['Seq_in_index']] = $row['Column_name'] . ':' . (int)$row['Sub_part'];
        }
        ksort($have);
        $want = [];
        foreach ($columns as $column => $length) {
            $want[] = $column . ':' . $length;
        }
        if (array_values($have) !== $want || !(int)$current[0]['Non_unique'] !== $unique) {
            throw new RuntimeException(sprintf(
                'Индекс %s на %s уже есть, но другой: %s (%s). Удалите его рецептом drop-index или выберите другое имя.',
                $index,
                $table,
                implode(', ', $have),
                (int)$current[0]['Non_unique'] ? 'обычный' : 'уникальный'
            ));
        }
        echo $index . ' уже есть на ' . $table . ' — правка не нужна.' . PHP_EOL;

        return;
    }
{{guard}}
    $parts = [];
    foreach ($columns as $column => $length) {
        $parts[] = '`' . $column . '`' . ($length ? '(' . $length . ')' : '');
    }
    $run('ALTER TABLE `' . $table . '` {{keyword}} `' . $index . '` (' . implode(', ', $parts) . ')');

    echo $index . ' создан на ' . $table . '.' . PHP_EOL;
};
PHP;
    }

    /**
     * Проверка дубликатов перед уникальным ключом.
     *
     * Без неё миграция падает уже на проде — именно там, где дубликаты и заводятся.
     * Решение о том, что делать с найденными, за человеком: удалять чужие данные
     * миграция не вправе.
     */
    private function uniqueGuard(): string
    {
        return <<<'PHP'

    /* Уникальный ключ на таблице с дубликатами не встанет. Ищем их заранее, чтобы упасть
       здесь с понятным текстом, а не в середине ALTER на проде. NULL ключу не мешает. */
    $group = [];
    $filled = [];
    foreach ($columns as $column => $length) {
        $group[] = $length ? 'LEFT(`' . $column . '`, ' . $length . ')' : '`' . $column . '`';
        $filled[] = '`' . $column . '` IS NOT NULL';
    }
    $found = (int)$run(
        'SELECT COUNT(*) FROM (SELECT 1 FROM `' . $table . '` WHERE ' . implode(' AND ', $filled)
        . ' GROUP BY ' . implode(', ', $group) . ' HAVING COUNT(*) > 1) AS d'
    )->fetchColumn();
    if ($found > 0) {
        throw new RuntimeException(sprintf(
            'В %s есть %d групп дубликатов по (%s) — уникальный ключ не встанет.'
            . ' Разберитесь с данными и запустите снова.',
            $table,
            $found,
            implode(', ', array_keys($columns))
        ));
    }

PHP;
    }

    private function dropBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
{{begin}}
    $index = {{index}};

    if (!$run('SHOW INDEX FROM `' . $table . '` WHERE Key_name = ' . $modx->quote($index))->fetchAll()) {
        echo $index . ' на ' . $table . ' уже нет — правка не нужна.' . PHP_EOL;

        return;
    }

    $run('ALTER TABLE `' . $table . '` DROP INDEX `' . $index . '`');

    echo $index . ' удалён с ' . $table . '.' . PHP_EOL;
};
PHP;
    }
}
