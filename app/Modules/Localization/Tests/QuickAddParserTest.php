<?php

declare(strict_types=1);

use App\Modules\Localization\Domain\QuickAddParser;
use App\Modules\Localization\Domain\QuickAddResult;

/*
 * Spec 6 / M1.4: table-driven, ≥ 25 cases per language. "Today" is Thursday 2026-11-26.
 * Expected: [input, title, tokens] where tokens lists only what must be found; anything not listed
 * must not be found. Weeks start on Sunday in English, Monday elsewhere (Formatter defaults).
 */
const QA_PROJECTS = ['P1' => 'Ügyfélprojekt', 'P2' => 'Website relaunch', 'P3' => 'Weboldal'];
const QA_PEOPLE = ['s1' => 'Anna Kovács', 's2' => 'Bence Nagy', 's3' => 'Anna Szabó', 's4' => 'Дмитрий Орлов'];

$cases = [
    'en' => [
        ['Call the printer today', 'Call the printer', ['due' => '2026-11-26']],
        ['Send invoice tomorrow', 'Send invoice', ['due' => '2026-11-27']],
        ['Send invoice tmrw', 'Send invoice', ['due' => '2026-11-27']],
        ['Plan offsite day after tomorrow', 'Plan offsite', ['due' => '2026-11-28']],
        ['Review deck on friday', 'Review deck', ['due' => '2026-11-27']],
        ['Review deck fri', 'Review deck', ['due' => '2026-11-27']],
        ['Standup notes monday', 'Standup notes', ['due' => '2026-11-30']],
        ['Weekly report thursday', 'Weekly report', ['due' => '2026-11-26']],
        ['Sync with legal wed', 'Sync with legal', ['due' => '2026-12-02']],
        ['Close the books next week', 'Close the books', ['due' => '2026-11-29']],
        ['Renew domain dec 3', 'Renew domain', ['due' => '2026-12-03']],
        ['Renew domain 3 dec', 'Renew domain', ['due' => '2026-12-03']],
        ['Renew domain December 3', 'Renew domain', ['due' => '2026-12-03']],
        ['Tax filing jan 5', 'Tax filing', ['due' => '2027-01-05']],
        ['Kickoff nov 26', 'Kickoff', ['due' => '2026-11-26']],
        ['Fix hero #website', 'Fix hero', ['project' => 'P2']],
        ['Fix hero #WEBOLDAL', 'Fix hero', ['project' => 'P3']],
        ['Brief #ugyfelprojekt', 'Brief', ['project' => 'P1']],
        ['Ask @bence about copy', 'Ask about copy', ['assignee' => 's2']],
        ['Ask @kovacs about copy', 'Ask about copy', ['assignee' => 's1']],
        ['Server down !!!', 'Server down', ['priority' => 'urgent']],
        ['Update logo !', 'Update logo', ['priority' => 'medium']],
        ['Ship release tomorrow #website @bence !!', 'Ship release', ['due' => '2026-11-27', 'project' => 'P2', 'assignee' => 's2', 'priority' => 'high']],
        ['Meeting monday or tuesday', 'Meeting monday or tuesday', []],
        ['Fix sun icon in the dark theme', 'Fix sun icon in the dark theme', []],
        ['You may want to check march numbers', 'You may want to check march numbers', []],
        ['Pay rent feb 30', 'Pay rent feb 30', []],
        ['Ping @anna', 'Ping @anna', []],
        ['Wow! Great!', 'Wow! Great!', []],
        ['Tag #unknown project', 'Tag #unknown project', []],
        ['todayish plans', 'todayish plans', []],
        ['Sat down with legal', 'Sat down with legal', []],
        ['Leap party feb 29', 'Leap party', ['due' => '2028-02-29']],
    ],
    'hu' => [
        ['Nyomdát hívni ma', 'Nyomdát hívni', ['due' => '2026-11-26']],
        ['Számla kiküldése holnap', 'Számla kiküldése', ['due' => '2026-11-27']],
        ['Kirándulás tervezése holnapután', 'Kirándulás tervezése', ['due' => '2026-11-28']],
        ['Prezentáció átnézése pénteken', 'Prezentáció átnézése', ['due' => '2026-11-27']],
        ['Prezentáció átnézése péntek', 'Prezentáció átnézése', ['due' => '2026-11-27']],
        ['Heti riport csütörtökön', 'Heti riport', ['due' => '2026-11-26']],
        ['Egyeztetés hétfőn', 'Egyeztetés', ['due' => '2026-11-30']],
        ['Egyeztetés szerdán', 'Egyeztetés', ['due' => '2026-12-02']],
        ['Könyvelés lezárása jövő héten', 'Könyvelés lezárása', ['due' => '2026-11-30']],
        ['Könyvelés lezárása jövő hét', 'Könyvelés lezárása', ['due' => '2026-11-30']],
        ['Domain megújítása dec 3', 'Domain megújítása', ['due' => '2026-12-03']],
        ['Domain megújítása dec. 3.', 'Domain megújítása', ['due' => '2026-12-03']],
        ['Domain megújítása december 3.', 'Domain megújítása', ['due' => '2026-12-03']],
        ['Adóbevallás jan 5', 'Adóbevallás', ['due' => '2027-01-05']],
        ['Kickoff nov 26', 'Kickoff', ['due' => '2026-11-26']],
        ['Brief küldése #ügyfélprojekt', 'Brief küldése', ['project' => 'P1']],
        ['Brief küldése #UGYFELPROJEKT', 'Brief küldése', ['project' => 'P1']],
        ['Kérdezd meg @bence a szöveget', 'Kérdezd meg a szöveget', ['assignee' => 's2']],
        ['Kérdezd meg @kovács a szöveget', 'Kérdezd meg a szöveget', ['assignee' => 's1']],
        ['Leállt a szerver !!!', 'Leállt a szerver', ['priority' => 'urgent']],
        ['Kiadás holnap #weboldal @bence !!', 'Kiadás', ['due' => '2026-11-27', 'project' => 'P3', 'assignee' => 's2', 'priority' => 'high']],
        ['Report tomorrow', 'Report', ['due' => '2026-11-27']],
        ['Megbeszélés friday', 'Megbeszélés', ['due' => '2026-11-27']],
        ['Megbeszélés hétfőn vagy kedden', 'Megbeszélés hétfőn vagy kedden', []],
        ['Hét pontos lista', 'Hét pontos lista', []],
        ['Mamut feladat', 'Mamut feladat', []],
        ['Lakbér febr 30', 'Lakbér febr 30', []],
        ['Szólj @anna', 'Szólj @anna', []],
        ['Hívd fel dec. 3-án', 'Hívd fel', ['due' => '2026-12-03']],
        ['Leadás december 3-ig', 'Leadás', ['due' => '2026-12-03']],
        ['Vas megyei ügyfél hívása', 'Vas megyei ügyfél hívása', []],
    ],
    'de' => [
        ['Druckerei anrufen heute', 'Druckerei anrufen', ['due' => '2026-11-26']],
        ['Rechnung senden morgen', 'Rechnung senden', ['due' => '2026-11-27']],
        ['Ausflug planen übermorgen', 'Ausflug planen', ['due' => '2026-11-28']],
        ['Präsentation prüfen am Freitag', 'Präsentation prüfen', ['due' => '2026-11-27']],
        ['Präsentation prüfen Fr.', 'Präsentation prüfen', ['due' => '2026-11-27']],
        ['Wochenbericht Donnerstag', 'Wochenbericht', ['due' => '2026-11-26']],
        ['Abstimmung am Montag', 'Abstimmung', ['due' => '2026-11-30']],
        ['Abstimmung Mittwoch', 'Abstimmung', ['due' => '2026-12-02']],
        ['Buchhaltung abschließen nächste Woche', 'Buchhaltung abschließen', ['due' => '2026-11-30']],
        ['Domain verlängern 3. Dez.', 'Domain verlängern', ['due' => '2026-12-03']],
        ['Domain verlängern 3. Dezember', 'Domain verlängern', ['due' => '2026-12-03']],
        ['Domain verlängern Dez 3', 'Domain verlängern', ['due' => '2026-12-03']],
        ['Steuer 5. Januar', 'Steuer', ['due' => '2027-01-05']],
        ['Kickoff 26. Nov.', 'Kickoff', ['due' => '2026-11-26']],
        ['Briefing #ügyfélprojekt', 'Briefing', ['project' => 'P1']],
        ['Briefing #website', 'Briefing', ['project' => 'P2']],
        ['Frag @bence nach dem Text', 'Frag nach dem Text', ['assignee' => 's2']],
        ['Server ausgefallen !!!', 'Server ausgefallen', ['priority' => 'urgent']],
        ['Logo anpassen !!', 'Logo anpassen', ['priority' => 'high']],
        ['Release morgen #website @bence !', 'Release', ['due' => '2026-11-27', 'project' => 'P2', 'assignee' => 's2', 'priority' => 'medium']],
        ['Report tomorrow', 'Report', ['due' => '2026-11-27']],
        ['Termin friday', 'Termin', ['due' => '2026-11-27']],
        ['Termin Montag oder Dienstag', 'Termin Montag oder Dienstag', []],
        ['So geht das nicht', 'So geht das nicht', []],
        ['Miete 30. Feb.', 'Miete 30. Feb.', []],
        ['Morgenrunde vorbereiten', 'Morgenrunde vorbereiten', []],
        ['Sag @anna Bescheid', 'Sag @anna Bescheid', []],
        ['Mach es so.', 'Mach es so.', []],
    ],
    'ru' => [
        ['Позвонить в типографию сегодня', 'Позвонить в типографию', ['due' => '2026-11-26']],
        ['Отправить счёт завтра', 'Отправить счёт', ['due' => '2026-11-27']],
        ['Спланировать выезд послезавтра', 'Спланировать выезд', ['due' => '2026-11-28']],
        ['Проверить презентацию в пятницу', 'Проверить презентацию', ['due' => '2026-11-27']],
        ['Проверить презентацию пт', 'Проверить презентацию', ['due' => '2026-11-27']],
        ['Недельный отчёт четверг', 'Недельный отчёт', ['due' => '2026-11-26']],
        ['Созвон в понедельник', 'Созвон', ['due' => '2026-11-30']],
        ['Созвон в среду', 'Созвон', ['due' => '2026-12-02']],
        ['Закрыть отчётность на следующей неделе', 'Закрыть отчётность', ['due' => '2026-11-30']],
        ['Продлить домен 3 дек', 'Продлить домен', ['due' => '2026-12-03']],
        ['Продлить домен 3 декабря', 'Продлить домен', ['due' => '2026-12-03']],
        ['Продлить домен до 3 декабря', 'Продлить домен', ['due' => '2026-12-03']],
        ['Налоги 5 января', 'Налоги', ['due' => '2027-01-05']],
        ['Старт 26 нояб', 'Старт', ['due' => '2026-11-26']],
        ['Бриф #ügyfélprojekt', 'Бриф', ['project' => 'P1']],
        ['Бриф #website', 'Бриф', ['project' => 'P2']],
        ['Спросить @дмитрий про текст', 'Спросить про текст', ['assignee' => 's4']],
        ['Спросить @орлов про текст', 'Спросить про текст', ['assignee' => 's4']],
        ['Сервер упал !!!', 'Сервер упал', ['priority' => 'urgent']],
        ['Релиз завтра #website @bence !!', 'Релиз', ['due' => '2026-11-27', 'project' => 'P2', 'assignee' => 's2', 'priority' => 'high']],
        ['Report tomorrow', 'Report', ['due' => '2026-11-27']],
        ['Встреча friday', 'Встреча', ['due' => '2026-11-27']],
        ['Встреча в понедельник или вторник', 'Встреча в понедельник или вторник', []],
        ['Аренда 30 февраля', 'Аренда 30 февраля', []],
        ['Завтрак с командой', 'Завтрак с командой', []],
        ['Написать @anna', 'Написать @anna', []],
    ],
    'es' => [
        ['Llamar a la imprenta hoy', 'Llamar a la imprenta', ['due' => '2026-11-26']],
        ['Enviar factura mañana', 'Enviar factura', ['due' => '2026-11-27']],
        ['Planear salida pasado mañana', 'Planear salida', ['due' => '2026-11-28']],
        ['Revisar presentación el viernes', 'Revisar presentación', ['due' => '2026-11-27']],
        ['Revisar presentación vie', 'Revisar presentación', ['due' => '2026-11-27']],
        ['Informe semanal jueves', 'Informe semanal', ['due' => '2026-11-26']],
        ['Reunión el lunes', 'Reunión', ['due' => '2026-11-30']],
        ['Reunión miércoles', 'Reunión', ['due' => '2026-12-02']],
        ['Cerrar contabilidad la próxima semana', 'Cerrar contabilidad', ['due' => '2026-11-30']],
        ['Cerrar contabilidad la semana que viene', 'Cerrar contabilidad', ['due' => '2026-11-30']],
        ['Renovar dominio 3 dic', 'Renovar dominio', ['due' => '2026-12-03']],
        ['Renovar dominio 3 de diciembre', 'Renovar dominio', ['due' => '2026-12-03']],
        ['Impuestos 5 de enero', 'Impuestos', ['due' => '2027-01-05']],
        ['Arranque 26 nov', 'Arranque', ['due' => '2026-11-26']],
        ['Brief #ugyfelprojekt', 'Brief', ['project' => 'P1']],
        ['Brief #website', 'Brief', ['project' => 'P2']],
        ['Preguntar a @bence por el texto', 'Preguntar a por el texto', ['assignee' => 's2']],
        ['Servidor caído !!!', 'Servidor caído', ['priority' => 'urgent']],
        ['Logo nuevo !', 'Logo nuevo', ['priority' => 'medium']],
        ['Lanzar mañana #website @bence !!', 'Lanzar', ['due' => '2026-11-27', 'project' => 'P2', 'assignee' => 's2', 'priority' => 'high']],
        ['Report tomorrow', 'Report', ['due' => '2026-11-27']],
        ['Reunión friday', 'Reunión', ['due' => '2026-11-27']],
        ['Reunión el lunes o el martes', 'Reunión el lunes o el martes', []],
        ['Viaje al mar', 'Viaje al mar', []],
        ['Alquiler 30 de febrero', 'Alquiler 30 de febrero', []],
        ['Escribir a @anna', 'Escribir a @anna', []],
    ],
];

function quickAdd(string $text, string $locale, array $literal = []): QuickAddResult
{
    return (new QuickAddParser)->parse($text, $locale, new DateTimeImmutable('2026-11-26'), $locale === 'en' ? 0 : 1, QA_PROJECTS, QA_PEOPLE, $literal);
}

describe('QuickAddParser — M1.4', function () use ($cases) {
    foreach ($cases as $locale => $rows) {
        it("has at least 25 table cases in {$locale}", fn () => expect(count($rows))->toBeGreaterThanOrEqual(25));

        it("parses dates, #project, @person and ! priority in {$locale}", function (string $input, string $title, array $expected) use ($locale) {
            $result = quickAdd($input, $locale);
            $found = [];
            foreach ($result->tokens as $token) {
                $found[$token['type'] === 'due' ? 'due' : $token['type']] = $token['value'];
            }
            expect($found)->toEqual($expected)->and($result->title)->toBe($title);
        })->with($rows);
    }

    it('accepts English tokens in every language', function (string $locale) {
        expect(quickAdd('Report tomorrow next to nothing', $locale)->value('due'))->toBe('2026-11-27')
            ->and(quickAdd('Plan friday', $locale)->value('due'))->toBe('2026-11-27')
            ->and(quickAdd('Renew dec 3', $locale)->value('due'))->toBe('2026-12-03');
    })->with(['hu', 'de', 'ru', 'es']);

    it('leaves text the user turned back into plain text alone (Backspace on a chip)', function () {
        $result = quickAdd('Holnap reggel indulunk holnap', 'hu', ['Holnap']);
        expect($result->title)->toBe('Holnap reggel indulunk')->and($result->value('due'))->toBe('2026-11-27');
        expect(quickAdd('Send tomorrow', 'en', ['tomorrow'])->value('due'))->toBeNull();
    });

    it('gives each token its character offsets in the typed text (for the chips)', function () {
        $result = quickAdd('Kiadás holnap #weboldal', 'hu');
        expect($result->tokens)->toBe([
            ['type' => 'due', 'start' => 7, 'end' => 13, 'text' => 'holnap', 'value' => '2026-11-27'],
            ['type' => 'project', 'start' => 14, 'end' => 23, 'text' => '#weboldal', 'value' => 'P3'],
        ]);
    });
});

/*
 * M6.2 T4 (Figma 138:18615 dev note 2): a date range in five languages — the due token carries its
 * start (range_start; `start` is the token's character offset). "Today" is Thursday 2026-11-26, so March is next year's.
 */
describe('QuickAddParser ranges — M6.2', function () {
    it('parses a range into a start and a due date', function (string $locale, string $input, string $title, ?string $start, ?string $due) {
        $result = quickAdd($input, $locale);
        $token = collect($result->tokens)->firstWhere('type', 'due');
        expect($result->title)->toBe($title)
            ->and($token['value'] ?? null)->toBe($due)
            ->and($token['range_start'] ?? null)->toBe($start);
    })->with([
        ['en', 'Offsite Mar 3-7', 'Offsite', '2027-03-03', '2027-03-07'],
        ['en', 'Offsite Mar 3–7', 'Offsite', '2027-03-03', '2027-03-07'],
        ['en', 'Offsite 3-7 March', 'Offsite', '2027-03-03', '2027-03-07'],
        ['en', 'Offsite dec 1 - 5', 'Offsite', '2026-12-01', '2026-12-05'],
        ['en', 'Offsite Mar 7-3', 'Offsite Mar 7-3', null, null],
        ['en', 'Offsite Feb 27-31', 'Offsite Feb 27-31', null, null],
        ['hu', 'Kiállítás márc 3–7', 'Kiállítás', '2027-03-03', '2027-03-07'],
        ['hu', 'Kiállítás márc. 3–7.', 'Kiállítás', '2027-03-03', '2027-03-07'],
        ['hu', 'Kiállítás március 3-7-ig', 'Kiállítás', '2027-03-03', '2027-03-07'],
        ['hu', 'Kiállítás dec. 1–5.', 'Kiállítás', '2026-12-01', '2026-12-05'],
        ['de', 'Messe 3.–7. März', 'Messe', '2027-03-03', '2027-03-07'],
        ['de', 'Messe 3.-7. März', 'Messe', '2027-03-03', '2027-03-07'],
        ['de', 'Messe vom 1.–5. Dez.', 'Messe vom', '2026-12-01', '2026-12-05'],
        ['ru', 'Выставка 3–7 марта', 'Выставка', '2027-03-03', '2027-03-07'],
        ['ru', 'Выставка 1-5 декабря', 'Выставка', '2026-12-01', '2026-12-05'],
        ['es', 'Feria 3–7 mar', 'Feria', '2027-03-03', '2027-03-07'],
        ['es', 'Feria 3-7 de marzo', 'Feria', '2027-03-03', '2027-03-07'],
        ['es', 'Feria 1–5 dic', 'Feria', '2026-12-01', '2026-12-05'],
    ]);

    it('keeps a single date without a start', function () {
        $token = collect(quickAdd('Renew domain dec 3', 'en')->tokens)->firstWhere('type', 'due');
        expect($token['value'])->toBe('2026-12-03')->and($token)->not->toHaveKey('range_start');
    });
});
