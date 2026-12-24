## ADDED Requirements

### Requirement: Strict arguments
Неизвестная команда, неизвестный ключ, лишнее слово, значение у флага и ключ без значения SHALL давать код 2; команда SHALL NOT выполняться.

#### Scenario: Опечатка в ключе
- **WHEN** вызвано `up --dryrun`
- **THEN** код 2, ни одна миграция не выполнена

### Requirement: Help
`--help` у любой команды SHALL печатать справку и SHALL NOT выполнять команду.

#### Scenario: Справка по up
- **WHEN** вызвано `up --help`
- **THEN** код 0, миграции не выполнены

### Requirement: Runner user
Раннер SHALL отказывать пользователю, который не владеет `core/cache`, если не задан `--allow-any-user` или `check_user = false`.

#### Scenario: Чужой пользователь
- **WHEN** владелец каталога кэша — другой пользователь
- **THEN** отказ с указанием, от кого запускать

### Requirement: Safe defaults
Настройки строгости по умолчанию SHALL быть безопасными; недопустимое значение SHALL быть ошибкой конфига.

#### Scenario: Неверное значение
- **WHEN** в конфиге `sql_errors = none`
- **THEN** ошибка с перечнем допустимых значений
