<?php

/**
 * Шаблоны тел миграций для `db:migration-new`.
 *
 * Рецепты отобраны по фактической истории 33 миграций проекта: чистка настроек,
 * таблиц и элементов встречалась по два-три раза, правка колонок и индексов —
 * образец `20260806_2100`, создание своих таблиц из схемы — `20260806_2000`.
 *
 * Код генерируется в файл ЦЕЛИКОМ, а не прячется за общим хелпером. Причина не в
 * читаемости: миграция — замороженная запись того, что было сделано, её checksum
 * лежит в журнале. Если тело живёт в хелпере, то правка хелпера через полгода
 * меняет поведение всех уже применённых миграций при развёртывании нового сервера —
 * файл прежний, checksum прежний, а делает он другое. Найти такое потом почти
 * невозможно.
 *
 * Каждый шаблон обязан быть идемпотентным пошагово, а не целиком: упавшая на третьей
 * операции миграция при следующем `up` запускается заново с самого начала, и первые
 * две должны спокойно сказать «уже сделано».
 */

namespace MxMigrations\Recipe;

use MxMigrations\Recipe\Template\ColumnTemplates;
use MxMigrations\Recipe\Template\ElementTemplates;
use MxMigrations\Recipe\Template\IndexTemplates;
use MxMigrations\Recipe\Template\TableTemplates;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class BuiltinTemplates
{
    /** Рецепты и то, что они просят на входе. */
    public const RECIPES = [
        'empty' => 'пустая заготовка',
        'drop-settings' => 'снять настройки по списку ключей',
        'drop-tables' => 'удалить таблицы по списку имён',
        'drop-elements' => 'удалить элементы MODX по списку имён',
        'add-column' => 'добавить колонку',
        'modify-column' => 'изменить тип колонки',
        'drop-column' => 'удалить колонку',
        'add-index' => 'создать индекс',
        'drop-index' => 'удалить индекс',
        'create-tables' => 'создать таблицы компонента из xPDO-схемы',
    ];

    private const GROUPS = [
        'empty' => ElementTemplates::class,
        'drop-settings' => ElementTemplates::class,
        'drop-elements' => ElementTemplates::class,
        'drop-tables' => TableTemplates::class,
        'create-tables' => TableTemplates::class,
        'add-column' => ColumnTemplates::class,
        'modify-column' => ColumnTemplates::class,
        'drop-column' => ColumnTemplates::class,
        'add-index' => IndexTemplates::class,
        'drop-index' => IndexTemplates::class,
    ];

    /**
     * Собрать тело миграции.
     *
     * @param array<string, mixed> $params значения ключей команды
     *
     * @throws \InvalidArgumentException если рецепт неизвестен или не хватает данных
     */
    public function render(string $recipe, string $slug, array $params = []): string
    {
        if (!isset(self::RECIPES[$recipe])) {
            throw new \InvalidArgumentException(
                'Неизвестный рецепт «' . $recipe . '». Доступны: ' . implode(', ', array_keys(self::RECIPES)) . '.'
            );
        }

        $class = self::GROUPS[$recipe];

        return $this->header($slug, $params) . (new $class())->render($recipe, $params) . PHP_EOL;
    }

    /**
     * Шапка файла: что делает миграция и что сделать после применения.
     *
     * Общие требования стоят в каждом файле: миграцию читают перед применением,
     * а документацию генератора — только при создании.
     *
     * @param array<string, mixed> $params
     */
    private function header(string $slug, array $params): string
    {
        $purpose = $this->plain((string)($params['purpose'] ?? 'опишите, что и зачем делает миграция'));

        /* Перенос по ширине докблока: иначе однострочное описание уезжает на 150 символов
           и файл выбивается из остального кода. */
        $purpose = wordwrap($slug . ' — ' . $purpose, 84, PHP_EOL . ' * ');

        return <<<PHP
<?php

/**
 * {$purpose}
 *
 * Требование к телу: миграция обязана переживать повторный запуск. Состояние уже
 * целевое — выйти молча; нет предпосылки, без которой работа теряет смысл, — бросить
 * исключение, а не пропустить (тихий пропуск даёт зелёный `status` при разъехавшейся
 * базе). MODX уже поднят раннером, поднимать его внутри файла нельзя.
 *
 * После применения обновите эталон структуры базы проекта, если он ведётся.
 */


PHP;
    }

    /** Текст, который не закроет докблок и не будет принят за аннотацию раннера. */
    private function plain(string $text): string
    {
        $text = (string)preg_replace('~[\x00-\x20\x7F]+~', ' ', $text);
        $text = (string)preg_replace('~@(?=(?:depend|require|rename))~i', '', $text);

        return trim(str_replace('*/', '* /', $text));
    }
}
