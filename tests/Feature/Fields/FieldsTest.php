<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M3.4 (spec 4, 8.3; Figma 115:6271, 116:6362): workspace labels, and a project's custom fields of
 * seven types with typed values.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data');
});

function label(object $test, string $name, string $color = 'mail'): string
{
    return $test->postJson(Api::url($test->ws, 'labels'), ['name' => $name, 'color' => $color], Api::key())->assertCreated()->json('data.id');
}

function field(object $test, string $name, string $type, array $options = []): string
{
    return $test->postJson(Api::url($test->ws, "projects/{$test->project['id']}/fields"), ['name' => $name, 'type' => $type, 'options' => $options], Api::key())->assertCreated()->json('data.id');
}

function setField(object $test, string $field, mixed $value, ?string $task = null): TestResponse
{
    return $test->putJson(Api::url($test->ws, 'tasks/'.($task ?? $test->task['id'])."/fields/{$field}"), ['value' => $value]);
}

describe('labels — M3.4', function () {
    it('creates coloured labels with unique names, puts several on a task, and says so on the timeline', function () {
        $copy = label($this, 'Copy');
        $bug = label($this, 'Bug', 'support');
        $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'copy', 'color' => 'mail'], Api::key())->assertUnprocessable()->assertJsonPath('code', 'label_name_taken');

        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$copy, $bug]])->assertOk()->assertJsonPath('data.0.name', 'Bug');
        $extras = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->assertOk()->json('data');
        expect($extras['labels'][$this->task['id']])->toEqualCanonicalizing([$copy, $bug]);
        $line = collect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/timeline"))->json('items'))->firstWhere('kind', 'labels');
        expect($line['after']['labels'])->toBe(['Bug', 'Copy'])
            ->and(collect($this->getJson(Api::url($this->ws, 'labels'))->json('data'))->firstWhere('id', $copy)['tasks'])->toBe(1);
    });

    it('deletes a label off its tasks (Undo brings it back) and merges two into one', function () {
        $copy = label($this, 'Copy');
        $text = label($this, 'Text');
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$copy]])->assertOk();
        $undo = $this->deleteJson(Api::url($this->ws, "labels/{$copy}"))->assertOk()->json('undo_token');
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->json('data.labels'))->toBe([]);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->json('data.labels'))->toBe([$copy]);

        $this->postJson(Api::url($this->ws, "labels/{$copy}/merge"), ['into' => $text])->assertOk()->assertJsonPath('data.tasks', 1);
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->json('data.labels'))->toBe([$text])
            ->and(collect($this->getJson(Api::url($this->ws, 'labels'))->json('data'))->pluck('name')->all())->toBe(['Text']);
    });

    it('lets members manage labels and editors tag; guests manage nothing and see only labels shared with them', function () {
        $secret = label($this, 'Acquisition');
        $shared = label($this, 'Shared');
        $this->actingAs(Api::user($this->t['member']));
        label($this, 'Mine');
        $this->actingAs(Api::user($this->t['guest']));
        $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'G', 'color' => 'mail'], Api::key())->assertForbidden();
        $this->deleteJson(Api::url($this->ws, "labels/{$secret}"))->assertForbidden();
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$shared]])->assertNotFound();
        expect($this->getJson(Api::url($this->ws, 'labels'))->assertOk()->json('data'))->toBe([]);

        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'commenter');
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$shared]])->assertForbidden(); // a commenter
        $this->actingAs(Api::user($this->t['owner']));
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$shared]])->assertOk();
        $this->actingAs(Api::user($this->t['guest']));
        expect(collect($this->getJson(Api::url($this->ws, 'labels'))->json('data'))->pluck('name')->all())->toBe(['Shared']);
    });
});

describe('custom fields — M3.4', function () {
    it('stores each of the seven types in its own typed column and gives it back as it was set', function () {
        $select = field($this, 'Type', 'select', [['name' => 'Content', 'color' => 'mail'], ['name' => 'Page', 'color' => 'studio']]);
        $multi = field($this, 'Channels', 'multi_select', [['name' => 'Web'], ['name' => 'Print']]);
        $defs = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields'))->keyBy('id');
        $page = $defs[$select]['options'][1]['id'];
        $channels = array_column($defs[$multi]['options'], 'id');
        $cases = [
            [field($this, 'Notes', 'text'), 'Draft v2', 'value_text', 'Draft v2'],
            [field($this, 'Estimate', 'number'), 2.5, 'value_number', '2.500000'],
            [field($this, 'Go-live', 'date'), '2026-12-19', 'value_date', '2026-12-19'],
            [field($this, 'Reviewer', 'person'), $this->t['member'], 'value_sub', $this->t['member']],
            [field($this, 'Approved', 'checkbox'), true, 'value_bool', true],
            [$select, $page, 'option_id', $page],
        ];
        foreach ($cases as [$id, $value, $column, $stored]) {
            setField($this, $id, $value)->assertOk()->assertJsonPath('data.value', $value);
            expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('task_field_values')->where('field_id', $id)->value($column)))->toEqual($stored);
        }
        setField($this, $multi, $channels)->assertOk();
        $values = $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->json('data.values');
        expect($values[$multi])->toEqualCanonicalizing($channels)->and($values[$select])->toBe($page)->and($values[$cases[1][0]])->toEqual(2.5);

        setField($this, $cases[0][0], null)->assertOk()->assertJsonPath('data.value', null);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('task_field_values')->where('field_id', $cases[0][0])->count()))->toBe(0);
    });

    it('refuses a value that does not fit the type, an option of another field, a non-member', function () {
        $number = field($this, 'Estimate', 'number');
        $date = field($this, 'Go-live', 'date');
        $select = field($this, 'Type', 'select', [['name' => 'A']]);
        $person = field($this, 'Reviewer', 'person');
        setField($this, $number, 'many')->assertUnprocessable()->assertJsonPath('errors.value.0', 'errors.field_value');
        setField($this, $date, '2026-02-30')->assertUnprocessable();
        setField($this, $select, '01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertUnprocessable();
        setField($this, $person, 'sub-stranger')->assertUnprocessable();
    });

    it('allows at most 20 fields per project, only project admins define them, editors fill them in', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'commenter');
        $notes = field($this, 'Notes', 'text');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'X', 'type' => 'text'], Api::key())->assertForbidden();
        setField($this, $notes, 'by an editor')->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        setField($this, $notes, 'by a commenter')->assertForbidden();

        $this->actingAs(Api::user($this->t['owner']));
        for ($i = 2; $i <= 20; $i++) {
            field($this, "F{$i}", 'text');
        }
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'F21', 'type' => 'text'], Api::key())->assertUnprocessable()->assertJsonPath('code', 'custom_fields_limit');
    });

    it('copies a definition to another project without its values; deleting a field is undoable', function () {
        $type = field($this, 'Type', 'select', [['name' => 'Content'], ['name' => 'Page']]);
        $option = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields.0.options.0.id');
        setField($this, $type, $option)->assertOk();
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->json('data');
        $this->postJson(Api::url($this->ws, "fields/{$type}/copy"), ['project_id' => $other['id']], Api::key())->assertCreated();
        $copy = $this->getJson(Api::url($this->ws, "projects/{$other['id']}/extras"))->json('data');
        expect($copy['fields'][0])->toMatchArray(['name' => 'Type', 'type' => 'select'])
            ->and(array_column($copy['fields'][0]['options'], 'name'))->toBe(['Content', 'Page'])
            ->and($copy['values'])->toBe([]);

        $undo = $this->deleteJson(Api::url($this->ws, "fields/{$type}"))->assertOk()->json('undo_token');
        expect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields'))->toBe([]);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->json('data.values'))->toBe([$type => $option]);
    });

    it('edits options in place: renaming keeps values, removing one clears them', function () {
        $type = field($this, 'Type', 'select', [['name' => 'Content'], ['name' => 'Page']]);
        $options = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields.0.options');
        setField($this, $type, $options[0]['id'])->assertOk();
        $this->patchJson(Api::url($this->ws, "fields/{$type}"), ['options' => [['id' => $options[0]['id'], 'name' => 'Copy'], ['name' => 'Tech']]])->assertOk();
        $after = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data');
        expect(array_column($after['fields'][0]['options'], 'name'))->toBe(['Copy', 'Tech'])
            ->and($after['values'][$this->task['id']][$type])->toBe($options[0]['id']);
        $this->patchJson(Api::url($this->ws, "fields/{$type}"), ['options' => [['name' => 'Only']]])->assertOk();
        expect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.values'))->toBe([]);
    });

    it('is read-only where the plan has no custom fields: nothing is deleted, nothing can be written', function () {
        $notes = field($this, 'Notes', 'text');
        setField($this, $notes, 'kept')->assertOk();
        config(['venttask.default_entitlements' => [...config('venttask.default_entitlements'), 'custom_fields.enabled' => false]]);

        setField($this, $notes, 'changed')->assertStatus(402)->assertJsonPath('code', 'custom_fields_not_in_plan');
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'X', 'type' => 'text'], Api::key())->assertStatus(402);
        $extras = $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->assertOk()->json('data');
        expect($extras['values'][$notes])->toBe('kept')->and($extras['editable'])->toBeFalse();
    });

    it('answers 404 for the fields and values of a project one cannot see', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'S', 'project_id' => $private['id']], Api::key())->json('data');
        $field = $this->postJson(Api::url($this->ws, "projects/{$private['id']}/fields"), ['name' => 'Budget', 'type' => 'number'], Api::key())->assertCreated()->json('data.id');
        app(DrainOutbox::class)->handle(100);

        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, "projects/{$private['id']}/extras"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "tasks/{$task['id']}/extras"))->assertNotFound();
        $this->patchJson(Api::url($this->ws, "fields/{$field}"), ['name' => 'X'])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "fields/{$field}"))->assertNotFound();
        $this->postJson(Api::url($this->ws, "fields/{$field}/copy"), ['project_id' => $this->project['id']], Api::key())->assertNotFound();
        setField($this, $field, 5, $task['id'])->assertNotFound();
        setField($this, $field, 5)->assertNotFound(); // a visible task, but the field is not its project's
    });
});

describe('visibility — M3 review', function () {
    beforeEach(function () {
        // The task also sits in a private project of the owner's, with a field of its own.
        $this->hidden = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Board only', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
        $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/projects"), ['project_id' => $this->hidden['id']], Api::key())->assertSuccessful();
        $this->secret = $this->postJson(Api::url($this->ws, "projects/{$this->hidden['id']}/fields"), ['name' => 'Budget', 'type' => 'number'], Api::key())->assertCreated()->json('data.id');
        setField($this, $this->secret, 1200)->assertOk();
    });

    it('answers 404 for a hidden project\'s field — setting its value, or editing it with a bad body', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk(); // the task itself is theirs to see
        setField($this, $this->secret, 5)->assertNotFound();
        $this->patchJson(Api::url($this->ws, "fields/{$this->secret}"), ['name' => ''])->assertNotFound();
        $this->postJson(Api::url($this->ws, "fields/{$this->secret}/copy"), [], Api::key())->assertNotFound();
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/extras"))->assertOk()->json('data.values'))->not->toHaveKey($this->secret);
    });

    it('does not show in a project the values of a task that has left it', function () {
        $extras = fn () => $this->getJson(Api::url($this->ws, "projects/{$this->hidden['id']}/extras"))->assertOk()->json('data.values');
        expect($extras())->toHaveKey($this->task['id']);
        $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/projects/{$this->hidden['id']}"))->assertSuccessful();
        expect($extras())->not->toHaveKey($this->task['id']);
    });
});
