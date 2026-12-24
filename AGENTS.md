# mxMigrations (MODX 3) — правила для агентов

Консольный раннер и генератор миграций. Инструкция по использованию —
`core/components/mxmigrations/docs/agents.md`, она же едет в пакете.

## Устройство

- `src/Core` — план, проверки, очередь, журнал. Без классов MODX и xPDO.
- `src/Platform/Pdo` — соединение, журнал и блокировка на PDO. `src/Platform/Modx3` — всё, что знает MODX.
- `src/Cli` — разбор и команды. `src/Recipe` — рецепты; константы линии — `Recipe/Platform.php`.
- `src/Model` — схемы и сборка классов xPDO.

Линии MODX 2 и MODX 3 живут в разных репозиториях, поведение одинаковое: правка нужна в обеих.
Отличаются `Platform/ModxN`, `Recipe/Platform.php`, рецепт create-tables. Код линии MODX 2 — для PHP 7.4.

## Что нельзя сломать

На вывод опираются скрипты выкладки: метки строк, текст «Применённые миграции изменены после
применения: … . Верните», «Нечего применять.» и коды 0/1/2. Проверка — `CommandTest`.
Журнал прежних версий обязан читаться без ручных действий.

## Спецификации: OpenSpec

Поведение описано в `openspec/specs/<capability>/spec.md`; смена поведения — change в
`openspec/changes/<id>/` (proposal, tasks, дельты), затем `openspec archive <id> --yes`.
На каждый сценарий — тест. Проверка: `openspec validate --all --strict --no-interactive`.
Опечатки, сборка и возврат к описанному поведению change не требуют.

## Проверка

`composer test`; сквозные тесты — с `MXMIGRATIONS_SMOKE_ROOT=<корень установленного MODX>` на
отдельной базе. PHP: 8.2–8.4.
