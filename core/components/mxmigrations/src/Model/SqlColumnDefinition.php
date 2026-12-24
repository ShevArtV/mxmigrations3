<?php

/**
 * Определение колонки из ключа `--type`: тип и свойства, которые в нём названы.
 *
 * Разбор один на базу и модель: по нему рецепт решает, что перенести из текущей колонки, а
 * схема — какие атрибуты поля менять. Слова внутри строк и скобок свойствами не считаются.
 */

namespace MxMigrations\Model;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class SqlColumnDefinition
{
    private const ALIASES = [
        'integer' => 'int', 'int4' => 'int', 'int1' => 'tinyint', 'int2' => 'smallint', 'int3' => 'mediumint',
        'middleint' => 'mediumint', 'int8' => 'bigint', 'bool' => 'tinyint', 'boolean' => 'tinyint', 'serial' => 'bigint',
        'dec' => 'decimal', 'numeric' => 'decimal', 'fixed' => 'decimal', 'real' => 'double', 'float4' => 'float',
        'float8' => 'double', 'character' => 'char', 'nchar' => 'char', 'nvarchar' => 'varchar', 'varcharacter' => 'varchar',
    ];
    private const FAMILIES = [
        'tinyint' => 'tinyint', 'smallint' => 'integer', 'mediumint' => 'integer', 'int' => 'integer', 'bigint' => 'integer',
        'decimal' => 'float', 'float' => 'float', 'double' => 'float', 'bit' => 'bit',
        'datetime' => 'datetime', 'timestamp' => 'datetime', 'date' => 'date', 'time' => 'time', 'year' => 'year',
        'binary' => 'binary', 'varbinary' => 'binary', 'tinyblob' => 'binary', 'blob' => 'binary',
        'mediumblob' => 'binary', 'longblob' => 'binary',
    ];
    private const NOW = '~^(?:current_timestamp|now|localtime|localtimestamp)$~i';

    private string $sql;
    private SqlTokens $tokens;
    private string $name = '';
    private ?string $precision = null;
    private int $typeEnd = 0;
    private int $positionStart;
    /** @var array<string, string|null> названное свойство => значение */
    private array $properties = [];

    public function __construct(string $sql)
    {
        $this->sql = trim($sql);
        $this->positionStart = strlen($this->sql);
        $this->tokens = new SqlTokens($this->sql);
        $this->readOptions($this->readType());
    }

    /** Тип, каким его показывает сервер: `INTEGER` — `int`, `BOOL` — `tinyint`. */
    public function getType(): string
    {
        return self::canonical($this->name);
    }

    public function getPrecision(): ?string
    {
        return $this->isBoolean() ? '1' : $this->precision;
    }

    /** Записан ли тип словом `BOOL` или `BOOLEAN`. */
    public function isBoolean(): bool
    {
        return strncasecmp($this->name, 'bool', 4) === 0;
    }

    public static function family(string $type): string
    {
        return self::FAMILIES[self::canonical($type)] ?? 'string';
    }

    public function isNumeric(): bool
    {
        return in_array(self::family($this->name), ['tinyint', 'integer', 'float'], true);
    }

    /** Есть ли у типа кодировка: у JSON и двоичных её нет. */
    public function isText(): bool
    {
        return (bool)preg_match('~^(?:(?:var)?char|(?:tiny|medium|long)?text|enum|set)$~', $this->getType());
    }

    public function has(string $property): bool
    {
        return array_key_exists($property, $this->properties);
    }

    /** Значение свойства; null — не названо либо `DEFAULT NULL` или выражение. */
    public function get(string $property): ?string
    {
        return $this->properties[$property] ?? null;
    }

    /**
     * Свойства, о которых определение молчит и которые есть смысл перенести на новый тип.
     *
     * @return array<int, string>
     */
    public function getUnspecified(): array
    {
        $generated = $this->has('as');
        $fits = [
            'unsigned' => $this->isNumeric(),
            'null' => !$generated,
            'default' => !$generated && $this->allowsDefault(),
            'on update' => !$generated && self::family($this->name) === 'datetime',
            'auto_increment' => !$generated && $this->isNumeric(),
            'comment' => true,
            'charset' => $this->isText(),
        ];

        return array_values(array_filter(array_keys(array_filter($fits)), function (string $name): bool {
            return !$this->has($name);
        }));
    }

    public function getTypeSql(): string
    {
        return substr($this->sql, 0, $this->typeEnd);
    }

    /** Всё после типа, кроме места колонки. */
    public function getOptionsSql(): string
    {
        return trim(substr($this->sql, $this->typeEnd, $this->positionStart - $this->typeEnd));
    }

    /** `FIRST` или `AFTER …`: стоит последним, свойства дописываются перед ним. */
    public function getPositionSql(): string
    {
        return substr($this->sql, $this->positionStart);
    }

    /** Значение по умолчанию у TEXT, BLOB и JSON MySQL не принимает. */
    private function allowsDefault(): bool
    {
        return !preg_match('~text$|blob$|^json$|^geometry|point$|linestring$|polygon$|collection$~', $this->getType());
    }

    private static function canonical(string $type): string
    {
        $type = strtolower(trim($type));

        return self::ALIASES[$type] ?? $type;
    }

    /** @return int номер первого слова после типа */
    private function readType(): int
    {
        $at = 0;
        if ($this->tokens->is($at, 'national')) {
            $at++;
        }
        if ($this->tokens->kind($at) !== 'word' || !preg_match('~^[a-z]\w*$~Di', $this->tokens->text($at))) {
            throw $this->tokens->error('не найден тип');
        }
        $this->name = strtolower($this->tokens->text($at++));
        if ($this->tokens->is($at, 'varying') || ($this->name === 'nchar' && $this->tokens->is($at, 'varchar'))) {
            $this->name = 'varchar';
            $at++;
        } elseif ($this->name === 'double' && $this->tokens->is($at, 'precision')) {
            $at++;
        }
        if ($this->tokens->is($at, '(')) {
            $end = $this->tokens->skipParentheses($at);
            $from = $this->tokens->end($at);
            $precision = trim(substr($this->sql, $from, $this->tokens->start($end - 1) - $from));
            $this->precision = $precision === '' ? null : $precision;
            $at = $end;
        }
        $this->typeEnd = $this->tokens->end($at - 1);
        if ($this->name === 'serial') {
            $this->properties = ['unsigned' => 'unsigned', 'null' => 'false', 'auto_increment' => '', 'unique' => ''];
        }

        return $at;
    }

    private function readOptions(int $at): void
    {
        while ($this->tokens->kind($at) !== '') {
            if ($this->tokens->is($at, '(')) {
                $at = $this->tokens->skipParentheses($at);
                continue;
            }
            $word = $this->tokens->kind($at) === 'word' ? strtolower($this->tokens->text($at)) : '';
            $at++;
            if ($word === 'not' && $this->tokens->is($at, 'null')) {
                $this->properties['null'] = 'false';
                $at++;
            } elseif ($word === 'null') {
                $this->properties['null'] = 'true';
            } elseif ($word === 'default') {
                $at = $this->readDefault($at);
            } elseif ($word === 'on' && $this->tokens->is($at, 'update') && preg_match(self::NOW, $this->tokens->text($at + 1))) {
                $this->properties['on update'] = 'CURRENT_TIMESTAMP';
                $at += 2;
            } elseif (in_array($word, ['unsigned', 'signed', 'zerofill'], true)) {
                $value = ['unsigned' => 'unsigned', 'signed' => '', 'zerofill' => 'unsigned zerofill'][$word];
                $this->properties['unsigned'] = max($value, $this->properties['unsigned'] ?? '');
            } elseif ($word === 'auto_increment' || $word === 'as' || $word === 'unique') {
                $this->properties[$word] = '';
            } elseif ($word === 'primary' || ($word === 'key' && !$this->tokens->is($at - 2, 'unique'))) {
                $this->properties['primary'] = '';
                $this->properties['null'] = 'false';
                $at += $this->tokens->is($at, 'key') ? 1 : 0;
            } elseif ($word === 'comment') {
                $this->properties['comment'] = $this->tokens->readString($at);
            } elseif (in_array($word, ['character', 'char', 'charset', 'collate', 'ascii', 'unicode', 'binary'], true)) {
                $at = $this->readCharset($at - 1);
            } elseif ($word === 'references' || $word === 'constraint') {
                $at++;
            } elseif ($word === 'first' || $word === 'after') {
                $this->positionStart = $this->tokens->start($at - 1);

                return;
            }
        }
    }

    private function readCharset(int $at): int
    {
        $from = $this->tokens->start($at);
        if ($this->tokens->is($at + 1, 'set')) {
            $at += 2;
        } elseif ($this->tokens->is($at, 'charset') || $this->tokens->is($at, 'collate')) {
            $at++;
        }
        $text = substr($this->sql, $from, $this->tokens->end($at) - $from);
        $this->properties['charset'] = trim(($this->properties['charset'] ?? '') . ' ' . $text);

        return $at + 1;
    }

    private function readDefault(int $at): int
    {
        $this->properties['default'] = null;
        $kind = $this->tokens->kind($at);
        $text = $this->tokens->text($at);
        if ($text === '(') {
            return $this->tokens->skipParentheses($at);
        }
        if ($kind === 'number') {
            $this->properties['default'] = ltrim($text, '+');

            return $at + 1;
        }
        if ($kind === 'word') {
            $word = strtolower($text);
            if ($this->tokens->kind($at + 1) === 'string' && ($word === 'b' || $word === 'x' || $word[0] === '_')) {
                $at++;
                $value = $this->tokens->readString($at);
                $this->properties['default'] = $word === 'b' ? (string)bindec($value)
                    : ($word === 'x' ? (string)pack('H*', $value) : $value);

                return $at;
            }
            if (preg_match(self::NOW, $text)) {
                $this->properties['default'] = 'CURRENT_TIMESTAMP';
            } elseif ($word === 'true' || $word === 'false') {
                $this->properties['default'] = $word === 'true' ? '1' : '0';
            }

            return $at + 1;
        }
        if ($kind === 'string') {
            $this->properties['default'] = $this->tokens->readString($at);

            return $at;
        }

        throw $this->tokens->error('после DEFAULT нет значения');
    }
}
