<?php

/*
 * Файл понятен и старому PHP: иначе вместо причины человек увидит ошибку синтаксиса.
 * Всё остальное — в MxMigrations\Cli\Console.
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    echo 'mxMigrations запускается только из CLI: бинарём php, а не php-cgi.' . PHP_EOL;
    exit(1);
}

if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, 'Ошибка: mxMigrations нужен PHP 8.1 или новее, а запущен ' . PHP_VERSION
        . ' (' . PHP_BINARY . '). Вызовите раннер бинарём той версии, на которой работает сайт.' . PHP_EOL);
    exit(2);
}

require_once dirname(dirname(__FILE__)) . '/autoload.php';

exit(call_user_func(array('MxMigrations\\Cli\\Console', 'run'), array_slice($argv, 1)));
