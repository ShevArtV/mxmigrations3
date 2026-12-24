## ADDED Requirements

### Requirement: Model describes the database
Определение колонки SHALL разбираться один раз для базы и схемы. После `up` и `model:build` модель, в том числе с `overlay`, SHALL совпадать с колонками и индексами базы. `phptype` SHALL оставаться, пока подходит новому типу; свойства, которые новому типу не подходят, SHALL NOT переноситься.

#### Scenario: Смена типа
- **WHEN** колонка `INT NOT NULL DEFAULT 0` изменена на `--type="VARCHAR(20)"`
- **THEN** `NOT NULL` и `DEFAULT` в базе и модели прежние, `phptype` — строка

#### Scenario: Слова в комментарии
- **WHEN** в определении `COMMENT 'это not null default 9'`
- **THEN** ни база, ни модель не получают свойств из комментария

#### Scenario: Индексы
- **WHEN** выполнены `add-index` и `drop-index`
- **THEN** индексы модели совпадают с индексами базы

### Requirement: Unclear definition is refused
Неполное определение, `UNIQUE`, `PRIMARY` или `KEY` в `modify-column` SHALL давать отказ при `new`; файлы и схема SHALL NOT меняться.

#### Scenario: Индекс в определении
- **WHEN** вызвано `new` с `--recipe=modify-column --type="INT UNIQUE"`
- **THEN** отказ называет `add-index`

#### Scenario: Незакрытая кавычка
- **WHEN** в определении не закрыта кавычка или скобка
- **THEN** отказ, миграция не создана

## MODIFIED Requirements

### Requirement: Column properties
`modify-column` SHALL сохранять в базе, схеме и модели свойства, о которых определение молчит, в том числе `UNSIGNED` (снимается словом `SIGNED`), и SHALL отказывать, если данные не помещаются в новый тип.

#### Scenario: Сужение колонки
- **WHEN** значение длиннее нового типа
- **THEN** код 1, тип и данные прежние

#### Scenario: Счётчик
- **WHEN** `--type=BIGINT` для колонки с `AUTO_INCREMENT`
- **THEN** `AUTO_INCREMENT` сохранён
