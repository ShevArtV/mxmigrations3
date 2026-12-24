<?php

namespace MxMigrations\Model;

final class SchemaDocument
{
    private \DOMDocument $document;

    public function __construct(string $path)
    {
        if (!class_exists('DOMDocument')) {
            throw new \RuntimeException('Для работы с xPDO-схемами требуется PHP-расширение DOM.');
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Не удалось прочитать xPDO-схему: ' . $path);
        }
        $this->document = new \DOMDocument();
        $this->document->preserveWhiteSpace = true;
        if (!@$this->document->loadXML($contents)) {
            throw new \RuntimeException('Некорректный XML в схеме: ' . $path);
        }
        $this->assertNames($path);
    }

    public function getPackage(): string
    {
        return trim((string)$this->document->documentElement->getAttribute('package'), '\\');
    }

    public function classForTable(string $table): ?string
    {
        foreach ($this->objects() as $object) {
            if ($object->getAttribute('table') === $table) {
                return $object->getAttribute('class');
            }
        }

        return null;
    }

    /** @param array<string, mixed> $change */
    public function apply(array $change): void
    {
        $object = $this->object($this->classForTable((string)($change['table'] ?? '')) ?: (string)$change['class']);
        $indexes = new SchemaIndexes($object);
        switch ((string)$change['recipe']) {
            case 'add-column':
            case 'modify-column':
                $this->applyColumn($object, $change);
                break;
            case 'drop-column':
                $field = $this->field($object, (string)$change['column']);
                if ($field) {
                    $object->removeChild($field);
                }
                $indexes->removeColumn((string)$change['column']);
                break;
            case 'add-index':
                $columns = [];
                foreach (IndexDefinition::columns((array)$change['columns']) as $column => $length) {
                    $columns[$column] = ['length' => $length, 'null' => $this->isNullable($object, (string)$column)];
                }
                $indexes->add((string)$change['name'], $columns, !empty($change['unique']));
                break;
            case 'drop-index':
                $indexes->remove((string)$change['name']);
        }
    }

    /**
     * Можно ли по изменению узнать, какой станет колонка: у поля, которого нет в схеме,
     * свойства, о которых определение молчит, взять неоткуда.
     *
     * @param array<string, mixed> $change
     */
    public function assertDescribes(array $change): void
    {
        $object = $this->object((string)$change['class']);
        if ($change['recipe'] !== 'modify-column' || $this->field($object, (string)$change['column'])) {
            return;
        }
        $unknown = array_intersect((new SqlColumnDefinition((string)$change['type']))->getUnspecified(), ['null', 'default']);
        if ($unknown) {
            throw new \RuntimeException('Поля ' . $change['column'] . ' нет у объекта ' . $change['class'] . ' в схеме, и по --type не видно: '
                . implode(', ', $unknown) . '. Добавьте поле в схему таким, какое оно в базе, или назовите эти свойства в --type.');
        }
    }

    /** @param array<string, mixed> $change */
    private function applyColumn(\DOMElement $object, array $change): void
    {
        $column = (string)$change['column'];
        $definition = new SqlColumnDefinition((string)$change['type']);
        $field = $this->field($object, $column);
        if (!$field) {
            $field = $this->document->createElement('field');
            $field->setAttribute('key', $column);
            $this->insertBeforeMetadata($object, $field);
        }
        $current = [];
        foreach ($field->attributes as $attribute) {
            $current[$attribute->nodeName] = $attribute->nodeValue;
        }
        $attributes = (new SqlFieldDefinition())->merge($current, $definition, $change['recipe'] === 'add-column');
        foreach (array_keys(array_diff_key($current, $attributes)) as $name) {
            $field->removeAttribute((string)$name);
        }
        foreach ($attributes as $name => $value) {
            $field->setAttribute($name, $value);
        }

        $indexes = new SchemaIndexes($object);
        $nullable = $this->isNullable($object, $column);
        $indexes->setNullable($column, $nullable);
        foreach (['primary' => 'PRIMARY', 'unique' => $column] as $property => $name) {
            if ($definition->has($property)) {
                $indexes->add($name, [$column => ['length' => 0, 'null' => $nullable]], true, $property === 'primary');
            }
        }
    }

    /** Поле может быть описано у родителя: в этой же схеме или в базовом классе xPDO. */
    private function isNullable(\DOMElement $object, string $column): bool
    {
        $class = $object->getAttribute('class');
        $seen = [];
        while (true) {
            $field = $this->field($object, $column);
            if ($field) {
                return !in_array(strtolower($field->getAttribute('null')), ['false', '0'], true);
            }
            $seen[] = $object->getAttribute('class');
            $parent = ltrim($object->getAttribute('extends') ?: $this->document->documentElement->getAttribute('baseClass'), '\\');
            $object = null;
            foreach ($this->objects() as $candidate) {
                $name = $candidate->getAttribute('class');
                if (!in_array($name, $seen, true) && in_array($parent, [$name, $this->getPackage() . '\\' . $name], true)) {
                    $object = $candidate;
                }
            }
            if ($object) {
                continue;
            }
            /* Поля чужого базового класса схема не описывает; у xPDO они известны: id либо никаких. */
            if (!preg_match('~(?:^|\\\\)xPDO(Simple)?Object$~', $parent, $match) || ($column === 'id' && isset($match[1]))) {
                return false;
            }

            throw new \RuntimeException('Колонки ' . $column . ' нет у объекта ' . $class . '.');
        }
    }

    /** Имена из схемы становятся именами файлов и классов, поэтому проверяются до сборки. */
    private function assertNames(string $path): void
    {
        $name = '[A-Za-z_]\w*';
        $qualified = '~^(?:\\\\?' . $name . '(?:[\\\\.]' . $name . ')*)?$~D';
        $root = $this->document->documentElement;
        $values = [
            ['package', $root->getAttribute('package'), '~^(?:\\\\?' . $name . '(?:[\\\\./]' . $name . ')*\\\\?)?$~D'],
            ['platform', $root->getAttribute('platform'), '~^\w*$~D'],
            ['baseClass', $root->getAttribute('baseClass'), $qualified],
        ];
        foreach ($this->objects() as $object) {
            $values[] = ['class', $object->getAttribute('class') ?: '?', $qualified];
            $values[] = ['extends', $object->getAttribute('extends'), $qualified];
            $values[] = ['table', $object->getAttribute('table'), '~^[\w$-]*$~Du'];
        }
        foreach ($values as [$attribute, $value, $pattern]) {
            if (!preg_match($pattern, $value)) {
                throw new \RuntimeException('Недопустимое значение ' . $attribute . '="' . $value . '" в схеме ' . $path . '.');
            }
        }
    }

    public function save(string $path): void
    {
        $contents = $this->document->saveXML();
        if ($contents === false) {
            throw new \RuntimeException('Не удалось собрать XML-схему.');
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог: ' . $dir);
        }
        if (@file_put_contents($path, $contents) === false) {
            throw new \RuntimeException('Не удалось записать xPDO-схему: ' . $path);
        }
    }

    /** @return array<int, \DOMElement> */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->document->getElementsByTagName('object') as $object) {
            if ($object instanceof \DOMElement) { $objects[] = $object; }
        }
        return $objects;
    }

    private function object(string $class): \DOMElement
    {
        foreach ($this->objects() as $object) {
            if ($object->getAttribute('class') === $class) { return $object; }
        }
        throw new \RuntimeException('Объект ' . $class . ' не найден в xPDO-схеме.');
    }

    private function field(\DOMElement $object, string $key): ?\DOMElement
    {
        foreach ($object->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->tagName === 'field' && $node->getAttribute('key') === $key) {
                return $node;
            }
        }
        return null;
    }

    private function insertBeforeMetadata(\DOMElement $object, \DOMElement $node): void
    {
        foreach ($object->childNodes as $child) {
            if ($child instanceof \DOMElement && in_array($child->tagName, ['index', 'aggregate', 'composite'], true)) {
                $object->insertBefore($node, $child);
                return;
            }
        }
        $object->appendChild($node);
    }
}
