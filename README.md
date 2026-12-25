# mxMigrations

Расширяемый раннер и генератор миграций для MODX Revolution 3 и PHP 8.1+.

Это отдельная линия пакета для MODX 3. Версия для MODX 2 живёт в
[ShevArtV/mxmigrations](https://github.com/ShevArtV/mxmigrations) и нумеруется как `1.x`;
эта линия живёт в `ShevArtV/mxmigrations3` и нумеруется как `2.x`.

## Возможности

- журнал применённых миграций с SHA-256 checksum;
- состояния `started`, `applied`, `baseline`, `failed`;
- защита от одновременного запуска через MySQL `GET_LOCK`;
- порядок применения — настройка (`allow` с предупреждением / `strict`), зависимости `@depends`;
- метки по текущему времени в настраиваемом поясе, распознавание переименований, `journal:clean`;
- команды `status`, `up`, `baseline`, `journal:clean`, `journal:accept`, `journal:resolve`, `new`;
- проверка файлов миграций до запуска и остановка прогона на любой неудаче;
- синхронизация нескольких XML-схем и команда `model:build`;
- встроенные рецепты типовых DDL-операций и удаления объектов MODX;
- проектные рецепты через `MigrationRecipeProviderInterface`;
- автономный код миграции: после генерации файл не зависит от рецепта.

Инструкция для ИИ-агента — `core/components/mxmigrations/docs/agents.md`, требования к поведению — `openspec/specs/`.

## Конфигурация проекта

Скопируйте `core/components/mxmigrations/docs/config.example.php` в `core/config/mxmigrations.php`.
Относительные пути считаются от каталога конфига.

```php
return [
    'id' => 'site',
    'modx_root' => dirname(__DIR__, 2),
    'migrations_path' => dirname(__DIR__) . '/migrations',
    'models' => [
        'site' => [
            'schema_path' => dirname(__DIR__) . '/components/site/schema/site.mysql.schema.xml',
            'model_path' => dirname(__DIR__) . '/components/site/src/Model',
        ],
        'minishop3' => [
            'schema_path' => dirname(__DIR__) . '/components/minishop3/schema/minishop3.mysql.schema.xml',
            'model_path' => dirname(__DIR__) . '/components/minishop3/src/Model',
            'overlay' => true,
        ],
    ],
];
```

Таблица журнала и MySQL lock всегда называются `<id>_migrations` с учётом
префикса MODX. `overlay` нужен для стороннего пакета: изменения хранятся в
`migrations/.mxmigrations/model-changes.php` и повторно накладываются после его обновления.

## CLI

```bash
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php recipe:list
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php new add_status --recipe=add-column --table=site_orders --column=status --type="VARCHAR(20) NOT NULL" --apply
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php status --strict
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php up --dry-run
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php up
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php model:build
php core/components/mxmigrations/bin/mxmigrations.php --config=core/config/mxmigrations.php model:build --apply
```

Без `--apply` команда `new` только печатает имя и тело будущего файла.

Для шаблонов колонок и индексов `new` ищет таблицу во всех настроенных схемах.
Если владельцев несколько, укажите `--model=minishop3`. Собственная XML-схема
обновляется сразу; для модели с `overlay` записывается проектное наложение. Затем
примените миграцию командой `up` и только после успеха выполните `model:build --apply`.
Сборщик обновляет `metadata.mysql.php` и содержимое `mysql/`. Основной класс
объекта создаётся только для нового объекта схемы; существующий основной класс
никогда не перезаписывается.

Для `create-tables` в MODX 3 передаются PSR-4-имена модели и классов:

```bash
php core/components/mxmigrations/bin/mxmigrations.php --config=... new create_shop_tables \
  --recipe=create-tables \
  --package='Shop\\Model' \
  --model-path='/var/www/site/core/components/shop/src/' \
  --namespace-prefix='Shop\\' \
  --classes='Shop\\Model\\Order,Shop\\Model\\OrderProduct' \
  --apply
```

Определение колонки читается один раз — и для базы, и для схемы, поэтому после `up` и `model:build` модель
описывает то, что стало в базе:

- `modify-column` сохраняет всё, о чём определение молчит: `NOT NULL`, `DEFAULT`, `UNSIGNED`,
  `AUTO_INCREMENT`, комментарий, свои атрибуты поля. Чтобы колонка стала знаковой, напишите `SIGNED`.
- Не переносится то, что новому типу не подходит: `UNSIGNED` строке, `DEFAULT` полю `TEXT`.
- `phptype` остаётся, пока подходит новому типу (`json` у текста, `boolean` у `TINYINT`), иначе
  выводится из него.
- Индексы — только рецептами `add-index` и `drop-index`: `UNIQUE` в определении колонки не принимается.

## Проектный рецепт

```php
final class SeedWarehouseRecipe implements \MxMigrations\Recipe\MigrationRecipeInterface
{
    public function getName(): string { return 'shop:seed-warehouse'; }
    public function getDescription(): string { return 'добавить склад проекта'; }
    public function getOptions(): array { return ['warehouse' => 'код склада']; }

    public function render(string $migrationName, array $arguments): string
    {
        return \MxMigrations\Recipe\FileTemplate::render(
            __DIR__ . '/templates/seed-warehouse.php.tpl',
            ['migration_name' => $migrationName]
        );
    }
}
```

Провайдер реализует `MigrationRecipeProviderInterface::getRecipes()` и возвращает
массив объектов рецептов. Проектные имена рекомендуется начинать с `<project>:`.
Повторная регистрация имени считается ошибкой. `FileTemplate` заменяет
плейсхолдеры `{{name}}` в отдельном файле и останавливается при пропущенных или
лишних значениях.

## Порядок, зависимости, метки, переименования

**Порядок.** Параметр `order` проектного конфига: `allow` (по умолчанию) — миграция с меткой раньше
уже применённой выполняется, `up` и `status` выводят предупреждение `[WARN]`; `strict` — такая
миграция блокирует `up` (код возврата 2). `status --strict` согласован с настройкой: при `allow`
предупреждения не дают код 2, при `strict` дают. Флаг `--allow-out-of-order` у `up` по-прежнему
разрешает запуск разово.

**Зависимости.** Строка `// @depends 20261119_1000__add_status` в начале файла миграции (можно
несколько строк) задаёт обязательный порядок. Миграции выполняются топологической сортировкой
(при равенстве — по имени). Зависимость от отсутствующей миграции и циклы — ошибки с именами
обеих миграций; они видны в `up --dry-run` и `status --strict` (строка `[ERR]` в stdout, код 2)
до любых действий на сайте. Порядок `[DRY]` совпадает с порядком выполнения.

**Метки.** Метка нового файла — текущее время в часовом поясе `label_timezone` (по умолчанию
`Europe/Moscow`, как у уже существующих меток), без сдвига в будущее. При совпадении имени `new`
сообщает об ошибке.

**Переименования.** Неприменённый файл, у которого совпадает содержимое (или строка
`// @renamed-from <старое_имя>`) с записью журнала, считается переименованием: `up` не выполняет его, а переносит запись журнала
на новое имя и печатает `[RENAMED]`. Старый файл рядом с копией считается лишним и повторно не
выполняется. Тело изменилось вместе с именем — укажите `@renamed-from`. Одинаковые по содержимому
миграции различайте комментарием. Останавливаться на совпадении вместо переноса — настройка
`rename_by_content`.

## Что останавливает прогон

`up` сначала проверяет всю очередь и только потом выполняет первый файл. Код 2 — ничего не
выполнялось: нужно исправить команду, конфиг, файл миграции или журнал. Код 1 — миграция не удалась
либо прогон не смог начаться или продолжиться. Код 0 — всё применено.

До запуска (код 2): неизвестная команда или ключ; файл не возвращает функцию или с синтаксической
ошибкой; имя длиннее 191 символа; неизвестная зависимость; применённый файл изменён; миграция
начата, но не закончена; каталог миграций пуст или чужой при непустом журнале.

Во время запуска (код 1, статус `failed`, следующие файлы не выполняются): исключение, `exit` и
`die`, `return false`, `trigger_error(…, E_USER_ERROR)`, ошибка SQL, сделанная самим файлом миграции,
несколько запросов в одной строке SQL, незакрытая транзакция (она откатывается). Если прогон оборвался
не из-за миграции, ошибка называет те, что уже применены.

Ошибкой SQL считается и та, которую xPDO оставляет в своём журнале: неудачный запрос внутри
`getObject()`, `getCollection()`, `getIterator()`, `getCount()`, `save()`, `remove()` и связанных объектов.
Ожидаемую ошибку подавляйте на месте — `@$modx->exec('…')` — или ловите через
`catch (\Throwable $e)`: `catch (\Exception $e)` ошибку чтения объектов не поймает. Для
`foreach ($modx->getIterator(…) as …)` подходит только `try`: запрос уходит на первом шаге цикла.

Запросы выполняйте по одному. `$modx->query('UPDATE …; UPDATE …')` сообщает только об ошибке первого
запроса, поэтому раннер такую строку останавливает; то же с `prepare()`. `$modx->exec()` с несколькими
запросами допустим: он сообщает об ошибке любого из них. Точка с запятой внутри значений, комментариев и тел
процедур и триггеров не мешает. Процедуру, которая возвращает несколько наборов, читайте до конца через
`nextRowset()`: ошибка после первого набора приходит только с ним.

`save()` и `remove()` могут вернуть `false` без ошибки SQL — например, объект не прошёл проверку модели.
Раннер этого не видит: проверяйте ответ и бросайте исключение.

Раннер не видит ошибок в соединении, которое миграция открыла сама; если она сменила соединение MODX
или режим ошибок PDO, в выводе будет `[WARN]`.

После каждой миграции раннер снимает блокировки таблиц и возвращает настройки соединения: кодировку,
часовой пояс, `sql_mode`, `autocommit`, `foreign_key_checks`, `unique_checks`, уровень изоляции,
`group_concat_max_len`, `innodb_lock_wait_timeout`, `sql_safe_updates`. Переменные `@x`, временные таблицы и
остальные настройки остаются до конца прогона — на них в следующей миграции не рассчитывайте.

Если в журнале есть миграции, файлов которых нет в каталоге, `up` и `up --dry-run` пишут `[WARN]`. `status`
называет их строкой `[MISSING]`, изменённые после применения — строкой `[DRIFTED]`; код 0, с `--strict` — 2.

`up --dry-run` и `status` ничего не записывают и таблицу журнала не создают.

## Журнал

- `baseline` — пометить миграции применёнными, ничего не выполняя. Без `--apply` только показывает
  список; имена можно перечислить. Упавшие миграции не помечаются, пока не добавлен ключ
  `--failed`.
- `journal:accept <имя…> --apply` — принять изменённый файл применённой миграции без выполнения.
- `journal:resolve <имя> --as=applied|retry --apply` — решить судьбу прерванной миграции: изменения
  внесены или выполнить заново.
- `journal:clean` — записи без файла и лишние старые файлы; `--apply` переносит записи переименованных
  миграций на новое имя, остальные только перечисляет. Файлы не удаляет.
- `journal:clean <имя…> --apply` — убрать запись о миграции, файл которой удалён намеренно.

Удаление пакета таблицу журнала не трогает: после повторной установки раннер помнит, что применено.
Не нужна — удалите `<префикс><id>_migrations` вручную.

## Настройки строгости

Все ключи необязательны, указываются на верхнем уровне конфига.

| Ключ | По умолчанию | Другие значения |
|---|---|---|
| `sql_errors` | `direct` — ошибка SQL в файле миграции останавливает прогон | `all` — и внутри кода MODX и пакетов; `off` — не следить |
| `sql_errors_paths` | `[]` — «свой» код только в каталоге миграций | список каталогов проекта: ошибка SQL в их коде останавливает прогон, как ошибка самой миграции |
| `legacy_web_guard` | `require` — файл, который сам поднимает MODX, обязан начинаться с проверки `if (PHP_SAPI !== 'cli') { exit(1); }` до подключения MODX | `ignore` |
| `rename_by_content` | `always` — совпадение содержимого считается переименованием | `missing` — только если старого файла нет; `never` — только по `@renamed-from`; иначе код 2 |
| `unknown_rename` | `error` — `@renamed-from` на неизвестное имя останавливает прогон | `run` — выполнить как новую |
| `journal_mismatch` | `error` — журнал с записями не узнаёт ни одного файла каталога | `warn` |
| `legacy_timeout` | `3600` секунд на файл, который сам поднимает MODX | `0` — без ограничения |
| `check_user` | `true` — раннер запускает владелец `core/cache`, а если его нет — владелец `core` | `false`; разово — `--allow-any-user` |

Ключ, которого раннер не знает, не действует: команда напишет `[WARN]` и подскажет похожее имя.

## Закройте каталог миграций от веба

Лучше всего держать миграции вне корня сайта. Если они внутри, `new --apply` кладёт в каталог
`.htaccess` — добавьте его в репозиторий. nginx этот файл не читает, правило нужно в конфиге сайта:

```nginx
location ~* ^/core/ { deny all; }
location ~* /migrations/ { deny all; }
```

## Правило автономности

Рецепт используется только во время генерации. Он обязан записать всю логику в
создаваемый файл: миграция не должна вызывать изменяемые helper-методы пакета или
проекта. Благодаря этому обновление генератора не меняет поведение старых миграций.

## Разработка

```bash
composer install
composer test
```

Сквозные проверки запускают настоящий раннер и требуют установленного MODX с отдельной базой:
`MXMIGRATIONS_SMOKE_ROOT=/путь/к/modx composer test`. Без переменной они пропускаются.

## Сборка transport

```bash
modxapp build mxmigrations
```
