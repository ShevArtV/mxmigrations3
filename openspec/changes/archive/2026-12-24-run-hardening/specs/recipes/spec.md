## ADDED Requirements

### Requirement: Column properties
`modify-column` SHALL сохранять свойства, о которых определение молчит, и SHALL отказывать, если данные не помещаются в новый тип.

#### Scenario: Сужение колонки
- **WHEN** значение длиннее нового типа
- **THEN** код 1, тип и данные прежние

#### Scenario: Счётчик
- **WHEN** `--type=BIGINT` для колонки с `AUTO_INCREMENT`
- **THEN** `AUTO_INCREMENT` сохранён

### Requirement: Honest result
Рецепт SHALL сообщать, если удалять было нечего, и SHALL отказывать, если колонка или индекс с этим именем уже есть, но другие.

#### Scenario: Имя с опечаткой
- **WHEN** `drop-tables` с именем несуществующей таблицы
- **THEN** предупреждение «Не удалено ничего»

#### Scenario: Другой индекс
- **WHEN** индекс есть, но с другими колонками
- **THEN** код 1
