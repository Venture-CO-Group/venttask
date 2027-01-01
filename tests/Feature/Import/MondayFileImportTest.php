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
use Tests\Support\MondayExport;

uses(DatabaseTransactions::class);

/*
 * M8.1 (ADR-0028): a monday.com board's Excel export through the whole wizard — the same run, report,
 * re-import and undo as Asana's.
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->in = fn (Closure $read) => Api::inScope($this->ws, $this->t['owner'], $read);
    $this->draft = function (?array $rows = null): array {
        $bytes = MondayExport::bytes($rows);
        $run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->assertCreated()->json('data.id');
        $file = $this->postJson(Api::url($this->ws, "imports/{$run}/files"), ['name' => 'Website_launch.xlsx', 'bytes' => strlen($bytes)], Api::key())->assertCreated()->json('data.id');
        $this->storage->arrive(($this->in)(fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);

        return [$run, $file, $this->postJson(Api::url($this->ws, "imports/{$run}/files/{$file}/uploaded"))->assertOk()->json('data.files.0')];
    };
    $this->start = function (string $run, array $people = [], array $options = []): array {
        $this->putJson(Api::url($this->ws, "imports/{$run}/mapping"), ['people' => $people, 'fields' => []])->assertOk();
        $this->putJson(Api::url($this->ws, "imports/{$run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => [], ...$options])->assertOk();
        $this->postJson(Api::url($this->ws, "imports/{$run}/start"))->assertStatus(202);

        return $this->getJson(Api::url($this->ws, "imports/{$run}"))->assertOk()->json('data');
    };
    $this->task = fn (string $title) => ($this->in)(fn () => DB::table('tasks')->where('title', $title)->whereNull('deleted_at')->sole());
    $this->assignees = fn (string $title): array => ($this->in)(fn () => DB::table('task_assignees')->where('task_id', ($this->task)($title)->id)->orderBy('position')->pluck('sub')->all());
    $this->both = ['name:Anna Kiss' => ['action' => 'member', 'sub' => $this->t['member']], 'name:Béla Nagy' => ['action' => 'member', 'sub' => $this->t['member2']]];
});

it('recognises the board and offers its guessed columns', function () {
    [, , $file] = ($this->draft)();
    expect([$file['status'], $file['format']])->toBe(['ready', 'monday_xlsx'])
        ->and($file['columns'])->toEqual(['assignee' => 'Owner', 'status' => 'Status', 'tags' => 'Tags', 'notes' => 'Notes', 'start_on' => 'Timeline - Start', 'due_on' => 'Timeline - End'])
        ->and($file['detection']['labels']['Status'])->toBe(['Working on it', 'Done'])
        ->and($file['counts'])->toMatchArray(['tasks' => 4, 'subtasks' => 2, 'sections' => 2, 'completed' => 2]);
});

it('imports the board: groups, items, subitems, every owner, fields, description', function () {
    $notifications = ($this->in)(fn () => DB::table('notifications')->count());
    [$run] = ($this->draft)();
    $result = ($this->start)($run, $this->both);
    $file = $result['report']['files'][0];
    expect([$result['status'], $file['created'], $file['subtasks'], $result['report']['warnings']])->toBe(['done', 6, 2, []]);

    $project = ($this->in)(fn () => DB::table('projects')->where('id', $file['project_id'])->first());
    expect([$project->name, $project->description])->toBe(['Website launch', 'Everything for the new site'])
        ->and(($this->in)(fn () => DB::table('sections')->where('project_id', $file['project_id'])->orderBy('position')->pluck('name')->all()))->toBe(['This month', 'Next month'])
        ->and(($this->assignees)('Hero copy'))->toBe([$this->t['member'], $this->t['member2']])
        ->and(trim((string) ($this->task)('Draft')->parent_id))->toBe(trim((string) ($this->task)('Hero copy')->id))
        ->and([($this->task)('Hero copy')->start_on, ($this->task)('Hero copy')->due_on])->toBe(['2026-08-01', '2026-08-17'])
        ->and(($this->task)('Logo')->completed_at)->not->toBeNull()->and(($this->task)('Hero copy')->completed_at)->toBeNull()
        ->and(($this->in)(fn () => DB::table('custom_fields')->where('project_id', $file['project_id'])->pluck('type', 'name')->all()))->toBe(['Status' => 'select', 'Priority' => 'select', 'Budget' => 'number', 'Launch day' => 'date'])
        ->and(($this->in)(fn () => DB::table('external_refs')->distinct()->pluck('source')->all()))->toBe(['monday'])
        ->and(($this->in)(fn () => DB::table('notifications')->count()))->toBe($notifications);
    $line = ($this->in)(fn () => DB::table('activities')->where('task_id', ($this->task)('Logo')->id)->sole());
    expect($line->kind)->toBe('imported')->and(json_decode((string) $line->data, true)['after'])->toBe(['source' => 'monday']);
});

it('updates on a second export instead of duplicating, and keeps an assignee added here', function () {
    [$run] = ($this->draft)();
    $first = ($this->start)($run, $this->both)['report']['files'][0];
    $admin = $this->t['admin'] ?? $this->t['owner'];
    ($this->in)(fn () => DB::table('task_assignees')->insert(['workspace_id' => $this->ws['id'], 'task_id' => ($this->task)('Logo')->id, 'sub' => $admin, 'position' => 1, 'created_at' => now()]));
    [$run] = ($this->draft)(MondayExport::board('Done'));
    $again = ($this->start)($run, $this->both)['report']['files'][0];

    expect([$again['project_id'], $again['created'], $again['updated'], $again['unchanged']])->toBe([$first['project_id'], 0, 1, 5])
        ->and(($this->task)('Hero copy')->completed_at)->not->toBeNull()
        ->and(($this->assignees)('Hero copy'))->toBe([$this->t['member'], $this->t['member2']])
        ->and(($this->assignees)('Logo'))->toBe([$this->t['member'], $admin]);
});

it('keeps whoever was assigned here when the board names nobody', function () {
    [$run] = ($this->draft)();
    ($this->start)($run, $this->both);
    $version = ($this->task)('SEO audit')->version;
    $this->patchJson(Api::url($this->ws, 'tasks/'.trim((string) ($this->task)('SEO audit')->id)), ['assignee_sub' => $this->t['admin']], Api::ifMatch((int) $version))->assertOk();
    [$run] = ($this->draft)();
    ($this->start)($run, $this->both);
    expect(($this->assignees)('SEO audit'))->toBe([$this->t['admin']]);
});

it('takes the done label chosen in the wizard; an unknown label or column is refused', function () {
    [$run, $file] = ($this->draft)();
    $columns = fn (array $c) => $this->putJson(Api::url($this->ws, "imports/{$run}/files/{$file}/columns"), ['columns' => $c, 'skip' => []]);
    $columns(['status' => 'Status', 'done' => 'No such label'])->assertStatus(422);
    $columns(['status' => 'No such column'])->assertStatus(422);
    $columns(['title' => 'Name'])->assertStatus(422); // a role of the generic CSV, not of a board
    $columns(['status' => 'Status', 'done' => 'Working on it', 'assignee' => 'Owner'])->assertOk()->assertJsonPath('data.files.0.counts.completed', 2); // and the subitem's own Done
    ($this->start)($run);
    expect(($this->task)('Hero copy')->completed_at)->not->toBeNull()->and(($this->task)('Logo')->completed_at)->toBeNull();
});

it('says in the report how many rows could not be placed', function () {
    [$run] = ($this->draft)([['Board'], ['G'], ['Name', 'Status'], ['A', 'Done'], ['', 'orphan 1'], ['', 'orphan 2'], ['B', 'Stuck']]);
    expect(($this->start)($run)['report']['warnings'])->toContain(['code' => 'rows_unread', 'count' => 2]);
});

it('gives an invited co-owner their tasks beside the others when they join', function () {
    $email = 'bela@agency.test';
    [$run] = ($this->draft)([['Board'], ['G'], ['Name', 'Owner'], ['Shared', "Anna Kiss, {$email}"], ['Alone', $email]]);
    ($this->start)($run, ['name:Anna Kiss' => ['action' => 'member', 'sub' => $this->t['member']], $email => ['action' => 'invite']]);
    expect(($this->assignees)('Shared'))->toBe([$this->t['member']])->and(($this->assignees)('Alone'))->toBe([]);

    DB::table('user_profiles')->where('sub', $this->t['member2'])->update(['email' => $email]);
    event(new MemberJoined((string) $this->ws['id'], $this->t['member2'], 'invitation'));
    app(DrainOutbox::class)->handle(500);
    expect(($this->assignees)('Shared'))->toBe([$this->t['member'], $this->t['member2']])
        ->and(($this->assignees)('Alone'))->toBe([$this->t['member2']])
        ->and(($this->in)(fn () => DB::table('import_pending_assignees')->count()))->toBe(0);
});

it('names monday.com in the report e-mail', function () {
    DB::table('user_profiles')->where('sub', $this->t['owner'])->update(['locale' => 'en', 'email' => 'owner@agency.test']);
    $mail = new class implements Mailer
    {
        public array $sent = [];

        public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
        {
            $this->sent[] = $variables;
        }
    };
    app()->instance(Mailer::class, $mail);
    [$run] = ($this->draft)();
    ($this->start)($run, [], ['email_report' => true]);
    expect($mail->sent[0]['subject'])->toBe('Your monday.com import is done: 1 project, 6 tasks');
});

it('undoes the whole import', function () {
    [$run] = ($this->draft)();
    $project = ($this->start)($run, $this->both)['report']['files'][0]['project_id'];
    $this->postJson(Api::url($this->ws, "imports/{$run}/undo"))->assertOk();
    expect(($this->in)(fn () => DB::table('tasks')->where('title', 'Hero copy')->whereNull('deleted_at')->count()))->toBe(0)
        ->and(($this->in)(fn () => DB::table('projects')->where('id', $project)->whereNull('deleted_at')->exists()))->toBeFalse();
});
