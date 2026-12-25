<?php

namespace MxMigrations\Tests\Unit\Model;

use MxMigrations\Model\SchemaIndexes;
use PHPUnit\Framework\TestCase;

final class SchemaIndexesTest extends TestCase
{
    private \DOMDocument $document;
    private SchemaIndexes $indexes;

    protected function setUp(): void
    {
        $this->document = new \DOMDocument();
        $this->document->loadXML('<object>'
            . '<index alias="pair"><column key="a" null="false"/><column key="b"/></index>'
            . '<index alias="single"><column key="a" null="false"/></index>'
            . '<index alias="other"><column key="c" null="false"/></index></object>');
        $this->indexes = new SchemaIndexes($this->document->documentElement);
    }

    public function testRemovedColumnLeavesIndexesAndEmptyIndexDisappears(): void
    {
        $this->indexes->removeColumn('a');

        self::assertSame(['pair:b', 'other:c'], $this->columns('key'));
    }

    public function testNullIsChangedOnlyWhereItWasDeclared(): void
    {
        $this->indexes->setNullable('a', true);
        $this->indexes->setNullable('b', true);
        self::assertSame(['pair:true', 'pair:', 'single:true', 'other:false'], $this->columns('null'));
        self::assertFalse($this->column(1)->hasAttribute('null'));

        $this->indexes->setNullable('a', false);
        self::assertSame(['pair:false', 'pair:', 'single:false', 'other:false'], $this->columns('null'));
    }

    /** @return array<int, string> */
    private function columns(string $attribute): array
    {
        $result = [];
        foreach ($this->document->getElementsByTagName('index') as $index) {
            foreach ($index->getElementsByTagName('column') as $column) {
                $result[] = $index->getAttribute('alias') . ':' . $column->getAttribute($attribute);
            }
        }

        return $result;
    }

    private function column(int $index): \DOMElement
    {
        return $this->document->getElementsByTagName('column')->item($index);
    }
}
