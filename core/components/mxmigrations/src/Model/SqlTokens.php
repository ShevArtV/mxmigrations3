<?php

/**
 * Определение колонки по словам: строки, имена, числа и скобки — отдельно от ключевых слов.
 */

namespace MxMigrations\Model;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
final class SqlTokens
{
    private const PATTERN = '~\G(?:(\s+|/\*.*?\*/)|(\'(?:[^\'\\\\]|\'\'|\\\\.)*\'|"(?:[^"\\\\]|""|\\\\.)*")|(`(?:[^`]|``)*`)'
        . '|([+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?(?![\w$]))|([\w$\x80-\xff]+)|(.))~is';

    private string $sql;
    /** @var array<int, array{0: string, 1: string, 2: int}> вид, текст, смещение */
    private array $tokens = [];

    public function __construct(string $sql)
    {
        $this->sql = $sql;
        $kinds = [1 => 'space', 2 => 'string', 3 => 'name', 4 => 'number', 5 => 'word', 6 => 'sign'];
        $offset = 0;
        $depth = 0;
        while ($offset < strlen($this->sql) && preg_match(self::PATTERN, $this->sql, $match, 0, $offset)) {
            $kind = $kinds[count($match) - 1];
            $text = $match[0];
            if (strpos('\'"`', $text) !== false) {
                throw $this->error('не закрыта кавычка');
            }
            $depth += $text === '(' ? 1 : ($text === ')' ? -1 : 0);
            if ($depth < 0 || ($depth === 0 && ($text === ',' || $text === ';'))) {
                throw $this->error('лишний знак «' . $text . '»');
            }
            if ($kind !== 'space') {
                $this->tokens[] = [$kind, $text, $offset];
            }
            $offset += strlen($text);
        }
        if ($depth !== 0) {
            throw $this->error('не закрыта скобка');
        }
    }

    /** Вид слова; пустая строка — слова с таким номером нет. */
    public function kind(int $at): string
    {
        return $this->tokens[$at][0] ?? '';
    }

    public function text(int $at): string
    {
        return $this->tokens[$at][1] ?? '';
    }

    public function start(int $at): int
    {
        return $this->tokens[$at][2] ?? strlen($this->sql);
    }

    public function end(int $at): int
    {
        return isset($this->tokens[$at]) ? $this->tokens[$at][2] + strlen($this->tokens[$at][1]) : strlen($this->sql);
    }

    public function is(int $at, string $text): bool
    {
        return isset($this->tokens[$at]) && in_array($this->tokens[$at][0], ['word', 'sign'], true)
            && strcasecmp($this->tokens[$at][1], $text) === 0;
    }

    /** Строка в кавычках; соседние строки SQL склеивает. Номер переходит за неё. */
    public function readString(int &$at): string
    {
        $value = '';
        while (($this->tokens[$at][0] ?? '') === 'string') {
            $text = $this->tokens[$at++][1];
            $quote = $text[0];
            $value .= (string)preg_replace_callback('~\\\\(.)|' . $quote . $quote . '~s', static function (array $match) use ($quote): string {
                $escapes = ['n' => "\n", 't' => "\t", 'r' => "\r", '0' => "\0", 'b' => "\x08", 'Z' => "\x1a", '%' => '\\%', '_' => '\\_'];

                return isset($match[1]) ? ($escapes[$match[1]] ?? $match[1]) : $quote;
            }, substr($text, 1, -1));
        }

        return $value;
    }

    public function skipParentheses(int $at): int
    {
        $depth = 0;
        do {
            $text = $this->tokens[$at][1];
            $depth += $text === '(' ? 1 : ($text === ')' ? -1 : 0);
            $at++;
        } while ($depth > 0);

        return $at;
    }

    public function error(string $reason): \InvalidArgumentException
    {
        return new \InvalidArgumentException('Не удалось разобрать определение колонки «' . $this->sql . '»: ' . $reason . '.');
    }
}
