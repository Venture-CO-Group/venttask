<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.3 part A — N1 swimlanes and N2 card appearance (spec 23.3; Figma 140:20912, 139:19947):
 * a person's lanes and card switches in the view preferences (their own 2 KB column), a swimlane
 * drag's label / field write with If-Match.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Lanes', 'template' => 'kanban'], Api::key())->json('data');
    $this->url = Api::url($this->ws, "projects/{$this->project['id']}/view-preferences");
});

const BL_ID = '01JAAAAAAAAAAAAAAAAAAAAAAA';

describe('view preferences — lanes and card', function () {
    it('keeps lanes and card beside the other preferences and reads them back as one document', function () {
        $prefs = ['group' => 'assignee', 'lanes' => ['by' => 'field', 'field' => BL_ID, 'collapsed' => ['none']], 'card' => ['cover' => false, 'files' => false, 'fields' => [BL_ID]]];
        $this->putJson($this->url, $prefs)->assertOk();
        expect($this->getJson($this->url)->assertOk()->json('data'))->toEqual($prefs);

        // card: null goes back to the project's default.
        $this->putJson($this->url, ['lanes' => ['by' => 'assignee'], 'card' => null])->assertOk();
        expect($this->getJson($this->url)->json('data'))->toEqual(['lanes' => ['by' => 'assignee']]);
    });

    it('still reads a card switch saved before M6.3 (inside preferences)', function () {
        $this->putJson($this->url, ['group' => 'section'])->assertOk();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('view_preferences')->where('project_id', $this->project['id'])->update(['preferences' => json_encode(['card' => ['cover' => false]]), 'board' => null]));
        $this->getJson($this->url)->assertJsonPath('data.card.cover', false);
    });

    it('stores the largest valid document in both columns (422 above, never 500)', function () {
        $max = [
            'filter' => [
                'mine' => true, 'week' => true, 'overdue' => true, 'status' => 'open', 'assignees' => array_fill(0, 20, str_repeat('s', 64)),
                'labels' => array_fill(0, 10, BL_ID),
                'fields' => array_combine(array_map(fn (int $i): string => '01JAAAAAAAAAAAAAAAAAAAAAA'.$i, range(0, 4)), array_fill(0, 5, str_repeat('v', 64))),
            ],
            'sort' => ['field' => 'field:'.BL_ID, 'dir' => 'desc'], 'group' => 'assignee', 'board_scroll' => 100000,
            'collapsed' => array_fill(0, 50, BL_ID),
            'lanes' => ['by' => 'field', 'field' => BL_ID, 'collapsed' => array_map(fn (int $i): string => str_pad((string) $i, 64, 's'), range(0, 19))],
            'card' => ['cover' => true, 'assignee' => true, 'due' => true, 'priority' => true, 'labels' => true, 'subtasks' => true, 'files' => true, 'fields' => array_map(fn (int $i): string => '01JAAAAAAAAAAAAAAAAAAAAAA'.$i, range(0, 3))],
        ];
        $this->putJson($this->url, $max)->assertOk();
        $this->putJson($this->url, [...$max, 'lanes' => ['by' => 'assignee', 'collapsed' => array_fill(0, 21, 'x')]])->assertStatus(422);
        $this->putJson($this->url, [...$max, 'card' => ['fields' => array_map(fn (int $i): string => '01JAAAAAAAAAAAAAAAAAAAAAA'.$i, range(0, 4))]])->assertStatus(422);
        $this->putJson($this->url, ['lanes' => ['by' => 'field']])->assertStatus(422);
        $this->putJson($this->url, ['lanes' => ['by' => 'status']])->assertStatus(422);
        $this->putJson($this->url, ['card' => ['sparkles' => true]])->assertStatus(422);
    });
});

describe('a swimlane drag — label and field writes with If-Match', function () {
    beforeEach(function () {
        $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Card', 'project_id' => $this->project['id']], Api::key())->json('data');
        $this->label = $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'Copy', 'color' => 'mail'], Api::key())->json('data');
        $id = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'Type', 'type' => 'select', 'options' => [['name' => 'Bug'], ['name' => 'Feature']]], Api::key())->json('data.id');
        $this->field = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields'))->firstWhere('id', $id);
    });

    it('sets the label and the field when the version matches; each write bumps the task\'s version (rule 7)', function () {
        $v = $this->task['version'];
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$this->label['id']]], Api::ifMatch($v))
            ->assertOk()->assertJsonPath('data.0.id', $this->label['id'])->assertJsonPath('meta.version', $v + 1)->assertHeader('ETag', '"'.($v + 1).'"');
        // The same set again changes nothing: the version stays.
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$this->label['id']]], Api::ifMatch($v + 1))->assertOk()->assertJsonPath('meta.version', $v + 1);
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/fields/{$this->field['id']}"), ['value' => $this->field['options'][0]['id']], Api::ifMatch($v + 1))
            ->assertOk()->assertJsonPath('data.value', $this->field['options'][0]['id'])->assertJsonPath('data.version', $v + 2);
        // The old version is stale now — for the task PATCH too.
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['title' => 'Late'], Api::ifMatch($v + 1))->assertStatus(409);
        $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertJsonPath('data.version', $v + 2);
    });

    it('answers 409 with the current task when someone changed it meanwhile', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['title' => 'Renamed'], Api::ifMatch($this->task['version']))->assertOk();
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$this->label['id']]], Api::ifMatch($this->task['version']))
            ->assertStatus(409)->assertJsonPath('current.title', 'Renamed');
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/fields/{$this->field['id']}"), ['value' => $this->field['options'][1]['id']], Api::ifMatch($this->task['version']))->assertStatus(409);
        // Without the header the write stays as it was for /v1 callers (M3.4 contract) — the version still goes up.
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => [$this->label['id']]])->assertOk()->assertJsonPath('meta.version', $this->task['version'] + 2);
        // A malformed If-Match is refused, never ignored.
        $this->putJson(Api::url($this->ws, "tasks/{$this->task['id']}/labels"), ['label_ids' => []], ['If-Match' => 'nope'])->assertStatus(428);
    });
});
