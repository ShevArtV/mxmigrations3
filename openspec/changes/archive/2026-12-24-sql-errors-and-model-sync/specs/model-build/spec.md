## ADDED Requirements

### Requirement: Names are checked before writing
Имена классов и таблиц схемы SHALL проверяться до записи файлов.

#### Scenario: Недопустимое имя
- **WHEN** имя класса или таблицы в схеме содержит недопустимые знаки
- **THEN** код не 0, файлы прежние
