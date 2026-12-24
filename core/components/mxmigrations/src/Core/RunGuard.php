<?php

/**
 * Ловит завершение процесса посреди миграции: `exit`, `die`, фатальную ошибку, нехватку памяти.
 *
 * Без него такой прогон закончился бы кодом 0 и без записи в журнале. Обработчик не
 * отменяет чужие функции завершения: свой код возврата он ставит последним.
 */

namespace MxMigrations\Core;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class RunGuard
{
    /** Запас памяти, чтобы записать журнал после «Allowed memory size exhausted». */
    private const RESERVE = 1048576;

    private const FATAL = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];

    private bool $registered = false;
    private string $reserve = '';
    private int $bufferLevel = 0;
    /** @var callable(string, string): void|null */
    private $onAbort = null;

    /** @param callable(string, string): void $onAbort получает причину и вывод миграции */
    public function arm(callable $onAbort): void
    {
        $this->onAbort = $onAbort;
        $this->bufferLevel = ob_get_level();
        $this->reserve = str_repeat('x', self::RESERVE);
        if (!$this->registered) {
            register_shutdown_function([$this, 'handleShutdown']);
            $this->registered = true;
        }
    }

    public function disarm(): void
    {
        $this->onAbort = null;
        $this->reserve = '';
    }

    /** @internal вызывается PHP при завершении процесса */
    public function handleShutdown(): void
    {
        $this->reserve = '';
        $onAbort = $this->onAbort;
        if ($onAbort === null) {
            return;
        }
        $this->onAbort = null;

        register_shutdown_function(static function (): void {
            exit(1);
        });

        $output = '';
        while (ob_get_level() > $this->bufferLevel) {
            $output = (string)ob_get_clean() . $output;
        }

        $error = error_get_last();
        $reason = $error && in_array($error['type'], self::FATAL, true)
            ? sprintf('Фатальная ошибка: %s (%s:%d)', $error['message'], basename($error['file']), $error['line'])
            : 'Миграция завершила процесс (exit или die). Замените его на return или исключение';
        $onAbort($reason, $output);
    }
}
