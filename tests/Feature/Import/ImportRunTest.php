<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M4.2 (spec 11.2 steps 3–6, 11.4; rule 8): the run — idempotent through external_refs, no
 * notification, one "imported" activity per task, a report whose counts match the source, and an
 * undo that removes what the run created.
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
});

/** A draft with these files, recognised. */
function runWith(object $test, string ...$paths): string
{
    $run = $test->postJson(Api::url($test->ws, 'imports'), [], Api::key())->assertCreated()->json('data.id');
    foreach ($paths as $path) {
        $bytes = (string) file_get_contents(base_path($path));
        $file = $test->postJson(Api::url($test->ws, "imports/{$run}/files"), ['name' => basename($path), 'bytes' => strlen($bytes)], Api::key())->assertCreated()->json('data.id');
        $test->storage->arrive(Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);
        $test->postJson(Api::url($test->ws, "imports/{$run}/files/{$file}/uploaded"))->assertOk();
    }

    return $run;
}

function options(array $overrides = []): array
{
    return [...['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []], ...$overrides];
}

function startRun(object $test, string $run, array $people = [], array $fields = [], array $options = []): array
{
    $test->putJson(Api::url($test->ws, "imports/{$run}/mapping"), ['people' => $people, 'fields' => $fields])->assertOk();
    $test->putJson(Api::url($test->ws, "imports/{$run}/options"), options($options))->assertOk();
    $test->postJson(Api::url($test->ws, "imports/{$run}/start"))->assertStatus(202);

    return $test->getJson(Api::url($test->ws, "imports/{$run}"))->assertOk()->json('data');
}

function inWs(object $test, Closure $read): mixed
{
    return Api::inScope($test->ws, $test->t['owner'], $read);
}

describe('the run — M4.2', function () {
    it('imports the real export: every task, section and state; the counts match the source; nobody is notified', function () {
        $notificationsBefore = inWs($this, fn () => DB::table('notifications')->count());
        $result = startRun($this, runWith($this, 'docs/fixtures/asana/szabadsag-2026.json'));

        expect($result['status'])->toBe('done');
        $file = $result['report']['files'][0];
        expect([$file['source'], $file['created'], $file['updated'], $file['project_new']])->toBe([82, 82, 0, true]);
        $project = $file['project_id'];
        $tasks = inWs($this, fn () => DB::table('project_tasks')->join('tasks', 'tasks.id', '=', 'project_tasks.task_id')->where('project_id', $project)->whereNull('tasks.deleted_at')->get(['tasks.id', 'tasks.completed_at', 'tasks.due_on']));
        expect($tasks)->toHaveCount(82)
            ->and($tasks->whereNotNull('completed_at'))->toHaveCount(60)
            ->and($tasks->whereNotNull('due_on'))->toHaveCount(57)
            ->and(inWs($this, fn () => DB::table('sections')->where('project_id', $project)->count()))->toBe(18)
            ->and(inWs($this, fn () => DB::table('activities')->whereIn('task_id', $tasks->pluck('id'))->pluck('kind')->unique()->values()->all()))->toBe(['imported'])
            ->and(inWs($this, fn () => DB::table('activities')->whereIn('task_id', $tasks->pluck('id'))->count()))->toBe(82)
            ->and(inWs($this, fn () => DB::table('notifications')->count()))->toBe($notificationsBefore);
        $this->getJson(Api::url($this->ws, "imports/{$result['id']}/log"))->assertOk()->assertJsonStructure(['data' => ['url']]);
        // With the wizard closed, the end of the import is in the Inbox and opens its report.
        app(DrainOutbox::class)->handle(500);
        expect(collect($this->getJson('/api/v1/me/inbox')->json('items'))->firstWhere('kind', 'import_finished')['link'])->toBe("/w/{$this->ws['slug']}/import/{$result['id']}");
    });

    it('updates instead of duplicating when the same source comes again', function () {
        $first = startRun($this, runWith($this, 'docs/fixtures/asana/szabadsag-2026.json'))['report']['files'][0];
        $again = startRun($this, runWith($this, 'docs/fixtures/asana/szabadsag-2026.json'))['report']['files'][0];

        expect([$again['project_id'], $again['created'], $again['updated'], $again['unchanged'], $again['project_new']])->toBe([$first['project_id'], 0, 0, 82, false])
            ->and(inWs($this, fn () => DB::table('project_tasks')->where('project_id', $first['project_id'])->count()))->toBe(82);
    });

    it('keeps the tree, labels, typed fields, dependencies and milestones; people only as chosen', function () {
        $run = runWith($this, 'tests/Fixtures/import/asana-rich.json');
        $plan = $this->getJson(Api::url($this->ws, "imports/{$run}/plan"))->assertOk()->json('data');
        expect(collect($plan['people'])->pluck('key')->all())->toEqualCanonicalizing(['asana:u1', 'asana:u2']);
        $result = startRun($this, $run, people: ['asana:u2' => ['action' => 'member', 'sub' => $this->t['member']], 'asana:u1' => ['action' => 'none']]);
        $file = $result['report']['files'][0];
        expect([$file['created'], $file['subtasks']])->toBe([4, 2]);

        $ids = inWs($this, fn () => DB::table('external_refs')->where('entity_type', 'task')->pluck('entity_id', 'external_id')->map(fn ($id) => trim((string) $id))->all());
        $task = fn (string $ext) => inWs($this, fn () => DB::table('tasks')->where('id', $ids[$ext])->first());
        expect(trim((string) $task('t2')->parent_id))->toBe($ids['t1'])->and(trim((string) $task('t3')->parent_id))->toBe($ids['t2'])
            ->and($task('t1')->assignee_sub)->toBeNull()                       // "none": nobody is guessed
            ->and($task('t2')->assignee_sub)->toBe($this->t['member'])
            ->and($task('t1')->due_at)->not->toBeNull()
            ->and($task('t1')->description_text)->toBe("Write it.\nTwice.");
        expect(inWs($this, fn () => DB::table('task_followers')->where('task_id', $ids['t1'])->pluck('sub')->all()))->toContain($this->t['member'])
            ->and(inWs($this, fn () => DB::table('task_dependencies')->where('task_id', $ids['t4'])->pluck('blocker_id')->map(fn ($b) => trim((string) $b))->all()))->toBe([$ids['t1']])
            // M6.2: a milestone is a milestone now, no longer a "Milestone" label.
            ->and(inWs($this, fn () => DB::table('task_labels')->where('task_id', $ids['t4'])->count()))->toBe(0)
            ->and($task('t4')->type)->toBe('milestone')
            ->and(inWs($this, fn () => DB::table('task_labels')->join('labels', 'labels.id', '=', 'task_labels.label_id')->where('task_id', $ids['t1'])->pluck('labels.name')->sort()->values()->all()))->toBe(['copy', 'urgent']);

        $fields = inWs($this, fn () => DB::table('custom_fields')->where('project_id', $file['project_id'])->pluck('type', 'name')->all());
        expect($fields)->toBe(['Priority' => 'select', 'Estimate' => 'number', 'Channels' => 'multi_select', 'Launch day' => 'date', 'Reviewer' => 'person', 'Brief' => 'text']);
        $extras = $this->getJson(Api::url($this->ws, "tasks/{$ids['t1']}/extras"))->assertOk()->json('data.values');
        expect(count(array_filter($extras, fn ($v) => $v !== null && $v !== [])))->toBe(6);
    });

    it('lets a task wait on one an earlier import brought', function () {
        startRun($this, runWith($this, 'tests/Fixtures/import/asana-rich.json'));
        $json = json_encode(['data' => [['gid' => 'later1', 'name' => 'Later', 'resource_type' => 'task', 'completed' => false, 'projects' => [['gid' => 'p-later', 'name' => 'Later']],
            'memberships' => [['project' => ['gid' => 'p-later', 'name' => 'Later'], 'section' => ['gid' => 's-later', 'name' => 'Doing']]], 'dependencies' => [['gid' => 't1']]]]]);
        $run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
        $file = $this->postJson(Api::url($this->ws, "imports/{$run}/files"), ['name' => 'later.json', 'bytes' => strlen((string) $json)], Api::key())->json('data.id');
        $this->storage->arrive(inWs($this, fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), (string) $json);
        $this->postJson(Api::url($this->ws, "imports/{$run}/files/{$file}/uploaded"))->assertOk();
        expect(startRun($this, $run)['status'])->toBe('done');
        $ids = inWs($this, fn () => DB::table('external_refs')->where('entity_type', 'task')->pluck('entity_id', 'external_id')->map(fn ($id) => trim((string) $id))->all());
        expect(inWs($this, fn () => DB::table('task_dependencies')->where('task_id', $ids['later1'])->pluck('blocker_id')->map(fn ($b) => trim((string) $b))->all()))->toBe([$ids['t1']]);
    });

    it('maps Asana milestones and approvals with their status; a re-run updates the status, nothing twice (M6.2)', function () {
        $file = startRun($this, runWith($this, 'tests/Fixtures/import/asana-types.json'))['report']['files'][0];
        $ids = inWs($this, fn () => DB::table('external_refs')->where('entity_type', 'task')->pluck('entity_id', 'external_id')->map(fn ($id) => trim((string) $id))->all());
        $row = fn (string $ext) => inWs($this, fn () => DB::table('tasks')->where('id', $ids[$ext])->first(['type', 'approval_status', 'completed_at']));
        expect([$file['created'], $row('m1')->type, $row('a1')->type, $row('a1')->approval_status, $row('a2')->approval_status, $row('d1')->type])
            ->toBe([4, 'milestone', 'approval', 'pending', 'approved', 'task'])
            ->and($row('a2')->completed_at)->not->toBeNull();

        $again = startRun($this, runWith($this, 'tests/Fixtures/import/asana-types-changed.json'))['report']['files'][0];
        expect([$again['created'], $again['updated'], $again['unchanged']])->toBe([0, 1, 3])
            ->and($row('a1')->approval_status)->toBe('changes_requested');

        // Milestones not kept: a plain task.
        $plain = startRun($this, runWith($this, 'tests/Fixtures/import/asana-types.json'), options: ['milestones' => false, 'targets' => []]);
        expect($row('m1')->type)->toBe('task');
    });

    it('maps Asana\'s estimated time and time tracking entries; a re-run logs nothing twice; the undo takes them away (M6.4)', function () {
        $member = $this->t['member'].'@example.test';
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['email' => $member]);
        $task = fn (string $gid, string $name, array $more) => [...['gid' => $gid, 'name' => $name, 'resource_type' => 'task', 'completed' => false, 'assignee' => null, 'followers' => [], 'tags' => [], 'notes' => '',
            'projects' => [['gid' => 'p7', 'name' => 'Timed']], 'memberships' => [['project' => ['gid' => 'p7', 'name' => 'Timed'], 'section' => ['gid' => 's7', 'name' => 'Doing']]], 'custom_fields' => [], 'subtasks' => [], 'dependencies' => []], ...$more];
        $estimate = fn (int $minutes) => ['gid' => 'cf-est', 'name' => 'Estimated time', 'resource_subtype' => 'number', 'type' => 'number', 'representation_type' => 'duration', 'number_value' => $minutes];
        $json = ['data' => [
            $task('h1', 'Hero copy', ['custom_fields' => [$estimate(360)], 'time_tracking_entries' => [
                ['gid' => 'te1', 'duration_minutes' => 100, 'entered_on' => '2026-11-25', 'created_by' => ['gid' => 'u1', 'name' => 'Member', 'email' => $member]],
                ['gid' => 'te2', 'duration_minutes' => 30, 'entered_on' => '2026-11-26', 'created_by' => ['gid' => 'u9', 'name' => 'Outsider', 'email' => 'outsider@agency.test']],
            ]]),
            $task('h2', 'Pricing', []),
        ]];
        $path = 'storage/framework/testing/asana-time-'.uniqid().'.json';
        @mkdir(base_path('storage/framework/testing'), 0775, true);
        file_put_contents(base_path($path), json_encode($json, JSON_THROW_ON_ERROR));
        try {
            $people = ['asana:u1' => ['action' => 'member', 'sub' => $this->t['member']]];
            $result = startRun($this, runWith($this, $path), people: $people);
            $id = fn (string $ext) => inWs($this, fn () => trim((string) DB::table('external_refs')->where('entity_type', 'task')->where('external_id', $ext)->value('entity_id')));
            $entries = fn () => inWs($this, fn () => DB::table('time_entries')->get(['sub', 'minutes', 'spent_on', 'source', 'task_id'])->all());
            expect(inWs($this, fn () => DB::table('tasks')->where('id', $id('h1'))->value('estimate_minutes')))->toBe(360)
                ->and(inWs($this, fn () => DB::table('tasks')->where('id', $id('h2'))->value('estimate_minutes')))->toBeNull()
                // The duration field is the estimate, not a custom field.
                ->and(inWs($this, fn () => DB::table('custom_fields')->where('name', 'Estimated time')->count()))->toBe(0)
                ->and($entries())->toHaveCount(1)
                ->and($entries()[0]->sub)->toBe($this->t['member'])->and((int) $entries()[0]->minutes)->toBe(100)
                ->and(substr((string) $entries()[0]->spent_on, 0, 10))->toBe('2026-11-25')->and($entries()[0]->source)->toBe('import');

            // A re-run logs nothing twice.
            startRun($this, runWith($this, $path), people: $people);
            expect($entries())->toHaveCount(1);

            $this->postJson(Api::url($this->ws, "imports/{$result['id']}/undo"))->assertOk();
            expect($entries())->toHaveCount(0);
        } finally {
            @unlink(base_path($path));
        }
    });

    it('turns the Asana CSV "Actual time" total into one time entry of the importer; a re-run logs nothing twice; the undo takes it away (M6.13, H55 (5))', function () {
        $csv = "Task ID,Created At,Completed At,Last Modified,Name,Section/Column,Assignee,Assignee Email,Start Date,Due Date,Tags,Notes,Projects,Parent task,Blocked By (Dependencies),Blocking (Dependencies),Estimated time,Actual time\n"
            ."11,2026-11-01,2026-11-20,2026-11-20,Done one,Doing,,,,,,,Timed,,,,120,90\n"
            ."12,2026-11-05,,2026-11-06,Open one,Doing,,,,,,,Timed,,,,,30\n"
            ."13,2026-11-05,,2026-11-06,No time,Doing,,,,,,,Timed,,,,,\n"
            ."14,2026-11-05,,2026-11-06,Zero time,Doing,,,,,,,Timed,,,,,0\n";
        $path = 'storage/framework/testing/asana-actual-'.uniqid().'.csv';
        @mkdir(base_path('storage/framework/testing'), 0775, true);
        file_put_contents(base_path($path), $csv);
        try {
            $notificationsBefore = inWs($this, fn () => DB::table('notifications')->count());
            $result = startRun($this, runWith($this, $path));
            $id = fn (string $ext) => inWs($this, fn () => trim((string) DB::table('external_refs')->where('entity_type', 'task')->where('external_id', $ext)->value('entity_id')));
            $entries = fn () => inWs($this, fn () => DB::table('time_entries')->orderBy('minutes')->get(['sub', 'minutes', 'spent_on', 'source', 'task_id', 'note'])->all());

            expect($result['status'])->toBe('done')
                ->and($entries())->toHaveCount(2)
                ->and(collect($entries())->pluck('sub')->unique()->all())->toBe([$this->t['owner']])
                ->and(collect($entries())->pluck('source')->unique()->all())->toBe(['import'])
                ->and(collect($entries())->pluck('note')->unique()->all())->toBe(['Actual time imported from Asana'])
                // Dated at the completion day, else the creation day.
                ->and([(int) $entries()[0]->minutes, substr((string) $entries()[0]->spent_on, 0, 10), trim((string) $entries()[0]->task_id)])->toBe([30, '2026-11-05', $id('12')])
                ->and([(int) $entries()[1]->minutes, substr((string) $entries()[1]->spent_on, 0, 10), trim((string) $entries()[1]->task_id)])->toBe([90, '2026-11-20', $id('11')])
                // The column is the time entry, not a custom field; the report says so.
                ->and(inWs($this, fn () => DB::table('custom_fields')->where('name', 'Actual time')->count()))->toBe(0)
                ->and([$result['report']['files'][0]['actual_time'], $result['report']['files'][0]['actual_minutes']])->toBe([2, 120])
                ->and(inWs($this, fn () => DB::table('external_refs')->where('entity_type', 'time_entry')->where('external_id', '11:actual_time')->exists()))->toBeTrue()
                ->and(inWs($this, fn () => DB::table('notifications')->count()))->toBe($notificationsBefore);

            // A re-run logs nothing twice (and reports nothing new).
            $again = startRun($this, runWith($this, $path));
            expect($entries())->toHaveCount(2)
                ->and($again['report']['files'][0]['actual_time'] ?? 0)->toBe(0);

            $this->postJson(Api::url($this->ws, "imports/{$result['id']}/undo"))->assertOk();
            expect($entries())->toHaveCount(0);
        } finally {
            @unlink(base_path($path));
        }
    });

    it('writes the imported actual time\'s note in the importer\'s language (M6.13)', function () {
        DB::table('user_profiles')->where('sub', $this->t['owner'])->update(['locale' => 'hu']);
        $csv = "Task ID,Created At,Completed At,Last Modified,Name,Section/Column,Assignee,Assignee Email,Start Date,Due Date,Tags,Notes,Projects,Parent task,Blocked By (Dependencies),Blocking (Dependencies),Actual time\n"
            ."21,2026-11-01,,2026-11-20,Hungarian,Doing,,,,,,,Timed,,,,45\n";
        $path = 'storage/framework/testing/asana-actual-hu-'.uniqid().'.csv';
        @mkdir(base_path('storage/framework/testing'), 0775, true);
        file_put_contents(base_path($path), $csv);
        try {
            startRun($this, runWith($this, $path));
            expect(inWs($this, fn () => DB::table('time_entries')->value('note')))->toBe('Asanából importált tényleges idő');
        } finally {
            @unlink(base_path($path));
        }
    });

    it('leaves completed tasks out when asked — a subtask goes with its parent', function () {
        $file = startRun($this, runWith($this, 'tests/Fixtures/import/asana-rich.json'), options: ['completed' => 'open'])['report']['files'][0];
        expect([$file['source'], $file['selected'], $file['created']])->toBe([4, 3, 3]); // t4 (done) out; t3 (done) stays under open t2
    });

    it('invites only on request; the invited person gets their tasks when they join', function () {
        $run = runWith($this, 'tests/Fixtures/import/asana-subtasks.csv');
        $result = startRun($this, $run, people: ['anna@example.test' => ['action' => 'invite']]);
        expect($result['report']['invited'])->toBe(1)
            ->and(collect($result['report']['warnings'])->pluck('code')->all())->toContain('pending_assignees')
            ->and(inWs($this, fn () => DB::table('invitations')->where('email', 'anna@example.test')->where('status', 'pending')->exists()))->toBeTrue();
        $task = inWs($this, fn () => trim((string) DB::table('external_refs')->where('external_id', '1')->value('entity_id')));
        expect(inWs($this, fn () => DB::table('tasks')->where('id', $task)->value('assignee_sub')))->toBeNull();

        // Anna joins (her ventSSO account has this address).
        DB::table('user_profiles')->where('sub', $this->t['member2'])->update(['email' => 'anna@example.test']);
        event(new MemberJoined($this->ws['id'], $this->t['member2']));
        expect(inWs($this, fn () => DB::table('tasks')->where('id', $task)->value('assignee_sub')))->toBe($this->t['member2']);
    });

    it('undoes everything the run created, and says how many were changed since', function () {
        $result = startRun($this, runWith($this, 'tests/Fixtures/import/asana-rich.json'));
        $project = $result['report']['files'][0]['project_id'];
        $task = inWs($this, fn () => trim((string) DB::table('external_refs')->where('external_id', 't1')->value('entity_id')));
        $this->patchJson(Api::url($this->ws, "tasks/{$task}"), ['title' => 'Edited after the import'], Api::ifMatch(1))->assertOk();
        expect($this->getJson(Api::url($this->ws, "imports/{$result['id']}/plan"))->json('data.changed_since'))->toBe(1);

        $this->postJson(Api::url($this->ws, "imports/{$result['id']}/undo"))->assertOk()->assertJsonPath('removed.tasks', 4)->assertJsonPath('data.status', 'undone');
        $this->getJson(Api::url($this->ws, "tasks/{$task}"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "projects/{$project}"))->assertNotFound();
        expect(inWs($this, fn () => DB::table('external_refs')->count()))->toBe(0)
            ->and(inWs($this, fn () => DB::table('labels')->whereNull('deleted_at')->whereIn('name', ['copy', 'urgent', 'Milestone'])->count()))->toBe(0);
        $this->postJson(Api::url($this->ws, "imports/{$result['id']}/undo"))->assertUnprocessable();

        // After an undo the same source imports afresh.
        expect(startRun($this, runWith($this, 'tests/Fixtures/import/asana-rich.json'))['report']['files'][0]['created'])->toBe(4);
    });

    it('e-mails the report in the starter\'s language when asked', function () {
        $mail = new class implements Mailer
        {
            public array $sent = [];

            public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
            {
                $this->sent[] = compact('template', 'to', 'locale', 'variables', 'idempotencyKey');
            }
        };
        app()->instance(Mailer::class, $mail);
        DB::table('user_profiles')->where('sub', $this->t['owner'])->update(['locale' => 'hu']);
        $result = startRun($this, runWith($this, 'tests/Fixtures/import/asana-rich.json'), options: ['email_report' => true]);
        expect($mail->sent)->toHaveCount(1)
            ->and($mail->sent[0]['template'])->toBe('venttask_import_report')
            ->and($mail->sent[0]['locale'])->toBe('hu')
            ->and($mail->sent[0]['variables']['subject'])->toBe('Kész az Asana-import: 1 projekt, 4 task')
            ->and($mail->sent[0]['idempotencyKey'])->toBe("import-report:{$result['id']}");
    });

    it('lets only owners and admins run and undo; another workspace\'s run does not exist', function () {
        $run = runWith($this, 'tests/Fixtures/import/asana-rich.json');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "imports/{$run}/start"))->assertForbidden();
        $other = Api::team('Beta');
        $this->actingAs(Api::user($other['owner']));
        $this->postJson(Api::url($other['ws'], "imports/{$run}/start"))->assertNotFound();
        $this->putJson(Api::url($other['ws'], "imports/{$run}/options"), [])->assertNotFound();
    });
});
