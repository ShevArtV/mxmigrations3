## ADDED Requirements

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
