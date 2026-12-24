## 1. Проверки сценариев

- [x] 1.1 operator-requirements: Журнал прежней версии — `CommandTest::testJournalOfPreviousVersionIsUsedAsIs`
- [x] 1.2 operator-requirements: Вывод для скриптов — `CommandTest::testOutputContractForDeployScripts`
- [x] 1.3 operator-requirements: Команды скриптов — `CommandLineTest::testDeployCommandsAreAccepted`
- [x] 1.4 operator-requirements: Одни и те же проверки — `tests/Integration`
- [x] 1.5 command-line: Опечатка в ключе — `CommandTest::testMistypedCommandDoesNothing`
- [x] 1.6 command-line: Справка по up — `CommandTest::testHelpNeverRunsTheCommand`
- [x] 1.7 command-line: Чужой пользователь — `CommandLineTest::testForeignUserIsRefusedOnlyWhenCacheExists`
- [x] 1.8 command-line: Неверное значение — `RunPolicyTest::testMistakeInConfigIsNotIgnored`
- [x] 1.9 run: Неоднозначный файл — `RunTest::testAmbiguousFileIsRefusedBeforeRun`
- [x] 1.10 run: Длинное имя — `CommandTest::testLongNameIsRefusedBeforeRun`
- [x] 1.11 run: Пустой каталог — `CommandTest::testEmptyOrForeignDirectoryIsRefusedWhenJournalHasRecords`
- [x] 1.12 run: Ошибка в метке — `InspectionTest::testMistypedAnnotationIsError`
- [x] 1.13 run: Выход из миграции — `RunTest::testAbortedMigrationFailsTheRun`
- [x] 1.14 run: Незакрытая транзакция — `RunTest::testOpenTransactionIsRolledBack`
- [x] 1.15 run: Соединение сайта оборвано — `RunTest::testLockAndJournalSurviveLossOfSiteConnection`
- [x] 1.16 run: Блокировка потеряна — `RunTest::testRunStopsWhenLockConnectionIsLost`
- [x] 1.17 run: Процесс снят — `RunTest::testKilledProcessLeavesTraceAndNeedsDecision`
- [x] 1.18 run: Нет проверки — `RunTest::testLegacyMigrationWithoutConsoleCheckIsRefused`
- [x] 1.19 run: Время вышло — `RunTest::testLegacyMigrationIsStoppedByTimeout`
- [x] 1.20 run: Пароль в выводе — `RunTest::testPasswordIsMaskedInOutputAndJournal`
- [x] 1.21 journal: Предпросмотр baseline — `CommandTest::testBaselineShowsFirstAndSkipsFailed`
- [x] 1.22 journal: Новый сайт — `CommandTest::testViewingDoesNotCreateJournal`
- [x] 1.23 journal: Файл переименован — `RenameTest`
- [x] 1.24 recipes: Сужение колонки — `RecipeTest::testModifyColumnRefusesToCutData`
- [x] 1.25 recipes: Счётчик — `RecipeTest::testModifyColumnKeepsWhatDefinitionOmits`
- [x] 1.26 recipes: Имя с опечаткой — `RecipeTest::testDropTablesReportsNothingDropped`
- [x] 1.27 recipes: Другой индекс — `RecipeTest::testIndexIsCreatedOnceAndDropped`
- [x] 1.28 model-build: Свой файл рядом — `ModelBuildTest::testOnlyClassesRemovedFromSchemaDisappear`
- [x] 1.29 model-build: Непригодная схема — `ModelBuildTest::testUnusableSchemaChangesNothing`
- [x] 1.30 model-build: Сбой записи — `FileReplacementTest::testFailureLeavesOldSet`

## 2. Выпуск

- [x] 2.1 README, changelog, инструкция для агента, версия
- [x] 2.2 Проверка на всех версиях PHP линии
