## ADDED Requirements

### Requirement: Config mistakes come first
Ошибка конфига и слишком длинный `id` SHALL давать понятный текст и код 2 до обращения к базе; неизвестный ключ SHALL давать `[WARN]` с похожим именем.

#### Scenario: Ошибка в конфиге
- **WHEN** `id` длиннее, чем помещается в имя таблицы журнала
- **THEN** код 2, текст называет `id`

#### Scenario: Неизвестный ключ
- **WHEN** в конфиге `sql_erors`
- **THEN** `[WARN]` называет `sql_errors`

## MODIFIED Requirements

### Requirement: Runner user
Раннер SHALL отказывать пользователю, который не владеет `core/cache`, а если каталога нет — `core`, если не задан `--allow-any-user` или `check_user = false`. Проверка SHALL действовать и для `new --apply` и `model:build --apply`.

#### Scenario: Чужой пользователь
- **WHEN** владелец каталога кэша — другой пользователь
- **THEN** отказ с указанием, от кого запускать

#### Scenario: Запись файлов
- **WHEN** другой пользователь вызывает `new --apply` или `model:build --apply`
- **THEN** отказ, файлы не созданы
