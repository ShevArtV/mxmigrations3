<?php

/**
 * Убирает известные секреты из текста перед печатью и записью в журнал.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class SecretMasker
{
    public const MASK = '***';

    /** Короче — часть обычных слов: такой секрет скрываем, только если он стоит отдельно. */
    private const MIN_LENGTH = 6;

    private const SECRET_KEY = '~(password|passwd|_pass$|secret|token|api_?key|private_?key)~i';

    /** @var array<int, string> */
    private array $secrets = [];
    /** @var array<int, string> */
    private array $short = [];

    /** @param array<int, string> $secrets значения, которые нельзя показывать */
    public function __construct(array $secrets = [])
    {
        foreach ($secrets as $secret) {
            if (strlen($secret) >= self::MIN_LENGTH) {
                $this->secrets[] = $secret;
            } elseif ($secret !== '') {
                $this->short[] = '~(?<![\p{L}\p{N}_])' . preg_quote($secret, '~') . '(?![\p{L}\p{N}_])~u';
            }
        }
        /* Длинные — первыми: иначе от секрета, содержащего другой, останется хвост. */
        usort($this->secrets, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });
    }

    /**
     * @param array<string, mixed> $settings настройки площадки: секреты узнаются по имени ключа
     * @param array<int, string>   $extra    известные секреты без ключа, любой длины
     */
    public static function fromSettings(array $settings, array $extra = []): self
    {
        foreach ($settings as $key => $value) {
            /* Числа и флаги вроде `password_min_length` — не секреты. */
            if (is_string($value) && strlen($value) >= self::MIN_LENGTH && !is_numeric($value)
                && preg_match(self::SECRET_KEY, (string)$key)
            ) {
                $extra[] = $value;
            }
        }

        return new self($extra);
    }

    public function mask(string $text): string
    {
        $text = $this->secrets ? str_replace($this->secrets, self::MASK, $text) : $text;

        return $this->short ? (string)(preg_replace($this->short, self::MASK, $text) ?? $text) : $text;
    }
}
