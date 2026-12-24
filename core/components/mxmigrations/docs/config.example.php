<?php

$root = dirname(__DIR__, 2);

return [
    'id' => 'site',
    'modx_root' => $root,
    'migrations_path' => $root . '/core/migrations',
    // Порядок: 'allow' (по умолчанию, с предупреждением) или 'strict' (блокировать).
    'order' => 'allow',
    // Часовой пояс меток новых миграций (по умолчанию Europe/Moscow).
    'label_timezone' => 'Europe/Moscow',
    // Строгость. Здесь значения по умолчанию, ключи можно не указывать; описание — в README.
    'sql_errors' => 'direct',        // direct | all | off
    'sql_errors_paths' => [],        // каталоги кода проекта, ошибки SQL в котором останавливают прогон
    'legacy_web_guard' => 'require', // require | ignore
    'rename_by_content' => 'always', // always | missing | never
    'unknown_rename' => 'error',     // error | run
    'journal_mismatch' => 'error',   // error | warn
    'legacy_timeout' => 3600,        // секунд, 0 — без ограничения
    'check_user' => true,
    'models' => [
        'site' => [
            'schema_path' => $root . '/core/components/site/schema/site.mysql.schema.xml',
            'model_path' => $root . '/core/components/site/src/Model',
        ],
        'minishop3' => [
            'schema_path' => $root . '/core/components/minishop3/schema/minishop3.mysql.schema.xml',
            'model_path' => $root . '/core/components/minishop3/src/Model',
            'overlay' => true,
        ],
    ],
    'autoload' => [$root . '/core/components/site/vendor/autoload.php'],
    'recipe_providers' => [Site\Migrations\RecipeProvider::class],
];
