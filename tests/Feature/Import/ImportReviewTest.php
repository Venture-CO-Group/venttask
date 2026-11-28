<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Import\Application\Actions\ImportRetention;
use App\Modules\Import\Application\Actions\RunImport;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M4 phase review: what the reviewers found, each pinned by a test.
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
});

/** A run of these files (name => bytes) with these options, started; returns the run's id. */
function reviewRun(object $test, array $files, array $options = [], array $people = []): string
{
    $run = $test->postJson(Api::url($test->ws, 'imports'), [], Api::key())->json('data.id');
    foreach ($files as $name => $bytes) {
        $file = $test->postJson(Api::url($test->ws, "imports/{$run}/files"), ['name' => $name, 'bytes' => strlen($bytes)], Api::key())->json('data.id');
        $test->storage->arrive(Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);
        $test->postJson(Api::url($test->ws, "imports/{$run}/files/{$file}/uploaded"))->assertOk();
    }
    $test->putJson(Api::url($test->ws, "imports/{$run}/mapping"), ['people' => $people, 'fields' => []])->assertOk();
    $test->putJson(Api::url($test->ws, "imports/{$run}/options"), [...['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []], ...$options])->assertOk();
    $test->postJson(Api::url($test->ws, "imports/{$run}/start"))->assertStatus(202);

    return $run;
}

function runState(object $test, string $run): array
{
    return $test->getJson(Api::url($test->ws, "imports/{$run}"))->json('data');
}

function richJson(?callable $change = null): string
{
    $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/import/asana-rich.json')), true);

    return (string) json_encode($change === null ? $json : $change($json));
}

function inRun(object $test, Closure $read): mixed
{
    return Api::inScope($test->ws, $test->t['owner'], $read);
}

it('keeps the importer admin of a private project they are the assignee in, and updates it next time', function () {
    $mine = fn (array $j) => [...$j, 'data' => array_map(fn ($t) => [...$t, 'assignee' => ['gid' => 'u1', 'name' => 'Owner', 'email' => $this->t['owner'].'@example.test']], $j['data'])];
    $first = runState($this, reviewRun($this, ['rich.json' => richJson($mine)], ['visibility' => 'private'], ['asana:u1' => ['action' => 'member', 'sub' => $this->t['owner']]]))['report']['files'][0];
    $role = inRun($this, fn () => DB::table('project_members')->where('project_id', $first['project_id'])->where('sub', $this->t['owner'])->value('role'));
    expect($role)->toBe('admin');
    $again = runState($this, reviewRun($this, ['rich.json' => richJson($mine)], ['visibility' => 'private'], ['asana:u1' => ['action' => 'member', 'sub' => $this->t['owner']]]))['report']['files'][0];
    expect([$again['project_id'], $again['project_new'], $again['created']])->toBe([$first['project_id'], false, 0]);
});

it('undoes the comments a later run added to tasks it only updated — and the next run adds them once', function () {
    reviewRun($this, ['rich.json' => richJson()]);
    $withComment = fn (array $j) => [...$j, 'data' => array_map(fn ($t) => $t['gid'] === 't1' ? [...$t, '__comments' => [['gid' => 'c1', 'text' => 'From Asana', 'created_at' => '2026-03-01T10:00:00.000Z', 'created_by' => ['gid' => 'u9', 'name' => 'Kata']]]] : $t, $j['data'])];
    $delta = reviewRun($this, ['rich.json' => richJson($withComment)]);
    $task = inRun($this, fn () => trim((string) DB::table('external_refs')->where('external_id', 't1')->value('entity_id')));
    $live = fn () => inRun($this, fn () => DB::table('comments')->where('task_id', $task)->whereNull('deleted_at')->count());
    expect($live())->toBe(1);
    $this->postJson(Api::url($this->ws, "imports/{$delta}/undo"))->assertOk();
    expect($live())->toBe(0);
    reviewRun($this, ['rich.json' => richJson($withComment)]);
    reviewRun($this, ['rich.json' => richJson($withComment)]);
    expect($live())->toBe(1);
});

it('imports again a task someone deleted since, instead of failing the run', function () {
    reviewRun($this, ['rich.json' => richJson()]);
    $task = inRun($this, fn () => trim((string) DB::table('external_refs')->where('external_id', 't4')->value('entity_id')));
    $this->deleteJson(Api::url($this->ws, "tasks/{$task}"))->assertOk();
    $again = runState($this, reviewRun($this, ['rich.json' => richJson()]));
    expect($again['status'])->toBe('done')->and($again['report']['files'][0]['created'])->toBe(1);
});

it('is idempotent with original dates off: a second run changes nothing', function () {
    reviewRun($this, ['rich.json' => richJson()], ['keep_dates' => false]);
    $again = runState($this, reviewRun($this, ['rich.json' => richJson()], ['keep_dates' => false]))['report']['files'][0];
    expect([$again['created'], $again['updated'], $again['unchanged']])->toBe([0, 0, 4]);
});

it('links a task that two files share, and the undo takes it out of the second project', function () {
    $second = fn (array $j) => [...$j, 'data' => [[...$j['data'][0], 'projects' => [['gid' => 'p9', 'name' => 'Other']], 'memberships' => [['project' => ['gid' => 'p9', 'name' => 'Other'], 'section' => ['name' => 'Inbox']]], 'subtasks' => []]]];
    $run = reviewRun($this, ['a.json' => richJson(), 'b.json' => richJson($second)]);
    $files = runState($this, $run)['report']['files'];
    expect([$files[0]['created'], $files[1]['linked']])->toBe([4, 1]);
    $task = inRun($this, fn () => trim((string) DB::table('external_refs')->where('external_id', 't1')->value('entity_id')));
    expect(inRun($this, fn () => DB::table('project_tasks')->where('task_id', $task)->count()))->toBe(2);
    // An earlier run's task, linked by a later run: the later undo unlinks it and leaves the task.
    $later = reviewRun($this, ['c.json' => richJson(fn (array $j) => [...$second($j), 'data' => [[...$second($j)['data'][0], 'projects' => [['gid' => 'p8', 'name' => 'Third']], 'memberships' => [['project' => ['gid' => 'p8', 'name' => 'Third'], 'section' => null]]]]])]);
    expect(inRun($this, fn () => DB::table('project_tasks')->where('task_id', $task)->count()))->toBe(2); // updated in place, its own project kept
    $this->postJson(Api::url($this->ws, "imports/{$later}/undo"))->assertOk();
    $this->getJson(Api::url($this->ws, "tasks/{$task}"))->assertOk();
});

it('stops between chunks when cancelled mid-run', function () {
    $many = fn (array $j) => [...$j, 'data' => array_map(fn (int $i) => [...$j['data'][1], 'gid' => "m{$i}", 'name' => "Task {$i}", 'parent' => null, 'projects' => [['gid' => 'p1', 'name' => 'Launch']], 'memberships' => [['project' => ['gid' => 'p1', 'name' => 'Launch'], 'section' => ['name' => 'To do']]]], range(1, 600))];
    $run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
    $bytes = richJson($many);
    $file = $this->postJson(Api::url($this->ws, "imports/{$run}/files"), ['name' => 'many.json', 'bytes' => strlen($bytes)], Api::key())->json('data.id');
    $this->storage->arrive(inRun($this, fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);
    $this->postJson(Api::url($this->ws, "imports/{$run}/files/{$file}/uploaded"))->assertOk();
    $this->putJson(Api::url($this->ws, "imports/{$run}/mapping"), ['people' => [], 'fields' => []])->assertOk();
    $this->putJson(Api::url($this->ws, "imports/{$run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();
    inRun($this, fn () => DB::table('import_runs')->where('id', $run)->update(['status' => 'running', 'cancel_requested_at' => now()]));
    app(RunImport::class)->handle($this->ws['id'], $run);
    $result = runState($this, $run);
    expect($result['status'])->toBe('cancelled')->and($result['report']['files'][0]['created'])->toBe(0);
});

it('opens no private project to someone who joined through the invite link (M5.6 security B1)', function () {
    $run = reviewRun($this, ['sub.csv' => (string) file_get_contents(base_path('tests/Fixtures/import/asana-subtasks.csv'))], ['visibility' => 'private'], ['anna@example.test' => ['action' => 'invite']]);
    $project = runState($this, $run)['report']['files'][0]['project_id'];
    $task = inRun($this, fn () => trim((string) DB::table('external_refs')->where('external_id', '1')->where('source', 'asana')->value('entity_id')));
    DB::table('user_profiles')->where('sub', $this->t['member2'])->update(['email' => 'anna@example.test']);

    event(new MemberJoined($this->ws['id'], $this->t['member2'], via: 'link'));

    expect(inRun($this, fn () => DB::table('tasks')->where('id', $task)->value('assignee_sub')))->toBeNull()
        ->and(inRun($this, fn () => DB::table('project_members')->where('project_id', $project)->where('sub', $this->t['member2'])->exists()))->toBeFalse()
        // The invitation is still the way in: it hands the task over when accepted.
        ->and(inRun($this, fn () => DB::table('import_pending_assignees')->where('email', 'anna@example.test')->exists()))->toBeTrue();
});

it('gives a joining member their task and opens its private project; a guest gets nothing', function () {
    $run = reviewRun($this, ['sub.csv' => (string) file_get_contents(base_path('tests/Fixtures/import/asana-subtasks.csv'))], ['visibility' => 'private'], ['anna@example.test' => ['action' => 'invite']]);
    $project = runState($this, $run)['report']['files'][0]['project_id'];
    $task = inRun($this, fn () => trim((string) DB::table('external_refs')->where('external_id', '1')->where('source', 'asana')->value('entity_id')));
    DB::table('user_profiles')->where('sub', $this->t['guest'])->update(['email' => 'anna@example.test']);
    event(new MemberJoined($this->ws['id'], $this->t['guest']));
    expect(inRun($this, fn () => DB::table('tasks')->where('id', $task)->value('assignee_sub')))->toBeNull();

    DB::table('user_profiles')->where('sub', $this->t['guest'])->update(['email' => 'guest-again@example.test']);
    DB::table('user_profiles')->where('sub', $this->t['member2'])->update(['email' => 'anna@example.test']);
    event(new MemberJoined($this->ws['id'], $this->t['member2']));
    expect(inRun($this, fn () => DB::table('tasks')->where('id', $task)->value('assignee_sub')))->toBe($this->t['member2'])
        ->and(inRun($this, fn () => DB::table('project_members')->where('project_id', $project)->where('sub', $this->t['member2'])->value('role')))->toBe('editor');
});

it('forgets the uploaded sources when the undo window closes, logs after 90 days, idle drafts after 30', function () {
    $run = reviewRun($this, ['rich.json' => richJson()]);
    $source = inRun($this, fn () => DB::table('import_sources')->where('run_id', $run)->first());
    $idle = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
    $this->travel(8)->days();
    expect(inRun($this, fn () => app(ImportRetention::class)->prune(DB::connection())))->toMatchArray(['sources' => 1])
        ->and($this->storage->exists((string) $source->file_key))->toBeFalse()
        ->and(inRun($this, fn () => DB::table('import_sources')->where('id', $source->id)->value('detection')))->toBeNull();
    $this->travel(30)->days();
    expect(inRun($this, fn () => app(ImportRetention::class)->prune(DB::connection()))['drafts'])->toBe(1);
    $this->getJson(Api::url($this->ws, "imports/{$idle}"))->assertNotFound();
    $this->travel(60)->days();
    expect(inRun($this, fn () => app(ImportRetention::class)->prune(DB::connection()))['logs'])->toBe(1);
});
