<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.6 (owner decision 2026-12-02, H76 (3)): GET /api/v1/w/{slug}/tasks — the workspace's tasks the
 * caller may see (rules 1–2: a private project's tasks and others' private tasks never appear),
 * filtered by assignee ("me" or a sub, over all assignees — ADR-0027), project, section, completed,
 * due before / after, updated since and labels; cursor-paginated. Session and API key alike.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-02 10:00:00 UTC'));
    $this->t = Api::team('Alpha');
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
    $this->section = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/sections"), ['name' => 'Doing'], Api::key())->assertCreated()->json('data.id');
    $this->other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Ops'], Api::key())->assertCreated()->json('data');
});

function listTask(object $test, array $body): string
{
    return (string) $test->postJson(Api::url($test->ws, 'tasks'), $body, Api::key())->assertCreated()->json('data.id');
}

/** @return list<string> */
function listIds(object $test, string $query = '', array $headers = []): array
{
    return collect($test->getJson(Api::url($test->ws, 'tasks'.($query === '' ? '' : '?'.$query)), $headers)->assertOk()->json('data'))->pluck('id')->all();
}

it('lists only the tasks the caller may see — never a private project\'s or someone else\'s private task', function () {
    $mine = listTask($this, ['title' => 'Open', 'project_id' => $this->project['id']]);
    $this->actingAs(Api::user($this->t['member2']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data.id');
    $hidden = listTask($this, ['title' => 'Hidden', 'project_id' => $secret]);
    $private = listTask($this, ['title' => 'My private one']);

    $this->actingAs(Api::user($this->t['member']));
    $ids = listIds($this);
    expect($ids)->toContain($mine)->not->toContain($hidden)->not->toContain($private);

    $this->actingAs(Api::user($this->t['member2']));
    expect(listIds($this))->toContain($mine, $hidden, $private);
    // The guest sees nothing they were not given.
    $this->actingAs(Api::user($this->t['guest']));
    expect(listIds($this))->toBe([]);
});

it('filters by assignee over all assignees, "me" included', function () {
    $both = listTask($this, ['title' => 'Pair', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['admin']]);
    $this->putJson(Api::url($this->ws, "tasks/{$both}/assignees"), ['assignees' => [$this->t['admin'], $this->t['member']]], Api::ifMatch(1))->assertOk();
    $solo = listTask($this, ['title' => 'Solo', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['admin']]);
    listTask($this, ['title' => 'Nobody', 'project_id' => $this->project['id']]);

    expect(listIds($this, 'assignee='.$this->t['admin']))->toEqualCanonicalizing([$both, $solo])
        ->and(listIds($this, 'assignee='.$this->t['member']))->toBe([$both]);
    $this->actingAs(Api::user($this->t['member']));
    expect(listIds($this, 'assignee=me'))->toBe([$both]);
});

it('filters by project, section, completion, due dates, update time and labels', function () {
    $a = listTask($this, ['title' => 'A', 'project_id' => $this->project['id'], 'section_id' => $this->section, 'due_on' => '2026-12-05']);
    $b = listTask($this, ['title' => 'B', 'project_id' => $this->other['id'], 'due_on' => '2026-12-20']);
    $c = listTask($this, ['title' => 'C', 'project_id' => $this->project['id'], 'due_at' => '2026-12-10T15:00:00Z']);
    $this->patchJson(Api::url($this->ws, "tasks/{$c}"), ['completed' => true], Api::ifMatch(1))->assertOk();
    $label = $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'Copy', 'color' => 'mail'], Api::key())->assertCreated()->json('data.id');
    $this->putJson(Api::url($this->ws, "tasks/{$b}/labels"), ['label_ids' => [$label]])->assertSuccessful();

    expect(listIds($this, 'project='.$this->project['id']))->toEqualCanonicalizing([$a, $c])
        ->and(listIds($this, 'section='.$this->section))->toBe([$a])
        ->and(listIds($this, 'completed=true'))->toBe([$c])
        ->and(listIds($this, 'completed=false'))->toEqualCanonicalizing([$a, $b])
        ->and(listIds($this, 'due_before=2026-12-10'))->toEqualCanonicalizing([$a, $c])
        ->and(listIds($this, 'due_after=2026-12-06'))->toEqualCanonicalizing([$b, $c])
        ->and(listIds($this, 'labels[]='.$label))->toBe([$b]);

    // Past any database-clock write of the fixtures above (the label write uses the database's own
    // clock, which no travel moves): measured from that clock, not from a fixed date.
    $database = CarbonImmutable::parse((string) DB::selectOne('select now() as t')->t)->utc();
    $this->travelTo($database->addDays(2));
    $this->patchJson(Api::url($this->ws, "tasks/{$a}"), ['title' => 'A2'], Api::ifMatch(1))->assertOk();
    expect(listIds($this, 'updated_since='.urlencode($database->addDay()->format('Y-m-d\TH:i:s\Z'))))->toBe([$a]);
});

it('pages with a cursor and refuses bad filters with 422', function () {
    $made = [];
    foreach (range(1, 5) as $i) {
        $made[] = listTask($this, ['title' => "T{$i}", 'project_id' => $this->project['id']]);
    }
    $first = $this->getJson(Api::url($this->ws, 'tasks?limit=2'))->assertOk();
    expect($first->json('data'))->toHaveCount(2)->and($first->json('next_cursor'))->toBeString();
    $seen = collect($first->json('data'))->pluck('id')->all();
    $cursor = $first->json('next_cursor');
    while ($cursor !== null) {
        $page = $this->getJson(Api::url($this->ws, 'tasks?limit=2&cursor='.urlencode($cursor)))->assertOk();
        $seen = [...$seen, ...collect($page->json('data'))->pluck('id')->all()];
        $cursor = $page->json('next_cursor');
    }
    expect($seen)->toBe($made);

    $this->getJson(Api::url($this->ws, 'tasks?limit=500'))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    $this->getJson(Api::url($this->ws, 'tasks?due_before=tomorrow'))->assertStatus(422);
    $this->getJson(Api::url($this->ws, 'tasks?project=nope'))->assertStatus(422);
    // A project of another workspace or an invisible one simply matches nothing.
    expect(listIds($this, 'project=01JAAAAAAAAAAAAAAAAAAAAAAA'))->toBe([]);
    // Only ISO date-times for updated_since; a cursor that is not ours is the request's fault (422, not 500).
    $this->getJson(Api::url($this->ws, 'tasks?updated_since=tomorrow'))->assertStatus(422);
    $this->getJson(Api::url($this->ws, 'tasks?cursor='.urlencode(base64_encode('{"x":1}'))))->assertStatus(422)->assertJsonValidationErrors('cursor');
});

it('never tells that a private project or its section exists — a visible task that also sits in it is not found through it (rule 2)', function () {
    // member2's private project; the task is in the open project too, so the member sees the task.
    $this->actingAs(Api::user($this->t['member2']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data.id');
    $secretSection = $this->postJson(Api::url($this->ws, "projects/{$secret}/sections"), ['name' => 'Hidden column'], Api::key())->assertCreated()->json('data.id');
    $both = listTask($this, ['title' => 'Shared', 'project_id' => $this->project['id']]);
    $this->postJson(Api::url($this->ws, "tasks/{$both}/projects"), ['project_id' => $secret, 'section_id' => $secretSection], Api::key())->assertSuccessful();
    expect(listIds($this, 'project='.$secret))->toBe([$both])
        ->and(listIds($this, 'section='.$secretSection))->toBe([$both]);

    $this->actingAs(Api::user($this->t['member']));
    $row = collect($this->getJson(Api::url($this->ws, 'tasks'))->json('data'))->firstWhere('id', $both);
    expect($row['project_ids'])->toBe([$this->project['id']])
        ->and(listIds($this, 'project='.$secret))->toBe([])
        ->and(listIds($this, 'section='.$secretSection))->toBe([]);
});

it('answers an API key with the same list (the usage example of the reveal dialog)', function () {
    $task = listTask($this, ['title' => 'Via key', 'project_id' => $this->project['id']]);
    $token = $this->postJson(Api::url($this->ws, 'api-tokens'), ['name' => 'Script', 'scope' => 'read'], Api::key())->assertCreated()->json('token');
    app('auth')->forgetGuards();

    $res = $this->getJson(Api::url($this->ws, 'tasks'), ['Authorization' => 'Bearer '.$token])->assertOk();
    $row = collect($res->json('data'))->firstWhere('id', $task);
    expect($row)->toMatchArray(['title' => 'Via key', 'project_ids' => [$this->project['id']], 'completed' => false, 'version' => 1]);
});
