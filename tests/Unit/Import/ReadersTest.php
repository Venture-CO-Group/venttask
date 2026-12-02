<?php

declare(strict_types=1);

use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;
use App\Modules\Import\Infrastructure\Readers\AsanaCsvImporter;
use App\Modules\Import\Infrastructure\Readers\Formats;
use App\Modules\Import\Infrastructure\Readers\GenericCsvImporter;
use Tests\TestCase;

uses(TestCase::class);

/*
 * M4.1 (spec 11.1–11.3, ADR-0009): the file importers read the real Asana exports
 * (docs/fixtures/asana) and small made-up files for what those lack (tests/Fixtures/import).
 */
function importSource(string $path): Source
{
    return new Source(basename($path), (string) file_get_contents(base_path($path)));
}

/** @return array<string, ImportedTask> */
function byExternalId(array $tasks): array
{
    return array_column(array_map(fn (ImportedTask $t): array => ['id' => $t->externalId, 't' => $t], $tasks), 't', 'id');
}

describe('the real Asana export — M4.1', function () {
    it('reads the CSV: every row, the sections, dates, the custom fields typed by guess', function () {
        $csv = importSource('docs/fixtures/asana/szabadsag-2026.csv');
        $importer = Formats::for($csv);
        expect($importer->format())->toBe('asana_csv');
        $detected = $importer->detect($csv);
        expect([$detected->encoding, $detected->delimiter, $detected->rows])->toBe(['utf-8-bom', ',', 82]);

        $project = $importer->read($csv);
        $fields = collect($project->fields)->keyBy('name');
        expect($project->name)->toBe('Szabadság kérelem 2026')
            ->and($project->counts())->toMatchArray(['tasks' => 82, 'subtasks' => 0, 'sections' => 18, 'completed' => 60])
            ->and($fields['Jóváhagyva']->type)->toBe('select')->and($fields['Jóváhagyva']->options)->toBe(['Igen'])
            ->and($fields['Nap']->type)->toBe('number')
            ->and(count(array_filter($project->tasks, fn ($t) => $t->dueOn !== null)))->toBe(57)
            ->and(count(array_filter($project->tasks, fn ($t) => $t->startOn !== null)))->toBe(46);
        // People come with their e-mail when the export gives one — matching is by e-mail.
        expect(array_filter($project->people, fn ($p) => $p->email !== null))->not->toBeEmpty();
    });

    it('reads the JSON of the same project to the same tasks, sections and states', function () {
        $json = importSource('docs/fixtures/asana/szabadsag-2026.json');
        $importer = Formats::for($json);
        expect($importer->format())->toBe('asana_json');
        $fromJson = $importer->read($json);
        $fromCsv = Formats::for(importSource('docs/fixtures/asana/szabadsag-2026.csv'))->read(importSource('docs/fixtures/asana/szabadsag-2026.csv'));

        expect(array_keys(byExternalId($fromJson->tasks)))->toEqualCanonicalizing(array_keys(byExternalId($fromCsv->tasks)))
            ->and($fromJson->sections)->toEqualCanonicalizing($fromCsv->sections)
            ->and($fromJson->counts())->toMatchArray(['tasks' => 82, 'completed' => 60, 'sections' => 18]);
        $csv = byExternalId($fromCsv->tasks);
        foreach ($fromJson->tasks as $task) {
            expect([$task->title, $task->section, $task->dueOn, $task->startOn, $task->completed()])
                ->toBe([$csv[$task->externalId]->title, $csv[$task->externalId]->section, $csv[$task->externalId]->dueOn, $csv[$task->externalId]->startOn, $csv[$task->externalId]->completed()]);
        }
        expect(count(array_filter($fromJson->tasks, fn ($t) => $t->followerKeys !== [])))->toBeGreaterThan(0);
    });
});

describe('what the real export lacks — M4.1', function () {
    it('keeps subtasks at any depth, tags, multi-homing, time of day, dependencies, milestones and every field type', function () {
        $project = Formats::for(importSource('tests/Fixtures/import/asana-rich.json'))->read(importSource('tests/Fixtures/import/asana-rich.json'));
        $tasks = byExternalId($project->tasks);
        $types = collect($project->fields)->mapWithKeys(fn ($f) => [$f->name => $f->type])->all();

        expect(array_map(fn ($t) => $t->externalId, $project->tasks))->toBe(['t1', 't2', 't3', 't4']) // parents first, the duplicate once
            ->and([$tasks['t2']->parentExternalId, $tasks['t3']->parentExternalId])->toBe(['t1', 't2'])
            ->and($tasks['t2']->assigneeKey)->not->toBeNull() // the fuller copy won
            ->and($tasks['t1']->tags)->toBe(['copy', 'urgent'])
            ->and($tasks['t1']->otherProjects)->toBe(['Marketing'])
            ->and($tasks['t1']->dueAt)->toBe('2026-04-01T15:30:00Z')
            ->and($tasks['t1']->notes)->toBe("Write it.\nTwice.")
            ->and($tasks['t4']->blockedBy)->toBe(['t1'])->and($tasks['t4']->milestone)->toBeTrue()
            ->and($tasks['t3']->completedAt)->toBe('2026-03-05T10:00:00Z')
            ->and($types)->toBe(['Priority' => 'select', 'Estimate' => 'number', 'Channels' => 'multi_select', 'Launch day' => 'date', 'Reviewer' => 'person', 'Brief' => 'text'])
            ->and(collect($project->fields)->firstWhere('name', 'Priority')->options)->toBe(['High', 'Low'])
            ->and($tasks['t1']->fields)->toMatchArray(['asana:cf1' => 'High', 'asana:cf2' => '2.5', 'asana:cf3' => ['Web', 'Mail'], 'asana:cf4' => '2026-04-10', 'asana:cf5' => ['asana:u2'], 'asana:cf6' => 'See doc'])
            ->and($project->people['asana:u1']->email)->toBe('anna@example.test');
    });

    it('builds the tree of a flat Asana CSV from "Parent task", and resolves dependencies', function () {
        $project = Formats::for(importSource('tests/Fixtures/import/asana-subtasks.csv'))->read(importSource('tests/Fixtures/import/asana-subtasks.csv'));
        $tasks = byExternalId($project->tasks);
        expect([$tasks['2']->parentExternalId, $tasks['3']->parentExternalId])->toBe(['1', '2'])
            ->and($project->counts())->toMatchArray(['tasks' => 1, 'subtasks' => 2, 'tags' => 2])
            ->and($tasks['1']->otherProjects)->toBe(['Marketing'])
            ->and($tasks['3']->blockedBy)->toBe(['1'])
            ->and($project->fields[0]->type)->toBe('select');
    });

    it('reads a Windows-1250, semicolon CSV with a line break inside a cell, by the columns one chose', function () {
        $file = importSource('tests/Fixtures/import/generic-cp1250.csv');
        $importer = Formats::for($file);
        $detected = $importer->detect($file);
        expect([$importer->format(), $detected->encoding, $detected->delimiter, $detected->rows])->toBe(['generic_csv', 'windows-1250', ';', 2]);

        $columns = GenericCsvImporter::guess($detected->columns);
        expect($columns)->toMatchArray(['title' => 'Feladat', 'notes' => 'Leírás', 'section' => 'Állapot', 'assignee' => 'Felelős', 'assignee_email' => 'E-mail', 'due_on' => 'Határidő', 'completed_at' => 'Kész', 'tags' => 'Címkék']);
        $project = $importer->read($file, $columns);
        [$first, $second] = $project->tasks;
        expect($first->title)->toBe('Árvíztűrő tükörfúrógép')->and($first->notes)->toBe("két\nsor")
            ->and($first->dueOn)->toBe('2026-05-01')->and($first->tags)->toBe(['a', 'b'])
            ->and($project->people[$first->assigneeKey]->email)->toBe('ors@example.test')
            ->and($second->completed())->toBeTrue()->and($first->completed())->toBeFalse()
            ->and($project->fields[0]->name)->toBe('Óra')->and($project->fields[0]->type)->toBe('number');
        // The same file read again gives the same ids: a re-import updates, never duplicates.
        expect(array_map(fn ($t) => $t->externalId, $importer->read($file, $columns)->tasks))->toBe(array_map(fn ($t) => $t->externalId, $project->tasks));
    });
});

describe('bad files — M4.1', function () {
    it('says plainly what is wrong', function (string $name, string $bytes, string $code) {
        expect(fn () => Formats::for(new Source($name, $bytes))->read(new Source($name, $bytes), ['title' => 'Name']))
            ->toThrow(fn (ImportRefused $e) => expect($e->errorCode())->toBe($code));
    })->with([
        'not an Asana JSON' => ['x.json', '{"hello": 1}', 'import_unreadable'],
        'broken Asana JSON' => ['x.json', '{"data": [{"gid": "1"', 'import_unreadable'],
        'a spreadsheet' => ['x.xlsx', "PK\x03\x04\0\0", 'import_unreadable'],
        'only a header' => ['x.csv', "Name,Due\n", 'import_empty'],
        'no title column chosen' => ['x.csv', "Task,Due\nA,2026-01-01\n", 'import_no_title'],
    ]);
});

describe('the Asana CSV "Actual time" total — M6.13 (H55 (5))', function () {
    it('reads the cell as minutes; empty, zero or unreadable is nothing', function (string $cell, ?int $minutes) {
        expect(AsanaCsvImporter::minutes($cell))->toBe($minutes);
    })->with([
        'minutes' => ['90', 90],
        'decimal minutes' => ['12,6', 13],
        'h:mm' => ['1:30', 90],
        'hours and minutes' => ['2h 15m', 135],
        'hours only' => ['3h', 180],
        'empty' => ['', null],
        'zero' => ['0', null],
        'text' => ['soon', null],
    ]);

    it('dates it at the completion day, else the creation day — the same in every time zone; it is not a custom field', function (string $zone) {
        date_default_timezone_set($zone);
        try {
            $csv = new Source('t.csv', "Task ID,Created At,Completed At,Last Modified,Name,Section/Column,Assignee,Assignee Email,Start Date,Due Date,Tags,Notes,Projects,Parent task,Blocked By (Dependencies),Blocking (Dependencies),Actual time\n"
                ."1,2026-11-01,2026-11-20,,Done,S,,,,,,,P,,,,90\n2,2026-11-05,,,Open,S,,,,,,,P,,,,\n");
            $project = Formats::for($csv)->read($csv);
            $tasks = byExternalId($project->tasks);
            expect([$tasks['1']->actualMinutes, $tasks['1']->actualOn])->toBe([90, '2026-11-20'])
                ->and([$tasks['2']->actualMinutes, $tasks['2']->actualOn])->toBe([null, '2026-11-05'])
                ->and(collect($project->fields)->pluck('name')->all())->not->toContain('Actual time');
        } finally {
            date_default_timezone_set('UTC');
        }
    })->with(['Europe/Budapest', 'UTC', 'America/Mexico_City']);
});
