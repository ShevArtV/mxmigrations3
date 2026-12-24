## 1. Проверки сценариев

- [x] 1.1 run: Ошибка при чтении объектов — `SqlErrorTest::testErrorStopsTheMigrationWhereItHappened`, `testCatchExceptionDoesNotHideErrorSwallowedByXpdo`
- [x] 1.2 run: Ожидаемая ошибка — `SqlErrorTest::testCorrectSilencedAndCaughtCallsPass`
- [x] 1.3 run: Свой каталог — `SqlErrorTest::testErrorsOfListedDirectoriesBelongToMigration`
- [x] 1.4 run: Две причины — `SqlErrorTest::testFirstErrorIsShownBeforeTheFinalReason`
- [x] 1.5 run: Тихий режим PDO — `SqlErrorTest::testDisabledWatchIsReportedAndDoesNotAffectNextMigration`
- [x] 1.6 run: Закрытый буфер — `SafetyTest::testLostOutputIsReported`
- [x] 1.7 run: Настройки соединения — `SafetyTest::testConnectionSettingsAndTableLocksAreRestored`
- [x] 1.8 run: Журнал заблокирован — `SafetyTest::testJournalIsWrittenWhenMigrationLockedIt`
- [x] 1.9 run: Неполная выкладка — `SafetyTest::testMissingFilesAreReportedByUp`
- [x] 1.10 run: Проверка не выполняется — `InspectionTest`, набор «проверка в невызванной функции»
- [x] 1.11 recipes: Смена типа, Слова в комментарии — `SchemaSyncTest::testModelDescribesDatabaseAfterRecipes`
- [x] 1.12 recipes: Индексы — `SchemaSyncTest::testIndexesFollowDatabase`
- [x] 1.13 recipes: Индекс в определении — `SchemaSyncTest::testUnknownFieldAndKeysAreRefusedBeforeWriting`
- [x] 1.14 recipes: Незакрытая кавычка — `SqlColumnDefinitionTest::testBrokenDefinitionIsRefused`
- [x] 1.15 command-line: Ошибка в конфиге — `SafetyTest::testConfigMistakesAreReportedBeforeDatabase`
- [x] 1.16 command-line: Неизвестный ключ — `ConfigErrorsTest::testUnknownKeyIsReportedWithNearestName`
- [x] 1.17 command-line: Запись файлов — `SafetyTest::testAnotherUserIsRefusedByNewAndModelBuild`
- [x] 1.18 model-build: Недопустимое имя — `ModelBuildTest::testUnusableSchemaChangesNothing`
