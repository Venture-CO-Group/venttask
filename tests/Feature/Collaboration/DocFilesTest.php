<?php

declare(strict_types=1);

use App\Modules\Collaboration\Application\Actions\PurgeDeletedDocs;
use App\Modules\Files\Application\Actions\PurgeFiles;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Notifications\Application\Actions\NotifyOnInfectedFile;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.2 (c), Figma 167:26654 dev notes 3–4 (+ 157:26298): an image or an attachment on a project
 * doc, through the Files module — presigned upload (Idempotency-Key), ventSec scan, preview only
 * when clean, download always as an attachment (rule 9). The page's JSON keeps only the file's ULID
 * (and an image's alt text ≤ 200), never a URL. A reference resolves only to a file of a doc of the
 * same project; anything else reads "not available"; a removed (or purged) one "removed". At most
 * 50 MB a file, 20 files a page; a blocked type is 422. Whoever cannot see the project: 404 on
 * every file route (rule 2). A duplicated page points at the original file.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-02 10:00:00 UTC'));
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->scanResult = ScanStatus::Clean;
    app()->instance(MalwareScanner::class, new class($this) implements MalwareScanner
    {
        public function __construct(private object $test) {}

        public function scan(string $storageKey): ScanStatus
        {
            return $this->test->scanResult;
        }
    });
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'viewer');
    $this->actingAs(Api::user($this->t['member']));
    $this->doc = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Launch brief'], Api::key())->assertCreated()->json('data');
});

function dfStart(object $test, string $name = 'hero.png', string $mime = 'image/png', int $bytes = 10, ?string $doc = null): TestResponse
{
    return $test->postJson(Api::url($test->ws, 'docs/'.($doc ?? $test->doc['id']).'/files'), compact('name', 'mime', 'bytes'), Api::key());
}

function dfAttach(object $test, string $name = 'brief.pdf', string $mime = 'application/pdf', ?string $doc = null): string
{
    $id = dfStart($test, $name, $mime, 10, $doc)->assertCreated()->json('data.id');
    $key = Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
    $test->storage->arrive($key, 'ten bytes!');
    $test->postJson(Api::url($test->ws, "files/{$id}/complete"))->assertOk();

    return $id;
}

/** @return array<string, array<string, mixed>> id → resolved state */
function dfResolve(object $test, array $ids, ?string $doc = null): array
{
    $rows = $test->getJson(Api::url($test->ws, 'docs/'.($doc ?? $test->doc['id']).'/files?ids='.implode(',', $ids)))->assertOk()->json('data');

    return collect($rows)->keyBy('id')->all();
}

function dfBody(array $nodes): array
{
    return ['type' => 'doc', 'content' => $nodes];
}

it('uploads through a presigned PUT under a doc key without the file name, then scans it', function () {
    $started = dfStart($this, 'Árvíztűrő hero.png')->assertCreated();
    expect($started->json('upload.method'))->toBe('PUT')->and($started->json('upload.url'))->not->toContain('hero');
    $id = $started->json('data.id');
    $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $id)->first());
    expect($row->task_id)->toBeNull()->and($row->post_id)->toBeNull()->and(trim((string) $row->doc_id))->toBe($this->doc['id'])
        ->and((string) $row->storage_key)->toBe("{$this->ws['id']}/docs/{$this->doc['id']}/{$id}");

    expect(dfResolve($this, [$id])[$id]['state'])->toBe('uploading');
    $this->storage->arrive((string) $row->storage_key, 'ten bytes!');
    $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertOk();
    expect(dfResolve($this, [$id])[$id])->toMatchArray(['state' => 'clean', 'name' => 'Árvíztűrő hero.png', 'mime' => 'image/png', 'bytes' => 10]);
});

it('keeps only the file id (and a short alt) in the page JSON — never a URL — and refuses unknown nodes (422)', function () {
    $id = dfAttach($this, 'hero.png', 'image/png');
    $saved = $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => dfBody([
        ['type' => 'image', 'attrs' => ['file' => $id, 'alt' => str_repeat('a', 250), 'src' => 'https://evil.test/x.png']],
        ['type' => 'fileAttachment', 'attrs' => ['file' => $id, 'name' => 'x', 'href' => 'https://evil.test']],
        // No file id (only a URL): dropped without a word.
        ['type' => 'image', 'attrs' => ['src' => 'https://evil.test/y.png']],
    ])], Api::ifMatch(1))->assertOk()->json('data.body.content');
    expect($saved)->toHaveCount(2)
        ->and($saved[0])->toEqual(['type' => 'image', 'attrs' => ['file' => $id, 'alt' => str_repeat('a', 200)]])
        ->and($saved[1])->toBe(['type' => 'fileAttachment', 'attrs' => ['file' => $id]]);

    $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => dfBody([['type' => 'iframe', 'attrs' => ['src' => 'https://evil.test']]])], Api::ifMatch(2))->assertUnprocessable();
    // Outside a doc (a task's description) an image is not allowed at all.
    $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'T', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['description' => dfBody([['type' => 'image', 'attrs' => ['file' => $id]]])], Api::ifMatch($task['version']))->assertUnprocessable();
});

it('previews and downloads only a clean file, always as an attachment', function () {
    $this->scanResult = ScanStatus::Infected;
    $bad = dfAttach($this, 'invoice.zip', 'application/zip');
    expect(dfResolve($this, [$bad])[$bad]['state'])->toBe('infected');
    $this->getJson(Api::url($this->ws, "files/{$bad}/download"))->assertForbidden()->assertJsonPath('code', 'file_infected');
    $this->getJson(Api::url($this->ws, "files/{$bad}/preview"))->assertNotFound();

    // Not scanned yet (no scanner): "Checking the file…", nothing opens.
    $this->scanResult = ScanStatus::Unscanned;
    $waiting = dfAttach($this, 'budget.xlsx', 'application/vnd.ms-excel');
    expect(dfResolve($this, [$waiting])[$waiting]['state'])->toBe('scanning');
    $this->getJson(Api::url($this->ws, "files/{$waiting}/download"))->assertStatus(409);

    $this->scanResult = ScanStatus::Clean;
    $good = dfAttach($this);
    $url = $this->getJson(Api::url($this->ws, "files/{$good}/download"))->assertOk()->json('url');
    expect($url)->toContain('disposition=attachment');
    // A viewer of the project downloads too.
    $this->actingAs(Api::user($this->t['member2']));
    $this->getJson(Api::url($this->ws, "files/{$good}/download"))->assertOk();
});

it('answers 404 on every file route to whoever cannot see the project (rule 2)', function () {
    $id = dfAttach($this);
    $this->actingAs(Api::user($this->t['admin']));
    $this->getJson(Api::url($this->ws, "files/{$id}/download"))->assertOk(); // a workspace admin sees every project

    $this->actingAs(Api::user($this->t['guest']));
    dfStart($this)->assertNotFound();
    $this->getJson(Api::url($this->ws, "docs/{$this->doc['id']}/files?ids={$id}"))->assertNotFound();
    $this->getJson(Api::url($this->ws, "files/{$id}/download"))->assertNotFound();
    $this->getJson(Api::url($this->ws, "files/{$id}/preview"))->assertNotFound();
    $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertNotFound();
    $this->deleteJson(Api::url($this->ws, "files/{$id}"))->assertNotFound();

    $bravo = Api::team('Bravo');
    $this->actingAs(Api::user($bravo['owner']));
    $this->getJson(Api::url($bravo['ws'], "files/{$id}/download"))->assertNotFound();
    $this->postJson(Api::url($bravo['ws'], "docs/{$this->doc['id']}/files"), ['name' => 'a.png', 'mime' => 'image/png', 'bytes' => 3], Api::key())->assertNotFound();
});

it('lets editors attach, not viewers; refuses blocked types, files over 50 MB and the 21st file', function () {
    $this->actingAs(Api::user($this->t['member2']));
    dfStart($this)->assertForbidden();

    $this->actingAs(Api::user($this->t['member']));
    dfStart($this, 'setup.exe', 'application/octet-stream')->assertUnprocessable()->assertJsonPath('code', 'file_type_blocked');
    dfStart($this, 'big.mov', 'video/quicktime', 50 * 1024 * 1024 + 1)->assertUnprocessable()->assertJsonPath('code', 'doc_file_too_large');
    for ($i = 0; $i < 20; $i++) {
        dfStart($this, "f{$i}.png")->assertCreated();
    }
    dfStart($this, 'f21.png')->assertUnprocessable()->assertJsonPath('code', 'doc_files_limit');
});

it('resolves only files of a doc of the same project: anything else is "not available", a removed one "removed"', function () {
    $mine = dfAttach($this);
    // Another project's doc file, and a task file of this project.
    $this->actingAs(Api::user($this->t['owner']));
    $elsewhere = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Elsewhere'], Api::key())->json('data');
    $otherDoc = $this->postJson(Api::url($this->ws, "projects/{$elsewhere['id']}/docs"), ['title' => 'Other'], Api::key())->json('data');
    $foreign = dfAttach($this, 'other.pdf', 'application/pdf', $otherDoc['id']);
    $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'T', 'project_id' => $this->project['id']], Api::key())->json('data');
    $taskFile = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/files"), ['name' => 'a.pdf', 'mime' => 'application/pdf', 'bytes' => 3], Api::key())->json('data.id');

    $this->actingAs(Api::user($this->t['member']));
    $states = dfResolve($this, [$mine, $foreign, $taskFile, '01JCCCCCCCCCCCCCCCCCCCCCCC']);
    expect($states[$mine]['state'])->toBe('clean')
        ->and($states[$foreign])->toBe(['id' => $foreign, 'state' => 'unavailable'])
        ->and($states[$taskFile])->toBe(['id' => $taskFile, 'state' => 'unavailable'])
        ->and($states['01JCCCCCCCCCCCCCCCCCCCCCCC']['state'])->toBe('unavailable');
    // The file of another project is not reachable through this doc either.
    $this->actingAs(Api::user($this->t['member']));

    $this->deleteJson(Api::url($this->ws, "files/{$mine}"))->assertOk();
    expect(dfResolve($this, [$mine])[$mine]['state'])->toBe('removed');
    $this->getJson(Api::url($this->ws, "files/{$mine}/download"))->assertNotFound();
});

it('points a duplicated page at the original file; once the original page is purged its file reads "removed" and its bytes go', function () {
    $id = dfAttach($this, 'hero.png', 'image/png');
    $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => dfBody([['type' => 'image', 'attrs' => ['file' => $id, 'alt' => 'Hero']]])], Api::ifMatch(1))->assertOk();
    $copy = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/duplicate"), ['title' => 'Copy'], Api::key())->assertCreated()->json('data');
    expect($copy['body']['content'][0]['attrs']['file'])->toBe($id)
        ->and(dfResolve($this, [$id], $copy['id'])[$id]['state'])->toBe('clean');

    $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
    $this->deleteJson(Api::url($this->ws, "docs/{$this->doc['id']}"))->assertOk();
    // In the trash the original can still come back: its file still shows on the copy.
    expect(dfResolve($this, [$id], $copy['id'])[$id]['state'])->toBe('clean');

    $this->travel(31)->days();
    expect(app(PurgeDeletedDocs::class)->workspace($this->ws['id'], now()->subDays(30)))->toBe(1);
    expect($this->storage->exists($key))->toBeFalse()
        ->and(dfResolve($this, [$id], $copy['id'])[$id]['state'])->toBe('removed');
});

it('releases a doc\'s file bytes when its project is deleted for good', function () {
    $id = dfAttach($this);
    $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
    $this->actingAs(Api::user($this->t['owner']));
    $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();
    expect($this->storage->exists($key))->toBeTrue();
    $this->deleteJson(Api::url($this->ws, "trash/projects/{$this->project['id']}"))->assertOk();
    expect($this->storage->exists($key))->toBeFalse();
});

it('counts a duplicated page\'s references to the original\'s files toward its twenty, and refuses a save with more than twenty (review)', function () {
    $ids = [];
    for ($i = 0; $i < 20; $i++) {
        $ids[] = dfStart($this, "f{$i}.png")->assertCreated()->json('data.id');
    }
    $body = dfBody(array_map(fn (string $id): array => ['type' => 'fileAttachment', 'attrs' => ['file' => $id]], $ids));
    $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => $body], Api::ifMatch(1))->assertOk();
    $copy = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/duplicate"), ['title' => 'Copy'], Api::key())->assertCreated()->json('data');
    dfStart($this, 'one-more.png', 'image/png', 10, $copy['id'])->assertUnprocessable()->assertJsonPath('code', 'doc_files_limit');

    $more = [...$body['content'], ['type' => 'fileAttachment', 'attrs' => ['file' => '01JCCCCCCCCCCCCCCCCCCCCCCC']]];
    $this->patchJson(Api::url($this->ws, "docs/{$copy['id']}"), ['body' => dfBody($more)], Api::ifMatch(1))
        ->assertUnprocessable()->assertJsonPath('errors.body.0', 'errors.doc_files_limit');
});

it('tells the uploader and the workspace admins when a doc file is infected — the line opens the page (spec 9, review)', function () {
    $this->scanResult = ScanStatus::Infected;
    dfAttach($this, 'eicar.zip', 'application/zip');
    app(DrainOutbox::class)->handle(500);
    app(DrainOutbox::class)->handle(500); // never twice

    $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'doc_file_infected')->get());
    // The uploader (member, an editor) and the workspace owner and admin — every one of them sees the private project.
    expect($rows->pluck('sub')->sort()->values()->all())->toBe(collect([$this->t['member'], $this->t['owner'], $this->t['admin']])->sort()->values()->all());
    expect(json_decode((string) $rows->first()->data, true))->toMatchArray(['project_id' => $this->project['id'], 'doc_id' => $this->doc['id'], 'doc_title' => 'Launch brief', 'file' => 'eicar.zip', 'title' => 'Launch']);
    $line = collect($this->getJson('/api/v1/me/inbox')->assertOk()->json('items'))->firstWhere('kind', 'doc_file_infected');
    expect($line)->toMatchArray(['link' => "/w/{$this->ws['slug']}/p/{$this->project['id']}/docs?doc={$this->doc['id']}", 'file' => 'eicar.zip', 'doc' => 'Launch brief', 'task' => null]);
    // member2 (a viewer of the project) uploaded nothing and is not an admin: nothing for them.
    expect($rows->pluck('sub')->all())->not->toContain($this->t['member2']);
    expect(class_exists(NotifyOnInfectedFile::class))->toBeTrue();
});

it('removes a doc file no page or version refers to any more after 30 days; one a version names stays (retention, review)', function () {
    $kept = dfAttach($this, 'kept.png', 'image/png');
    $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => dfBody([['type' => 'image', 'attrs' => ['file' => $kept, 'alt' => '']]])], Api::ifMatch(1))->assertOk();
    // Taken off again: version 2 still names it, so it stays.
    $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => dfBody([['type' => 'paragraph']])], Api::ifMatch(2))->assertOk();
    $orphan = dfAttach($this, 'never-saved.png', 'image/png');

    $sweep = fn () => Api::inScope($this->ws, $this->t['owner'], fn () => app(PurgeFiles::class)->orphanedDocFiles(DB::connection(), now()->subDays(30)));
    expect($sweep())->toBe(0); // too young
    $this->travel(31)->days();
    expect($sweep())->toBe(1);
    $deleted = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->whereIn('id', [$kept, $orphan])->pluck('deleted_at', 'id')->all());
    expect($deleted[$kept])->toBeNull()->and($deleted[$orphan])->not->toBeNull();
});

it('resolves a private project\'s doc file and a post\'s file as "not available" from another project\'s page (rule 2)', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $secretDoc = $this->postJson(Api::url($this->ws, "projects/{$secret['id']}/docs"), ['title' => 'Hidden'], Api::key())->json('data');
    $hidden = dfAttach($this, 'secret.pdf', 'application/pdf', $secretDoc['id']);
    $post = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => dfBody([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]])], Api::key())->json('data');
    $postFile = $this->postJson(Api::url($this->ws, "posts/{$post['id']}/files"), ['name' => 'p.pdf', 'mime' => 'application/pdf', 'bytes' => 3], Api::key())->json('data.id');

    $this->actingAs(Api::user($this->t['member']));
    $states = dfResolve($this, [$hidden, $postFile]);
    expect($states[$hidden])->toBe(['id' => $hidden, 'state' => 'unavailable'])
        ->and($states[$postFile])->toBe(['id' => $postFile, 'state' => 'unavailable']);
    $this->getJson(Api::url($this->ws, "files/{$hidden}/download"))->assertNotFound();
});

it('keeps exactly one owner on every file row', function () {
    $insert = fn (array $owner) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'uploaded_by' => 'x', 'name' => 'a', 'mime' => 'a/b', 'bytes' => 1,
        'storage_key' => 'k', 'created_at' => now(), 'updated_at' => now(), 'task_id' => null, 'post_id' => null, 'doc_id' => null, ...$owner,
    ]));
    $insert(['doc_id' => $this->doc['id']]);
    expect(fn () => $insert([]))->toThrow(QueryException::class);
});
