<?php

/**
 * Индексы объекта в xPDO-схеме.
 */

namespace MxMigrations\Model;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class SchemaIndexes
{
    private \DOMElement $object;

    public function __construct(\DOMElement $object)
    {
        $this->object = $object;
    }

    /**
     * @param array<string, array{length: int, null: bool}> $columns
     */
    public function add(string $name, array $columns, bool $unique, bool $primary = false): void
    {
        $this->remove($name);
        $index = $this->element('index', [
            'alias' => $name,
            'name' => $name,
            'primary' => $primary ? 'true' : 'false',
            'unique' => $unique ? 'true' : 'false',
            'type' => 'BTREE',
        ]);
        foreach ($columns as $column => $options) {
            $index->appendChild($this->element('column', [
                'key' => (string)$column,
                'length' => $options['length'] ? (string)$options['length'] : '',
                'collation' => 'A',
                'null' => $options['null'] ? 'true' : 'false',
            ]));
        }
        foreach ($this->children($this->object, ['aggregate', 'composite']) as $relation) {
            $this->object->insertBefore($index, $relation);

            return;
        }
        $this->object->appendChild($index);
    }

    public function remove(string $name): void
    {
        foreach ($this->children($this->object, ['index']) as $index) {
            if ($index->getAttribute('alias') === $name || $index->getAttribute('name') === $name) {
                $this->object->removeChild($index);
            }
        }
    }

    /** Вместе с колонкой сервер убирает её из индексов, а индекс из неё одной — целиком. */
    public function removeColumn(string $column): void
    {
        foreach ($this->children($this->object, ['index']) as $index) {
            foreach ($this->children($index, ['column']) as $node) {
                if ($node->getAttribute('key') === $column) {
                    $index->removeChild($node);
                    if ($index->getElementsByTagName('column')->length === 0) {
                        $this->object->removeChild($index);
                    }
                }
            }
        }
    }

    public function setNullable(string $column, bool $nullable): void
    {
        foreach ($this->children($this->object, ['index']) as $index) {
            foreach ($this->children($index, ['column']) as $node) {
                if ($node->getAttribute('key') === $column && $node->hasAttribute('null')) {
                    $node->setAttribute('null', $nullable ? 'true' : 'false');
                }
            }
        }
    }

    /**
     * @param array<int, string> $names
     *
     * @return array<int, \DOMElement>
     */
    private function children(\DOMElement $parent, array $names): array
    {
        return array_values(array_filter(iterator_to_array($parent->childNodes, false), static function (\DOMNode $node) use ($names): bool {
            return $node instanceof \DOMElement && in_array($node->tagName, $names, true);
        }));
    }

    /** @param array<string, string> $attributes */
    private function element(string $name, array $attributes): \DOMElement
    {
        $element = $this->object->ownerDocument->createElement($name);
        foreach ($attributes as $key => $value) {
            $element->setAttribute($key, $value);
        }

        return $element;
    }
}
