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
