<?php

declare(strict_types=1);

use App\Modules\Export\Application\Actions\WorkspaceExports;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M4.4 (spec 11.6, M4 DoD): a project as CSV or JSON in Asana's own shapes — imported again, the
 * counts match; the workspace as one archive in the background, ready → Inbox; owners and admins.
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
});

/** Runs a whole import of these bytes into $ws as $sub; returns the report's first file. */
function importBytes(object $test, array $ws, string $sub, string $name, string $bytes): array
{
    $test->actingAs(Api::user($sub));
    $run = $test->postJson(Api::url($ws, 'imports'), [], Api::key())->assertCreated()->json('data.id');
    $file = $test->postJson(Api::url($ws, "imports/{$run}/files"), ['name' => $name, 'bytes' => strlen($bytes)], Api::key())->assertCreated()->json('data.id');
    $test->storage->arrive(Api::inScope($ws, $sub, fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);
    $test->postJson(Api::url($ws, "imports/{$run}/files/{$file}/uploaded"))->assertOk();
    $test->putJson(Api::url($ws, "imports/{$run}/mapping"), ['people' => [], 'fields' => []])->assertOk();
    $test->putJson(Api::url($ws, "imports/{$run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();
    $test->postJson(Api::url($ws, "imports/{$run}/start"))->assertStatus(202);

    return $test->getJson(Api::url($ws, "imports/{$run}"))->json('data.report.files.0');
}

it('takes the real Asana project out as JSON and CSV, and both come back in with the same counts', function () {
    $first = importBytes($this, $this->ws, $this->t['owner'], 'szabadsag.json', (string) file_get_contents(base_path('docs/fixtures/asana/szabadsag-2026.json')));
    expect($first['created'])->toBe(82);

    $json = $this->get(Api::url($this->ws, "projects/{$first['project_id']}/export?format=json"))->assertOk();
    expect($json->headers->get('Content-Disposition'))->toStartWith('attachment;');
    $csv = $this->get(Api::url($this->ws, "projects/{$first['project_id']}/export?format=csv"))->assertOk();
    expect($csv->headers->get('Content-Type'))->toStartWith('text/csv')->and(substr((string) $csv->getContent(), 0, 3))->toBe("\xEF\xBB\xBF");

    // Each into a workspace of its own: in one workspace the second file would update the first one's tasks (same ids).
    foreach (['json' => (string) $json->getContent(), 'csv' => (string) $csv->getContent()] as $format => $bytes) {
        $beta = Api::team('Beta '.$format);
        $again = importBytes($this, $beta['ws'], $beta['owner'], "export.{$format}", $bytes);
        expect([$format, $again['source'], $again['created']])->toBe([$format, 82, 82]);
        $project = $again['project_id'];
        $tasks = Api::inScope($beta['ws'], $beta['owner'], fn () => DB::table('project_tasks')->join('tasks', 'tasks.id', '=', 'project_tasks.task_id')->where('project_id', $project)->get(['completed_at', 'due_on']));
        expect([$format, $tasks->whereNotNull('completed_at')->count(), $tasks->whereNotNull('due_on')->count()])->toBe([$format, 60, 57])
            ->and(Api::inScope($beta['ws'], $beta['owner'], fn () => DB::table('sections')->where('project_id', $project)->count()))->toBe(18);
    }
});

it('keeps subtasks, labels, typed fields and comments through a JSON round trip', function () {
    $first = importBytes($this, $this->ws, $this->t['owner'], 'rich.json', (string) file_get_contents(base_path('tests/Fixtures/import/asana-rich.json')));
    $task = Api::inScope($this->ws, $this->t['owner'], fn () => trim((string) DB::table('external_refs')->where('external_id', 't1')->value('entity_id')));
    $this->postJson(Api::url($this->ws, "tasks/{$task}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Ready for review']]]]]], Api::key())->assertCreated();
    $json = json_decode((string) $this->get(Api::url($this->ws, "projects/{$first['project_id']}/export?format=json"))->getContent(), true);
    $hero = collect($json['data'])->firstWhere('gid', $task);
    expect($hero['tags'])->toHaveCount(2)->and($hero['__comments'][0]['text'])->toBe('Ready for review')
        ->and(collect($hero['custom_fields'])->pluck('resource_subtype', 'name')->all())->toMatchArray(['Priority' => 'enum', 'Estimate' => 'number', 'Launch day' => 'date']);

    $beta = Api::team('Beta');
    $again = importBytes($this, $beta['ws'], $beta['owner'], 'rich-export.json', (string) json_encode($json));
    expect([$again['created'], $again['subtasks'], $again['comments'] ?? 0])->toBe([4, 2, 1]);
});

it('exports only what the person sees; addresses only for owners and admins; formulas as text', function () {
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => '=HYPERLINK("http://evil")', 'project_id' => $project['id'], 'assignee_sub' => $this->t['owner']], Api::key())->assertCreated();
    $csv = (string) $this->get(Api::url($this->ws, "projects/{$project['id']}/export?format=csv"))->getContent();
    expect($csv)->toContain("'=HYPERLINK")->and($csv)->toContain($this->t['owner'].'@example.test');

    $this->actingAs(Api::user($this->t['member']));
    $this->get(Api::url($this->ws, "projects/{$project['id']}/export?format=csv"))->assertNotFound();
    Api::addToProject($this->ws, $this->t['owner'], $project['id'], $this->t['member'], 'viewer');
    $asMember = (string) $this->get(Api::url($this->ws, "projects/{$project['id']}/export?format=csv"))->assertOk()->getContent();
    expect($asMember)->not->toContain('@example.test');
});

it('builds the workspace archive in the background, tells the requester, and lets it be downloaded for a week', function () {
    importBytes($this, $this->ws, $this->t['owner'], 'rich.json', (string) file_get_contents(base_path('tests/Fixtures/import/asana-rich.json')));
    $this->actingAs(Api::user($this->t['admin']));
    $id = $this->postJson(Api::url($this->ws, 'exports'), [], Api::key())->assertStatus(202)->json('data.id');
    $run = collect($this->getJson(Api::url($this->ws, 'exports'))->assertOk()->json('data'))->firstWhere('id', $id);
    expect($run['status'])->toBe('done')->and($run['counts'])->toMatchArray(['projects' => 1, 'tasks' => 4]);

    $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('export_runs')->where('id', $id)->value('file_key'));
    $archive = json_decode($this->storage->get($key), true);
    expect($archive['projects'][0]['data'])->toHaveCount(4)
        ->and(collect($archive['members'])->pluck('role')->all())->toContain('owner')
        ->and($archive['venttask_export']['version'])->toBe(1);
    $this->getJson(Api::url($this->ws, "exports/{$id}/download"))->assertOk()->assertJsonStructure(['data' => ['url']]);

    app(DrainOutbox::class)->handle(500);
    $line = collect($this->getJson('/api/v1/me/inbox')->json('items'))->firstWhere('kind', 'export_ready');
    expect($line['link'])->toBe("/w/{$this->ws['slug']}/settings/import-export");

    $this->travel(8)->days();
    expect(Api::inScope($this->ws, $this->t['owner'], fn () => app(WorkspaceExports::class)->expire(DB::connection())))->toBe(1)
        ->and($this->storage->exists($key))->toBeFalse();
    $this->getJson(Api::url($this->ws, "exports/{$id}/download"))->assertNotFound();
});

it('lists only the files of tasks in the archive, and gives the archive to its requester alone', function () {
    // Someone's private task (no project) with a file: an admin sees neither.
    $this->actingAs(Api::user($this->t['member']));
    $private = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My own'], Api::key())->assertCreated()->json('data.id');
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => $private, 'uploaded_by' => $this->t['member'], 'name' => 'notice_X.pdf', 'mime' => 'application/pdf', 'bytes' => 10, 'storage_key' => 'k/private', 'upload_status' => 'complete', 'scan_status' => 'clean', 'created_at' => now(), 'updated_at' => now()]));
    $this->actingAs(Api::user($this->t['admin']));
    $id = $this->postJson(Api::url($this->ws, 'exports'), [], Api::key())->assertStatus(202)->json('data.id');
    $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('export_runs')->where('id', $id)->value('file_key'));
    expect($this->storage->get($key))->not->toContain('notice_X.pdf')->and($this->storage->get($key))->not->toContain($private);

    // The archive holds what its requester sees: another admin or the owner cannot download it.
    $this->actingAs(Api::user($this->t['owner']));
    $this->getJson(Api::url($this->ws, "exports/{$id}/download"))->assertNotFound();
});

it('lists the post attachments of the projects in the archive under their project — a live post\'s only (closing review R9)', function () {
    $file = function (string $postId, string $name): void {
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => null, 'post_id' => $postId, 'uploaded_by' => $this->t['owner'], 'name' => $name, 'mime' => 'application/pdf', 'bytes' => 10, 'storage_key' => 'k/'.$name, 'upload_status' => 'complete', 'scan_status' => 'clean', 'created_at' => now(), 'updated_at' => now()]));
    };
    $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Files attached.']]]]];
    $open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->assertCreated()->json('data');
    $openPost = $this->postJson(Api::url($this->ws, "projects/{$open['id']}/posts"), ['body' => $doc], Api::key())->assertCreated()->json('data.id');
    $file($openPost, 'moodboard.pdf');
    // A deleted post's files are not listed (the post is gone from the feed).
    $gone = $this->postJson(Api::url($this->ws, "projects/{$open['id']}/posts"), ['body' => $doc], Api::key())->assertCreated()->json('data.id');
    $file($gone, 'secret_plan.pdf');
    $this->deleteJson(Api::url($this->ws, "posts/{$gone}"))->assertOk();

    $this->actingAs(Api::user($this->t['admin']));
    $id = $this->postJson(Api::url($this->ws, 'exports'), [], Api::key())->assertStatus(202)->json('data.id');
    $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('export_runs')->where('id', $id)->value('file_key'));
    $archive = json_decode($this->storage->get($key), true);
    $listed = collect($archive['attachments'])->firstWhere('name', 'moodboard.pdf');
    expect($listed)->toMatchArray(['task_id' => null, 'post_id' => $openPost, 'project_id' => $open['id']])
        ->and($listed['download'])->toEndWith("/files/{$listed['id']}/download")
        ->and($this->storage->get($key))->not->toContain('secret_plan.pdf');
});

it('lists the doc images and attachments of the projects in the archive under their project — a live page\'s only (M7.2)', function () {
    $file = function (string $docId, string $name): void {
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => null, 'doc_id' => $docId, 'uploaded_by' => $this->t['owner'], 'name' => $name, 'mime' => 'image/png', 'bytes' => 10, 'storage_key' => 'k/'.$name, 'upload_status' => 'complete', 'scan_status' => 'clean', 'created_at' => now(), 'updated_at' => now()]));
    };
    $open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->assertCreated()->json('data');
    $page = $this->postJson(Api::url($this->ws, "projects/{$open['id']}/docs"), ['title' => 'Brief'], Api::key())->assertCreated()->json('data.id');
    $file($page, 'hero.png');
    $gone = $this->postJson(Api::url($this->ws, "projects/{$open['id']}/docs"), ['title' => 'Old'], Api::key())->assertCreated()->json('data.id');
    $file($gone, 'trashed_page.png');
    $this->deleteJson(Api::url($this->ws, "docs/{$gone}"))->assertOk();

    $this->actingAs(Api::user($this->t['admin']));
    $id = $this->postJson(Api::url($this->ws, 'exports'), [], Api::key())->assertStatus(202)->json('data.id');
    $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('export_runs')->where('id', $id)->value('file_key'));
    $archive = json_decode($this->storage->get($key), true);
    expect(collect($archive['attachments'])->firstWhere('name', 'hero.png'))->toMatchArray(['task_id' => null, 'doc_id' => $page, 'project_id' => $open['id']])
        ->and($this->storage->get($key))->not->toContain('trashed_page.png');
});

it('writes a cell that only starts like a number as text', function () {
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'P'], Api::key())->json('data');
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => "-1+cmd|' /C calc'!A0", 'project_id' => $project['id']], Api::key())->assertCreated();
    expect((string) $this->get(Api::url($this->ws, "projects/{$project['id']}/export?format=csv"))->getContent())->toContain("'-1+cmd");
});

it('lets only owners and admins export the workspace; another workspace\'s archive does not exist', function () {
    $this->actingAs(Api::user($this->t['member']));
    $this->postJson(Api::url($this->ws, 'exports'), [], Api::key())->assertForbidden();
    $this->get("/w/{$this->ws['slug']}/settings/import-export")->assertNotFound();
    $this->actingAs(Api::user($this->t['owner']));
    $id = $this->postJson(Api::url($this->ws, 'exports'), [], Api::key())->json('data.id');
    $beta = Api::team('Beta');
    $this->actingAs(Api::user($beta['owner']));
    $this->getJson(Api::url($beta['ws'], "exports/{$id}/download"))->assertNotFound();
});
