<?php

/**
 * Запускает миграцию старого образца отдельным процессом PHP.
 *
 * Вывод идёт во временный файл, а не в канал: канал переполняется, и процесс, который пишет
 * сразу в оба потока, зависает навсегда.
 */

namespace MxMigrations\Platform\Pdo;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class LegacyProcess
{
    private const POLL_INTERVAL = 50000;
    private const GRACE_SECONDS = 5;
    private const KEEP_BYTES = 1048576;

    private const SIGTERM = 15;
    private const SIGKILL = 9;

    private string $phpBinary;
    private int $timeout;

    /** @param int $timeout предел в секундах, 0 — без предела */
    public function __construct(string $phpBinary, int $timeout)
    {
        $this->phpBinary = $phpBinary;
        $this->timeout = $timeout;
    }

    public function run(string $path, string $workingDir): string
    {
        $log = tmpfile();
        if ($log === false) {
            throw new \RuntimeException('Не удалось создать временный файл для вывода миграции в ' . sys_get_temp_dir() . '.');
        }
        $process = proc_open(
            [$this->phpBinary, $path],
            [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log],
            $pipes,
            $workingDir
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Не удалось запустить дочерний процесс PHP для legacy-миграции.');
        }

        [$code, $timedOut] = $this->wait($process);
        proc_close($process);
        $output = $this->read($log);
        fclose($log);

        if ($timedOut) {
            throw new \RuntimeException(trim($output . PHP_EOL . sprintf(
                'Legacy-миграция не завершилась за %d с и остановлена. Предел задаёт legacy_timeout в конфиге.',
                $this->timeout
            )));
        }
        if ($code !== 0) {
            throw new \RuntimeException(sprintf('Legacy-миграция завершилась с кодом %d.%s%s', $code, PHP_EOL, $output));
        }

        return $output;
    }

    /**
     * @param resource $process
     *
     * @return array{0: int, 1: bool} код возврата и признак остановки по времени
     */
    private function wait($process): array
    {
        $startedAt = microtime(true);
        $stoppedAt = null;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return [$status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'], $stoppedAt !== null];
            }
            $now = microtime(true);
            if ($stoppedAt === null && $this->timeout > 0 && $now - $startedAt >= $this->timeout) {
                proc_terminate($process, self::SIGTERM);
                $stoppedAt = $now;
            } elseif ($stoppedAt !== null && $now - $stoppedAt >= self::GRACE_SECONDS) {
                proc_terminate($process, self::SIGKILL);
            }
            usleep(self::POLL_INTERVAL);
        }
    }

    /** @param resource $log */
    private function read($log): string
    {
        $size = (int)(fstat($log)['size'] ?? 0);
        rewind($log);
        if ($size <= 2 * self::KEEP_BYTES) {
            return trim((string)stream_get_contents($log));
        }
        $head = (string)stream_get_contents($log, self::KEEP_BYTES);
        fseek($log, -self::KEEP_BYTES, SEEK_END);

        return trim($head . PHP_EOL . '[…]' . PHP_EOL . stream_get_contents($log));
    }
}
