<?php

/**
 * Рецепты для колонок: добавить, изменить, удалить.
 *
 * Определение сначала применяется к временной копии структуры, и колонки сравниваются в том
 * виде, в котором их показывает сервер: так `INT` и `int(11)`, `BOOL` и `tinyint(1)` — одно и
 * то же, а разница в DEFAULT, NULL или комментарии видна.
 */

namespace MxMigrations\Recipe\Template;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ColumnTemplates extends TemplateGroup
{
    /** Чтение колонки и временная копия таблицы с целевым определением. */
    private const COMPARE = <<<'PHP'
    $describe = static function (string $source) use ($run, $modx, $column) {
        $row = $run('SHOW FULL COLUMNS FROM `' . $source . '` WHERE Field = ' . $modx->quote($column))
            ->fetch(PDO::FETCH_ASSOC);

        return $row ? array_intersect_key($row, array_flip(['Type', 'Collation', 'Null', 'Default', 'Extra', 'Comment'])) : null;
    };
    $show = static function (array $state): string {
        $parts = [];
        foreach ($state as $name => $value) {
            $parts[] = $name . ': ' . ($value === null ? 'NULL' : ($value === '' ? '—' : $value));
        }

        return implode(', ', $parts);
    };
    /* Проба на пустой временной копии: ошибка в определении не тронет настоящую таблицу. */
    $target = static function (string $action) use ($run, $describe, $table): array {
        $run('DROP TEMPORARY TABLE IF EXISTS `mxm_probe`');
        $run('CREATE TEMPORARY TABLE `mxm_probe` LIKE `' . $table . '`');
        try {
            $run('ALTER TABLE `mxm_probe` ' . $action);

            return (array)$describe('mxm_probe');
        } finally {
            $run('DROP TEMPORARY TABLE IF EXISTS `mxm_probe`');
        }
    };
PHP;

    public function render(string $recipe, array $params): string
    {
        $literals = [
            'table' => $this->identifier($params, 'table', 'имя таблицы без префикса'),
            'column' => $this->identifier($params, 'column', 'имя колонки'),
        ];
        if ($recipe === 'drop-column') {
            return $this->fill($this->dropBody(), $literals);
        }

        $definition = $this->string($params, 'type', 'определение колонки, например "TINYINT(1) NOT NULL DEFAULT 0"');
        $literals['definition'] = $this->literal($definition);
        $literals['keep'] = $this->literals($this->unspecified($definition));
        $body = strtr($recipe === 'add-column' ? $this->addBody() : $this->modifyBody(), ['{{compare}}' => self::COMPARE]);

        return $this->fill($body, $literals);
    }

    /**
     * Свойства, о которых определение молчит. `MODIFY COLUMN` их бы снял, поэтому миграция
     * переносит их из текущей колонки.
     *
     * @return array<int, string>
     */
    private function unspecified(string $definition): array
    {
        /* Слова внутри значений и комментариев — не свойства колонки. */
        $text = (string)preg_replace('~\'(?:[^\'\\\\]|\'\'|\\\\.)*\'|"(?:[^"\\\\]|""|\\\\.)*"~s', "''", $definition);
        $isText = (bool)preg_match('~^\s*(?:national\s+)?(?:var)?char|^\s*(?:tiny|medium|long)?text|^\s*(?:enum|set)\b~i', $text);
        $patterns = [
            'null' => '~\bnull\b~i',
            'default' => '~\bdefault\b~i',
            'on update' => '~\bon\s+update\b~i',
            'auto_increment' => '~\bauto_increment\b~i',
            'comment' => '~\bcomment\b~i',
            'charset' => '~\b(?:character\s+set|charset|collate|ascii|unicode|binary)\b~i',
        ];
        $missing = ['—'];
        foreach ($patterns as $name => $pattern) {
            $mentioned = $name === 'null' ? preg_match($pattern, (string)preg_replace('~\bdefault\s+null\b~i', '', $text))
                : preg_match($pattern, $text);
            if (!$mentioned && ($name !== 'charset' || $isText)) {
                $missing[] = $name;
            }
        }

        return count($missing) > 1 ? array_slice($missing, 1) : $missing;
    }

    private function addBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
{{begin}}
    $column = {{column}};
    $definition = {{definition}};

{{compare}}

    $current = $describe($table);
    if ($current !== null) {
        $expected = $target('MODIFY COLUMN `' . $column . '` ' . $definition);
        if ($current != $expected) {
            throw new RuntimeException($column . ' уже есть в ' . $table . ', но с другим определением. Сейчас — '
                . $show($current) . '; нужно — ' . $show($expected) . '. Измените её рецептом modify-column.');
        }
        echo $column . ' уже есть в ' . $table . ' — правка не нужна.' . PHP_EOL;

        return;
    }

    $run('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);

    echo $column . ' добавлена в ' . $table . '.' . PHP_EOL;
};
PHP;
    }

    private function modifyBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
{{begin}}
    $column = {{column}};
    $definition = {{definition}};
    /* О чём определение молчит: MODIFY COLUMN это снял бы, поэтому переносим из текущей колонки. */
    $keep = {{keep}};

{{compare}}

    $current = $describe($table);
    if ($current === null) {
        throw new RuntimeException('Колонки ' . $column . ' нет в ' . $table . ' — менять нечего.');
    }

    $create = (string)$run('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
    preg_match('~^\s*`' . $column . '` (.+?),?$~m', $create, $match);
    $now = $match[1] ?? '';
    $string = "'(?:[^'\\\\]|''|\\\\.)*'";
    $patterns = [
        'charset' => '(?:CHARACTER SET \w+ ?)?(?:COLLATE \w+)?',
        'null' => 'NOT NULL',
        'default' => 'DEFAULT (?:' . $string . '|\((?:[^()]|\([^()]*\))*\)|[^\s,(]+(?:\([^)]*\))?)',
        'on update' => 'ON UPDATE \w+(?:\(\d*\))?',
        'auto_increment' => 'AUTO_INCREMENT',
        'comment' => 'COMMENT ' . $string,
    ];
    $action = 'MODIFY COLUMN `' . $column . '` ' . $definition;
    /* Слова внутри комментария и значений — не свойства: ищем свойство вне строк. */
    foreach ($patterns as $name => $pattern) {
        if (!in_array($name, $keep, true)) {
            continue;
        }
        preg_match_all('~' . $string . '(*SKIP)(*FAIL)|\b(?:' . $pattern . ')~', $now, $found);
        $kept = trim(implode('', array_filter(array_slice($found[0], 0, $name === 'charset' ? null : 1))));
        if ($kept !== '' && !($kept === 'DEFAULT NULL' && preg_match('~\bNOT\s+NULL\b~i', $definition))) {
            /* Кодировка в SQL стоит сразу после типа, остальное — в конце. */
            $action = $name === 'charset'
                ? (string)preg_replace('~^(MODIFY COLUMN `\w+` \w+(?:\s*\((?:' . $string . '|[^)])*\))?)~', '$1 ' . $kept, $action)
                : $action . ' ' . $kept;
        }
    }

    $expected = $target($action);
    if ($current == $expected) {
        echo $column . ' уже нужного вида — правка не нужна.' . PHP_EOL;

        return;
    }

    /* Строгий режим: сервер откажет, если значение не помещается в новый тип, а не обрежет его. */
    $mode = (string)$run('SELECT @@SESSION.sql_mode')->fetchColumn();
    $run('SET SESSION sql_mode = ' . $modx->quote(trim($mode . ',STRICT_ALL_TABLES', ',')));
    try {
        /* Округление чисел и отсечение времени ошибкой не считается даже в строгом режиме. */
        if ($current['Type'] !== $expected['Type']
            && preg_match('~^(?:\w*int|decimal|float|double|date|time|year|bit)~', $expected['Type'])) {
            $run('DROP TEMPORARY TABLE IF EXISTS `mxm_values`');
            $run('CREATE TEMPORARY TABLE `mxm_values` AS SELECT DISTINCT `' . $column . '` AS `was`, `'
                . $column . '` AS `new` FROM `' . $table . '` WHERE `' . $column . '` IS NOT NULL');
            try {
                $run('ALTER TABLE `mxm_values` MODIFY COLUMN `new` ' . $expected['Type'] . ' NULL');
                $lost = (int)$run('SELECT COUNT(*) FROM `mxm_values` WHERE NOT (`was` <=> `new`)')->fetchColumn();
            } finally {
                $run('DROP TEMPORARY TABLE IF EXISTS `mxm_values`');
            }
            if ($lost > 0) {
                throw new RuntimeException(sprintf(
                    'Тип %s исказит данные: в %s.%s изменятся значения (разных — %d). Приведите их заранее'
                    . ' или, если потеря допустима, уберите эту проверку из миграции.',
                    $expected['Type'],
                    $table,
                    $column,
                    $lost
                ));
            }
        }

        $run('ALTER TABLE `' . $table . '` ' . $action);
    } finally {
        $run('SET SESSION sql_mode = ' . $modx->quote($mode));
    }

    echo $column . '. Было — ' . $show($current) . '; стало — ' . $show((array)$describe($table)) . '.' . PHP_EOL;
};
PHP;
    }

    private function dropBody(): string
    {
        return <<<'PHP'
/*
 * Отката у миграций нет: DDL в MySQL не транзакционен, а данные удалённой колонки
 * не восстановить. Убедитесь, что колонка больше нигде не читается.
 */
return function ({{modx}} $modx): void {
{{begin}}
    $column = {{column}};

    $found = $run('SHOW COLUMNS FROM `' . $table . '` WHERE Field = ' . $modx->quote($column))->fetch();
    if (!$found) {
        echo $column . ' в ' . $table . ' уже нет — правка не нужна.' . PHP_EOL;

        return;
    }

    $run('ALTER TABLE `' . $table . '` DROP COLUMN `' . $column . '`');

    echo $column . ' удалена из ' . $table . '.' . PHP_EOL;
};
PHP;
    }
}
