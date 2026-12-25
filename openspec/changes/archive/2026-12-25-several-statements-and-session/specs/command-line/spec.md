## ADDED Requirements

### Requirement: Unsupported PHP is explained
Запуск на PHP ниже поддерживаемого SHALL заканчиваться понятным сообщением с нужной и текущей версией и кодом 2, установка пакета — отказом.

#### Scenario: Старый PHP в командной строке
- **WHEN** раннер запущен на PHP ниже порога
- **THEN** сообщение называет обе версии, файлы раннера не подключаются

## MODIFIED Requirements

### Requirement: Runner user
Раннер SHALL отказывать пользователю, который не владеет `core/cache`, а если каталога нет — `core`, если не задан `--allow-any-user` или `check_user = false`. Проверка SHALL действовать и для `new --apply` и `model:build --apply`.

#### Scenario: Чужой пользователь
- **WHEN** владелец каталога кэша — другой пользователь
- **THEN** отказ с указанием, от кого запускать

#### Scenario: Запись файлов
- **WHEN** другой пользователь вызывает `new --apply` или `model:build --apply`
- **THEN** отказ, файлы не созданы

#### Scenario: Проверить нельзя
- **WHEN** в PHP нет расширения posix
- **THEN** `[WARN]` в stderr, команда выполняется
