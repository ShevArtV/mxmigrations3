# journal Specification

## Purpose
Просмотр журнала и решения о его записях: пометка, приём изменённых файлов, прерванные миграции, переименования.

## Requirements

### Requirement: Preview by default
`baseline`, `journal:clean`, `journal:accept` и `journal:resolve` без `--apply` SHALL только показывать результат.

#### Scenario: Предпросмотр baseline
- **WHEN** есть неприменённые и упавшая миграции, вызвано `baseline`
- **THEN** журнал не изменился, упавшая показана отдельно

### Requirement: Viewing has no effect
`status` и `up --dry-run` SHALL NOT создавать таблицу журнала.

#### Scenario: Новый сайт
- **WHEN** таблицы нет, вызваны `status` и `up --dry-run`
- **THEN** таблицы по-прежнему нет

### Requirement: Renames
Переименование SHALL узнаваться по содержимому либо по `@renamed-from`; настройка SHALL позволять отказ при совпадении содержимого; запись SHALL переноситься на новое имя без выполнения.

#### Scenario: Файл переименован
- **WHEN** старого файла нет, содержимое нового совпадает с записью
- **THEN** миграция не выполняется, запись под новым именем

### Requirement: Forgetting a deleted migration
`journal:clean <имя…>` SHALL убирать записи о названных миграциях, файлов которых нет, и только с `--apply`. Имя, файл которого на месте, SHALL быть отказом с кодом 2.

#### Scenario: Файл удалён намеренно
- **WHEN** файл применённой миграции удалён, запущено `journal:clean <имя> --apply`
- **THEN** записи нет, `up` больше не предупреждает

#### Scenario: Файл на месте
- **WHEN** названа миграция, файл которой есть в каталоге
- **THEN** код 2, журнал не изменён

### Requirement: Status names the problems
`status` SHALL называть миграции, изменённые после применения (`[DRIFTED]`), и записи без файла (`[MISSING]`); без `--strict` код SHALL оставаться 0.

#### Scenario: Изменённый и пропавший файл
- **WHEN** один применённый файл изменён, другой удалён, запущен `status`
- **THEN** в выводе строки `[DRIFTED]` и `[MISSING]` с именами, код 0
