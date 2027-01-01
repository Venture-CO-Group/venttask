<?php

declare(strict_types=1);

use App\Modules\Import\Domain\Model\ImportedAttachment;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\Source;
use App\Modules\Import\Infrastructure\Readers\LabelColor;
use App\Modules\Import\Infrastructure\Readers\MondayApiImporter;
use Tests\Support\FakeMonday;

/* M8.1.2 (ADR-0028): what a board's snapshot becomes. */

/**
 * @param  list<list<array<string, mixed>>>  $items  each the column values of one item
 * @param  array<string, mixed>  $more
 */
function boardOf(array $items, array $more = []): ImportedProject
{
    $rows = array_map(fn (int $i, array $values): array => ['id' => (string) (100 + $i), 'name' => "Item {$i}", 'created_at' => '2026-01-01T00:00:00Z', 'group' => null, 'assets' => [], 'subitems' => [], 'column_values' => $values], array_keys($items), $items);

    return (new MondayApiImporter)->read(new Source('b', (string) json_encode(['monday' => ['id' => '9', 'name' => 'B', 'groups' => [], 'items' => $rows, 'updates' => [], 'users' => [], ...$more]])));
}

$label = fn (string $text, string $color): array => FakeMonday::column('status', 'Score', $text, ['label' => $text, 'label_style' => ['color' => $color]]);

it('keeps the colour of labels that are numbers', function () use ($label) {
    $field = boardOf([[$label('1', '#e2445c')], [$label('2', '#00c875')], [$label('3', '#579bfc')], [$label('1', '#e2445c')]])->fields[0];
    expect([$field->colors['1'], $field->colors['2'], $field->colors['3']])->toBe(['sec', 'pay', 'mail'])->and($field->colors)->toHaveCount(3);
});

it('gives two columns of one title two fields, and the subitems\' same column the same one', function () {
    $text = fn (string $id, string $value): array => [...FakeMonday::column('text', 'Note', $value), 'id' => $id];
    $project = boardOf([[$text('a', 'one'), $text('b', 'two')], [$text('a', ''), $text('b', 'four')]]);
    expect(array_map(fn ($f) => $f->name, $project->fields))->toBe(['Note', 'Note (2)'])
        ->and($project->tasks[0]->fields)->toBe(['monday:note' => 'one', 'monday:note (2)' => 'two'])
        ->and($project->tasks[1]->fields)->toBe(['monday:note (2)' => 'four']);
});

it('counts formula columns, reads a rating as a number', function () {
    $project = boardOf([[FakeMonday::column('formula', 'Total', ''), FakeMonday::column('rating', 'Stars', '4')]]);
    expect($project->notices)->toBe(['formulas_unread' => 1])->and($project->fields[0]->type)->toBe('number');
});

it('names a person from their comment when the user list does not have them', function () {
    $owner = FakeMonday::column('people', 'Owner', 'Kata', ['persons_and_teams' => [['id' => '72', 'kind' => 'person']]]);
    $project = boardOf([[$owner]], ['updates' => ['100' => [['id' => 'u', 'text_body' => 'Hi', 'created_at' => null, 'creator' => ['id' => '72', 'name' => 'Kata', 'email' => 'Kata@agency.test'], 'replies' => []]]]]);
    expect($project->people['monday:72']->name)->toBe('Kata')->and($project->people['monday:72']->email)->toBe('kata@agency.test');
});

it('brings docs as links, counts a broken file, and the files of updates and replies', function () {
    $files = FakeMonday::column('file', 'Files', null, ['files' => [[], ['doc_id' => 'd1', 'doc_url' => 'https://venture.monday.com/docs/1'], ['invalid_id' => '77', 'invalid_name' => 'lost.pdf']]]);
    $update = ['id' => 'u', 'text_body' => '', 'created_at' => null, 'creator' => null, 'assets' => [['id' => '5', 'name' => 'a.pdf']], 'replies' => [['id' => 'r', 'text_body' => '', 'creator' => null, 'created_at' => null, 'assets' => [['id' => '6', 'name' => 'b.pdf']]]]];
    $attachments = boardOf([[$files]], ['updates' => ['100' => [$update]]])->tasks[0]->attachments;
    expect(array_map(fn (ImportedAttachment $a) => [$a->externalId, $a->isHosted(), $a->viewUrl], $attachments))->toEqualCanonicalizing([
        ['5', true, null], ['6', true, null], ['link:d1', false, 'https://venture.monday.com/docs/1'], ['77', false, null],
    ]);
});

it('finds the closest of our option colours', function () {
    expect(array_map(LabelColor::nearest(...), ['#00c875', '#df2f4a', '#fdab3d', '#ffcb00', '#579bfc', '#c4c4c4', 'red', null]))->toBe(['pay', 'sec', 'support', 'task', 'mail', null, null, null]);
});

it('reads what it can of malformed data', function () {
    $project = boardOf([[FakeMonday::column('text', "No\x00te", "a\x00b")], [FakeMonday::column('text', 'Note', null, ['text' => ['x']])]], ['users' => [['name' => 'no id'], 'x'], 'updates' => ['100' => [['text_body' => 'no id'], ['id' => str_repeat('9', 300), 'text_body' => 'long id']]]]);
    expect($project->tasks)->toHaveCount(2)->and($project->tasks[0]->fields)->toBe(['monday:note' => 'ab'])->and($project->tasks[0]->comments)->toBe([])->and($project->people)->toBe([]);
});
