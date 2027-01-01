<?php

declare(strict_types=1);

use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;
use App\Modules\Import\Infrastructure\Readers\Formats;
use App\Modules\Import\Infrastructure\Readers\MondayXlsxImporter;
use Tests\Support\MondayExport;
use Tests\TestCase;

uses(TestCase::class);

/*
 * M8.1 (ADR-0028): monday.com's "Export to Excel", read by its layout.
 */
function monday(?array $rows = null, ?array $columns = null): ImportedProject
{
    return (new MondayXlsxImporter)->read(new Source('board.xlsx', MondayExport::bytes($rows)), $columns);
}

/** @return array<string, ImportedTask> by title */
function byTitle(ImportedProject $project): array
{
    return array_combine(array_map(fn (ImportedTask $t): string => $t->title, $project->tasks), $project->tasks);
}

it('recognises the export and shows its first rows with their groups', function () {
    $source = new Source('board.xlsx', MondayExport::bytes());
    $importer = Formats::for($source);
    expect($importer->format())->toBe('monday_xlsx');
    $detected = $importer->detect($source);
    expect($detected->rows)->toBe(4)->and($detected->delimiter)->toBeNull()
        ->and($detected->labels['Status'])->toBe(['Working on it', 'Done']);
    $preview = $importer->preview($source);
    expect($preview['columns'][0])->toBe('#section')
        ->and(array_column($preview['rows'], '#section'))->toBe(['This month', 'This month', 'Next month', 'Next month'])
        ->and($preview['rows'][0]['Name'])->toBe('Hero copy');
});

it('makes groups sections, items tasks and subitems subtasks, in their order', function () {
    $project = monday();
    expect($project->name)->toBe('Website launch')->and($project->description)->toBe('Everything for the new site')
        ->and($project->sections)->toBe(['This month', 'Next month'])
        ->and(array_map(fn ($t) => $t->title, $project->tasks))->toBe(['Hero copy', 'Draft', 'Review', 'Logo', 'SEO audit', 'Just a name'])
        ->and($project->counts())->toMatchArray(['tasks' => 4, 'subtasks' => 2, 'completed' => 2])
        ->and($project->notices)->toBe([]); // the group's sums are not a row left unread
    $t = byTitle($project);
    expect($t['Draft']->parentExternalId)->toBe($t['Hero copy']->externalId)
        ->and($t['Hero copy']->section)->toBe('This month')->and($t['Just a name']->section)->toBe('Next month')
        ->and($t['Hero copy']->startOn)->toBe('2026-08-01')->and($t['Hero copy']->dueOn)->toBe('2026-08-17')
        ->and($t['Draft']->dueOn)->toBe('2026-08-05')
        ->and($t['Hero copy']->notes)->toBe('Two versions.')->and($t['Hero copy']->tags)->toBe(['copy', 'urgent']);
});

it('keeps every owner: the first is the assignee, the others with them', function () {
    $project = monday();
    $t = byTitle($project);
    expect($t['Hero copy']->assigneeKey)->toBe('name:Anna Kiss')->and($t['Hero copy']->coAssigneeKeys)->toBe(['name:Béla Nagy'])
        ->and($t['Draft']->assigneeKey)->toBe('name:Béla Nagy')->and($t['SEO audit']->assigneeKey)->toBeNull()
        ->and(array_keys($project->people))->toEqualCanonicalizing(['name:Anna Kiss', 'name:Béla Nagy']);
});

it('keeps the status as a choice field with its labels; a done label completes the task', function () {
    $project = monday();
    $fields = collect($project->fields)->keyBy('name');
    $t = byTitle($project);
    expect($fields['Status']->type)->toBe('select')->and($fields['Status']->options)->toBe(['Working on it', 'Done', 'Stuck'])
        ->and($fields['Priority']->type)->toBe('select')->and($fields['Budget']->type)->toBe('number')->and($fields['Launch day']->type)->toBe('date')
        ->and($fields->keys()->all())->toBe(['Status', 'Priority', 'Budget', 'Launch day'])
        ->and($t['Logo']->completed())->toBeTrue()->and($t['Draft']->completed())->toBeTrue()
        ->and($t['Hero copy']->completed())->toBeFalse()->and($t['Hero copy']->fields['monday:status'])->toBe('Working on it')
        ->and($t['Logo']->fields['monday:budget'])->toBe('300.5');
});

it('takes the done label and the due date chosen in the wizard instead of the guess', function () {
    $t = byTitle(monday(null, ['status' => 'Status', 'done' => 'Working on it', 'due_on' => 'Launch day', 'assignee' => 'Owner']));
    expect($t['Hero copy']->completed())->toBeTrue()->and($t['Logo']->completed())->toBeFalse()
        ->and($t['Hero copy']->dueOn)->toBe('2026-09-01');
});

it('knows a done label in each of our languages', function (string $label) {
    $rows = [['Board'], ['Group'], ['Elem', 'Állapot'], ['A', $label], ['B', 'Xyz']];
    expect(byTitle(monday($rows))['A']->completed())->toBeTrue()->and(byTitle(monday($rows))['B']->completed())->toBeFalse();
})->with(['Done', 'Kész', 'Erledigt', 'Готово', 'Listo']);

it('gives a task the same id when its status or group changed, and different ids to equal names', function () {
    $ids = fn (array $rows) => array_map(fn ($t) => $t->externalId, monday($rows)->tasks);
    $twice = [['Board'], ['G1'], ['Name', 'Status'], ['Same', 'Stuck'], ['Same', 'Done']];
    expect($ids(MondayExport::board('Done')))->toBe($ids(MondayExport::board()))
        ->and(array_unique($ids($twice)))->toHaveCount(2)
        ->and($ids([['Board'], ['Moved'], ['Name', 'Status'], ['Same', 'Done'], ['Same', 'Done']]))->toBe($ids($twice));
});

it('uses monday\'s own item id when the board shows it', function () {
    $project = monday([['Board'], ['G'], ['Name', 'Status', 'Item ID (auto generated)'], ['A', 'Done', '1234567890'], ['B', 'Stuck', 1234567891]]);
    expect(array_map(fn ($t) => $t->externalId, $project->tasks))->toBe(['file:1234567890', 'file:1234567891'])
        ->and(array_map(fn ($f) => $f->name, $project->fields))->toBe(['Status']);
});

it('says how many rows it could not place instead of dropping them in silence', function () {
    $project = monday([['Board'], ['G'], ['Name', 'Status'], ['A', 'Done'], ['', 'orphan 1'], ['', 'orphan 2'], ['B', 'Stuck']]);
    expect($project->notices)->toBe(['rows_unread' => 2])->and($project->tasks)->toHaveCount(2);
});

it('refuses what is not such an export', function (string $bytes) {
    expect(fn () => Formats::for(new Source('x.xlsx', $bytes)))->toThrow(fn (ImportRefused $e) => expect($e->errorCode())->toBe('import_unreadable'));
})->with([
    'an ordinary table' => fn () => MondayExport::bytes([['Name', 'Price'], ['Apple', 3]]),
    'a broken zip' => "PK\x03\x04 not really",
    'text named xlsx' => 'Name,Status',
]);

/** @param  array<string, string>  $entries */
function zipped(array $entries): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'bomb');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

function refusedAs(string $code, string $bytes): void
{
    expect(fn () => Formats::for(new Source('x.xlsx', $bytes)))->toThrow(fn (ImportRefused $e) => expect($e->errorCode())->toBe($code))
        ->and(glob(sys_get_temp_dir().'/vtxlsx-'.getmypid().'-*'))->toBe([]); // nothing stays in the shared /tmp
}

describe('a hostile workbook — security review of M8.1.1', function () {
    it('is refused when it unpacks to far more than it is, whatever size it states', function () {
        $size = 10 * 1024 * 1024;
        $bytes = zipped(['xl/workbook.xml' => '<workbook/>', ...array_combine(array_map(fn ($i) => "xl/media/{$i}.bin", range(1, 6)), array_fill(0, 6, str_repeat("\0", $size)))]);
        expect(strlen($bytes))->toBeLessThan(1024 * 1024);
        refusedAs('import_sheet_too_large', $bytes);
        // The same with its directory claiming 1000 bytes an entry.
        $lying = str_replace(pack('V', $size), pack('V', 1000), $bytes);
        expect($lying)->not->toBe($bytes)
            ->and(fn () => Formats::for(new Source('x.xlsx', $lying)))->toThrow(ImportRefused::class)
            ->and(glob(sys_get_temp_dir().'/vtxlsx-'.getmypid().'-*'))->toBe([]);
    });

    it('is refused for too many rows, empty ones too, and for too many cells', function (string $rows) {
        $zip = new ZipArchive;
        $path = (string) tempnam(sys_get_temp_dir(), 'rows');
        file_put_contents($path, MondayExport::bytes([['Board'], ['G'], ['Name', 'Status'], ['A', 'Done']]));
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</sheetData>', $rows.'</sheetData>', $sheet));
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);
        expect(fn () => (new MondayXlsxImporter)->read(new Source('x.xlsx', $bytes)))->toThrow(fn (ImportRefused $e) => expect($e->errorCode())->toBe('import_sheet_too_large'))
            ->and(glob(sys_get_temp_dir().'/vtxlsx-'.getmypid().'-*'))->toBe([]);
    })->with([
        'empty rows' => fn () => str_repeat('<row/>', 50_001),
        'cells' => fn () => '<row>'.str_repeat('<c/>', 500_001).'</row>',
        'rows that claim to be wide' => fn () => str_repeat('<row spans="1:16384"><c><v>1</v></c></row>', 320),
    ]);

    it('clears what a killed process left in /tmp, and only that', function () {
        $old = sys_get_temp_dir().'/vtxlsx-old';
        $other = sys_get_temp_dir().'/other-old';
        foreach ([$old, $other] as $folder) {
            mkdir($folder);
            touch($folder, time() - 7200);
        }
        monday();
        expect(is_dir($old))->toBeFalse()->and(is_dir($other))->toBeTrue();
        rmdir($other);
    });

    it('drops control characters and tells equal names apart', function () {
        $project = monday([['Board'], ['G'], ['Name', 'Status'], ["A\x01B", 'Done'], ...array_fill(0, 300, ['Same', 'Stuck'])]);
        expect($project->tasks[0]->title)->not->toContain("\x01")
            ->and(array_unique(array_map(fn ($t) => $t->externalId, $project->tasks)))->toHaveCount(301);
    });
});

describe('review of M8.1.1', function () {
    it('finds the subitems in a language it has no word for, through the board\'s own column', function () {
        $h = ['Nom', 'Sous-éléments', 'Statut'];
        $project = monday([['Board'], ['G'], $h, ['A', 'Un', 'Stuck'], ['Sous-éléments', 'Nom', 'Statut'], ['', 'Un', 'Done'], ['B', '', 'Done']]);
        expect(array_map(fn ($t) => $t->title, $project->tasks))->toBe(['A', 'Un', 'B'])->and($project->notices)->toBe([]);
    });

    it('counts rows it cannot place, also at the end of a group and of the file', function () {
        $project = monday([['Board'], ['G'], ['Name', 'Status'], ['A', 'Stuck'], ['', 'orphan'], ['H'], ['Name', 'Status'], ['B', 'Stuck'], ['', 'orphan']]);
        expect($project->notices)->toBe(['rows_unread' => 2]);
    });

    it('does not take a group\'s sums for a subitem', function () {
        $project = monday([['Board'], ['G'], ['Name', 'Budget', 'Subitems'], ['A', 1500, 'One'], ['Subitems', 'Name', 'Status'], ['', 'One', 'Done'], ['', 1500]]);
        expect(array_map(fn ($t) => $t->title, $project->tasks))->toBe(['A', 'One']);
    });

    it('guesses only when nothing was chosen: a cleared choice stays cleared', function () {
        $source = new Source('board.xlsx', MondayExport::bytes());
        expect((new MondayXlsxImporter)->read($source)->counts()['completed'])->toBe(2)
            ->and((new MondayXlsxImporter)->read($source, [])->counts()['completed'])->toBe(1); // only the subitem's own "Done"
    });

    it('keeps a subitem\'s own done label beside the one chosen for the board', function () {
        $t = byTitle(monday(null, ['status' => 'Status', 'done' => 'Working on it']));
        expect($t['Hero copy']->completed())->toBeTrue()->and($t['Draft']->completed())->toBeTrue()->and($t['Review']->completed())->toBeFalse();
    });

    it('leaves out the skipped columns', function () {
        expect(array_map(fn ($f) => $f->name, monday(null, ['status' => 'Status', 'skip' => 'Budget,Notes,Tags,Owner'])->fields))->not->toContain('Budget', 'Notes', 'Tags');
    });
});
