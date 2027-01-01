<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

/**
 * What monday.com's own words look like in our five languages (ADR-0028): an Excel export carries no
 * types, so a header or a label is recognised by its words. Only a first guess — the wizard shows it
 * and lets one choose otherwise.
 */
final class MondayWords
{
    private const DONE = ['done', 'completed', 'complete', 'finished', 'closed', 'kész', 'készen', 'befejezve', 'lezárva', 'elkészült',
        'erledigt', 'fertig', 'abgeschlossen', 'готово', 'выполнено', 'завершено', 'listo', 'hecho', 'completado', 'terminado'];

    private const PEOPLE = ['person', 'people', 'owner', 'assignee', 'assigned', 'felelős', 'felelősök', 'személy', 'emberek', 'tulajdonos',
        'personen', 'verantwortlich', 'zuständig', 'besitzer', 'человек', 'люди', 'ответственный', 'исполнитель', 'владелец',
        'persona', 'personas', 'responsable', 'propietario'];

    private const STATUS = ['status', 'state', 'státusz', 'állapot', 'статус', 'состояние', 'estado'];

    private const TAGS = ['tags', 'tag', 'címkék', 'címke', 'schlagwörter', 'теги', 'etiquetas'];

    private const NOTES = ['description', 'notes', 'details', 'leírás', 'megjegyzés', 'részletek', 'beschreibung', 'notizen', 'описание', 'заметки', 'descripción', 'notas'];

    private const SUBITEMS = ['subitems', 'alelemek', 'altételek', 'alfeladatok', 'unterelemente', 'подэлементы', 'subelementos'];

    private const ITEM_ID = ['item id', 'elem azonosító', 'elemazonosító', 'element-id', 'id элемента', 'id del elemento'];

    public static function done(string $label): bool
    {
        return in_array(mb_strtolower(trim($label)), self::DONE, true);
    }

    public static function people(string $header): bool
    {
        return self::has($header, self::PEOPLE);
    }

    public static function status(string $header): bool
    {
        return self::has($header, self::STATUS);
    }

    public static function tags(string $header): bool
    {
        return in_array(mb_strtolower(trim($header)), self::TAGS, true);
    }

    public static function notes(string $header): bool
    {
        return in_array(mb_strtolower(trim($header)), self::NOTES, true);
    }

    public static function subitems(string $header): bool
    {
        return in_array(mb_strtolower(trim($header)), self::SUBITEMS, true);
    }

    public static function itemId(string $header): bool
    {
        $header = mb_strtolower($header);

        return array_filter(self::ITEM_ID, fn (string $w): bool => str_contains($header, $w)) !== [];
    }

    /** @param  list<string>  $words  one of them stands in the header as a whole word */
    private static function has(string $header, array $words): bool
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($header), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_intersect($parts, $words) !== [];
    }
}
