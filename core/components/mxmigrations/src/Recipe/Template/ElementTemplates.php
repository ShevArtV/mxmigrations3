<?php

/**
 * Рецепты без правки структуры базы: пустая заготовка, настройки, элементы.
 */

namespace MxMigrations\Recipe\Template;

use MxMigrations\Recipe\Platform;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class ElementTemplates extends TemplateGroup
{
    /** Поле с именем, если оно не `name`; ключ — имя класса без пространства имён. */
    private const NAME_FIELDS = [
        'modtemplate' => 'templatename',
        'modcategory' => 'category',
        'modcontext' => 'key',
        'modmenu' => 'text',
    ];

    public function render(string $recipe, array $params): string
    {
        if ($recipe === 'empty') {
            return $this->fill($this->emptyBody(), []);
        }
        if ($recipe === 'drop-settings') {
            return $this->fill($this->removalBody(), [
                'class' => $this->literal($this->className($params, Platform::SETTING_CLASS)),
                'names' => $this->literals($this->values($params, 'keys', 'ключи настроек через запятую')),
                'field' => $this->literal('key'),
            ]);
        }

        $class = $this->className($params, Platform::ELEMENT_CLASS);
        $parts = explode('\\', strtolower($class));

        return $this->fill($this->removalBody(), [
            'class' => $this->literal($class),
            'names' => $this->literals($this->values($params, 'names', 'имена элементов через запятую')),
            'field' => $this->literal(self::NAME_FIELDS[end($parts)] ?? 'name'),
        ]);
    }

    private function emptyBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
    $prefix = (string)$modx->getOption('table_prefix', null, 'modx_');

    /* Проверяйте ответ save() и remove(): если объект не прошёл проверку или отказал плагин,
       MODX только возвращает false. Ошибки SQL нет, и раннер сочтёт миграцию выполненной.

       if (!$object->save()) {
           throw new RuntimeException('Не сохранился …');
       }

       Ошибку SQL раннер заметит сам. Каждый запрос — отдельным вызовом query() или prepare().

       exit, die и незакрытая транзакция останавливают прогон как ошибка. Печать попадает
       в колонку output журнала. */

    echo 'Готово.' . PHP_EOL;
};
PHP;
    }

    private function removalBody(): string
    {
        return <<<'PHP'
return function ({{modx}} $modx): void {
    $className = {{class}};
    $field = {{field}};
    $names = {{names}};

    if (!$modx->getTableName($className) || !array_key_exists($field, (array)$modx->getFields($className))) {
        throw new RuntimeException('Нет класса ' . $className . ' с полем ' . $field
            . '. Класс стороннего пакета сначала подключите через addPackage().');
    }

    $total = 0;
    foreach ($names as $name) {
        $objects = $modx->getCollection($className, [$field => $name]);
        if (!$objects) {
            echo sprintf('%s «%s» — уже удалено.', $className, $name) . PHP_EOL;

            continue;
        }

        foreach ($objects as $object) {
            if (!$object->remove()) {
                throw new RuntimeException(sprintf('Не удалось удалить %s «%s».', $className, $name));
            }
        }

        /* Пересчёт после удаления: молча пропустить неудачу нельзя — запись осталась бы
           жить, а миграция считалась бы применённой. */
        $left = (int)$modx->getCount($className, [$field => $name]);
        if ($left > 0) {
            throw new RuntimeException(sprintf('%s «%s» не удалилось: осталось записей — %d.', $className, $name, $left));
        }

        $total += count($objects);
        echo sprintf('%s «%s» — удалено записей: %d.', $className, $name, count($objects)) . PHP_EOL;
    }

    if ($total > 0) {
        $modx->getCacheManager()->refresh();
    } else {
        echo '[WARN] Не удалено ничего. Если записи должны были быть, проверьте имена и класс.' . PHP_EOL;
    }

    echo sprintf('Готово: удалено записей — %d.', $total) . PHP_EOL;
};
PHP;
    }
}
