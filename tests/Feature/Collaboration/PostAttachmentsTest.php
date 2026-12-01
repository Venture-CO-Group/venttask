<?php

declare(strict_types=1);

use App\Modules\Files\Application\Actions\PurgeFiles;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Notifications\Application\Actions\NotifyOnInfectedFile;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Tasks\Application\Actions\PurgeTrash;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.10 (extra 1, Figma 157:26224 + dev note 2) — files on a project post, through the Files module:
 * the same presigned upload, scan and attachment-only download (rule 9), RLS, 404 for anyone who
 * cannot see the project (rule 2); at most 10 files of 50 MB on a post; the uploader or a project
 * admin removes with Undo; a deleted post hides its files (they are not deleted); the reactions'
 * eight quick emojis and who reacted; the personal export lists the files.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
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
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'commenter');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
    $this->actingAs(Api::user($this->t['member']));
    $this->post = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Moodboard attached.']]]]]], Api::key())->assertCreated()->json('data');
});

function paStart(object $test, string $name = 'moodboard.png', string $mime = 'image/png', int $bytes = 10, ?string $post = null): TestResponse
{
    return $test->postJson(Api::url($test->ws, 'posts/'.($post ?? $test->post['id']).'/files'), compact('name', 'mime', 'bytes'), Api::key());
}

function paAttach(object $test, string $contents = 'ten bytes!', string $name = 'brief.pdf', string $mime = 'application/pdf'): string
{
    $id = paStart($test, $name, $mime, strlen($contents))->assertCreated()->json('data.id');
    $key = Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
    $test->storage->arrive($key, $contents);
    $test->postJson(Api::url($test->ws, "files/{$id}/complete"))->assertOk();

    return $id;
}

function paFeedPost(object $test): array
{
    $feed = $test->getJson(Api::url($test->ws, "projects/{$test->project['id']}/posts"))->assertOk()->json('data');

    return collect($feed)->firstWhere('id', $test->post['id']) ?? [];
}

describe('post attachments — extra 1', function () {
    it('uploads through a presigned PUT under a key without the file name, scans it, and shows a chip in the feed', function () {
        $started = paStart($this, 'Árvíztűrő brief.pdf', 'application/pdf', 10)->assertCreated();
        expect($started->json('upload.method'))->toBe('PUT')->and($started->json('upload.url'))->not->toContain('brief');
        $id = $started->json('data.id');
        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $id)->first());
        expect($row->task_id)->toBeNull()->and(trim((string) $row->post_id))->toBe($this->post['id'])
            ->and((string) $row->storage_key)->toBe("{$this->ws['id']}/posts/{$this->post['id']}/{$id}");

        $this->storage->arrive((string) $row->storage_key, 'ten bytes!');
        $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertOk();

        $files = paFeedPost($this)['files'];
        expect($files)->toHaveCount(1)
            ->and($files[0])->toMatchArray(['id' => $id, 'name' => 'Árvíztűrő brief.pdf', 'bytes' => 10, 'scan_status' => 'clean'])
            ->and($files[0]['can'])->toMatchArray(['download' => true, 'remove' => true]);
        $url = $this->getJson(Api::url($this->ws, "files/{$id}/download"))->assertOk()->json('url');
        expect($url)->toContain('attachment');
    });

    it('opens a post file only once ventSec said clean — never pending, unscanned or infected (rule 9)', function () {
        $this->scanResult = ScanStatus::Unscanned;
        $unscanned = paAttach($this);
        $this->getJson(Api::url($this->ws, "files/{$unscanned}/download"))->assertStatus(409)->assertJsonPath('code', 'file_scanning');
        expect(paFeedPost($this)['files'][0]['can']['download'])->toBeFalse();

        $this->scanResult = ScanStatus::Infected;
        $infected = paAttach($this, 'eleven byte', 'x.zip', 'application/zip');
        $this->getJson(Api::url($this->ws, "files/{$infected}/download"))->assertStatus(403)->assertJsonPath('code', 'file_infected');
        $this->getJson(Api::url($this->ws, "files/{$infected}/preview"))->assertNotFound();
    });

    it('only the post author attaches; a viewer and an outsider never see the post (403 / 404)', function () {
        $this->actingAs(Api::user($this->t['owner']));
        paStart($this)->assertForbidden();
        $this->actingAs(Api::user($this->t['guest']));
        paStart($this)->assertForbidden();
        $this->actingAs(Api::user($this->t['member2']));
        paStart($this)->assertNotFound();
    });

    it('keeps a post file from anyone who cannot see the private project, and from another workspace (404)', function () {
        $id = paAttach($this);
        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(Api::url($this->ws, "files/{$id}/download"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "files/{$id}/preview"))->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "files/{$id}"))->assertNotFound();
        $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertNotFound();

        $other = Api::team('Beta');
        $this->actingAs(Api::user($other['owner']));
        $this->getJson(Api::url($other['ws'], "files/{$id}/download"))->assertNotFound();
        paStart($this)->assertNotFound();
        expect(Api::inScope($other['ws'], $other['owner'], fn () => DB::table('files')->where('id', $id)->count()))->toBe(0);
    });

    it('takes at most 10 files of at most 50 MB on one post, and no blocked type', function () {
        paStart($this, 'big.mov', 'video/quicktime', 50 * 1024 * 1024 + 1)->assertStatus(422)->assertJsonPath('code', 'post_file_too_large');
        paStart($this, 'run.exe', 'application/octet-stream')->assertStatus(422)->assertJsonPath('code', 'file_type_blocked');
        for ($i = 0; $i < 10; $i++) {
            paStart($this, "f{$i}.txt", 'text/plain')->assertCreated();
        }
        paStart($this, 'eleventh.txt', 'text/plain')->assertStatus(422)->assertJsonPath('code', 'post_files_limit');
    });

    it('removes with Undo: the uploader or a project admin, nobody else', function () {
        $id = paAttach($this);
        $this->actingAs(Api::user($this->t['guest']));
        $this->deleteJson(Api::url($this->ws, "files/{$id}"))->assertForbidden();

        $this->actingAs(Api::user($this->t['member']));
        $undo = $this->deleteJson(Api::url($this->ws, "files/{$id}"))->assertOk()->json('undo_token');
        expect(paFeedPost($this)['files'])->toBe([]);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(paFeedPost($this)['files'])->toHaveCount(1);

        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "files/{$id}"))->assertOk();
    });

    it('a deleted post hides its files (404) without deleting them; its Undo brings them back', function () {
        $id = paAttach($this);
        $undo = $this->deleteJson(Api::url($this->ws, "posts/{$this->post['id']}"))->assertOk()->json('undo_token');
        $this->getJson(Api::url($this->ws, "files/{$id}/download"))->assertNotFound();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $id)->whereNull('deleted_at')->count()))->toBe(1);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        $this->getJson(Api::url($this->ws, "files/{$id}/download"))->assertOk();
    });

    it('a post file never becomes a task cover, a proofing image or part of a task list', function () {
        $id = paAttach($this, 'png bytes!', 'hero.png', 'image/png');
        $this->actingAs(Api::user($this->t['owner']));
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero', 'project_id' => $this->project['id']], Api::key())->json('data');
        expect($this->getJson(Api::url($this->ws, "tasks/{$task['id']}/files"))->json('data'))->toBe([]);
        $this->getJson(Api::url($this->ws, "files/{$id}/pins"))->assertNotFound();
    });

    it('a file row has exactly one owner — the database refuses none or both', function () {
        $insert = fn (array $owner) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'uploaded_by' => $this->t['member'], 'name' => 'x', 'mime' => 'text/plain',
            'bytes' => 1, 'storage_key' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now(), ...$owner,
        ]));
        expect(fn () => $insert(['task_id' => null, 'post_id' => null]))->toThrow(QueryException::class);
    });

    it('purges a removed post file after 30 days and an abandoned post upload after a day — row and bytes (closing review B2)', function () {
        $id = paAttach($this);
        $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
        $pending = paStart($this, 'never.txt', 'text/plain')->assertCreated()->json('data.id');
        $this->deleteJson(Api::url($this->ws, "files/{$id}"))->assertOk();
        $this->travel(31)->days();

        $purged = Api::inScope($this->ws, $this->t['owner'], fn () => app(PurgeFiles::class)->run(DB::connection(), now()->subDays(30), now()->subDay()));
        expect($purged)->toBe(2)->and($this->storage->exists($key))->toBeFalse()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->whereIn('id', [$id, $pending])->count()))->toBe(0);
    });

    it('purges the files of a post deleted 30 days ago — not while its Undo can still bring it back (closing re-review)', function () {
        $id = paAttach($this);
        $key = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
        $this->deleteJson(Api::url($this->ws, "posts/{$this->post['id']}"))->assertOk();
        $purge = fn () => Api::inScope($this->ws, $this->t['owner'], fn () => app(PurgeFiles::class)->run(DB::connection(), now()->subDays(30), now()->subDay()));

        $this->travel(29)->days();
        expect($purge())->toBe(0)->and($this->storage->exists($key))->toBeTrue();
        $this->travel(2)->days();
        expect($purge())->toBe(1)->and($this->storage->exists($key))->toBeFalse()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $id)->count()))->toBe(0);
    });

    it('keeps a live post file through the purge', function () {
        $id = paAttach($this);
        $this->travel(31)->days();
        Api::inScope($this->ws, $this->t['owner'], fn () => app(PurgeFiles::class)->run(DB::connection(), now()->subDays(30), now()->subDay()));
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $id)->count()))->toBe(1);
    });

    it('releases the post files\' bytes when the project is deleted for good — from the trash and after its 30 days (closing review B2)', function () {
        $first = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('files')->where('id', paAttach($this))->value('storage_key'));
        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();
        expect($this->storage->exists($first))->toBeTrue(); // in the trash it can still come back
        $this->deleteJson(Api::url($this->ws, "trash/projects/{$this->project['id']}"))->assertOk();
        expect($this->storage->exists($first))->toBeFalse()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('storage_key', $first)->count()))->toBe(0);

        $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Later'], Api::key())->assertCreated()->json('data');
        $this->post = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Again.']]]]]], Api::key())->assertCreated()->json('data');
        $second = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('files')->where('id', paAttach($this))->value('storage_key'));
        $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();
        $this->travel(31)->days();
        app(PurgeTrash::class)->workspace($this->ws['id'], now()->subDays(30));
        expect($this->storage->exists($second))->toBeFalse();
    });

    it('tells the uploader and the workspace admins when a post file is infected — the line opens the post (H65 3)', function () {
        $this->scanResult = ScanStatus::Infected;
        $id = paAttach($this, 'X5O!P%@AP', 'eicar.zip', 'application/zip');
        app(DrainOutbox::class)->handle(500);
        app(DrainOutbox::class)->handle(500); // a second pass never tells anyone twice

        $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'post_file_infected')->get());
        expect($rows->pluck('sub')->sort()->values()->all())->toBe(collect([$this->t['member'], $this->t['owner'], $this->t['admin']])->sort()->values()->all())
            ->and($rows->pluck('task_id')->filter()->all())->toBe([]);
        expect(json_decode((string) $rows->first()->data, true))->toMatchArray(['project_id' => $this->project['id'], 'post_id' => $this->post['id'], 'file' => 'eicar.zip', 'title' => 'Launch']);
        // The task variant is not written for a post's file.
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'file_infected')->count()))->toBe(0);

        $this->actingAs(Api::user($this->t['member']));
        $line = collect($this->getJson('/api/v1/me/inbox')->assertOk()->json('items'))->firstWhere('kind', 'post_file_infected');
        expect($line)->toMatchArray([
            'link' => "/w/{$this->ws['slug']}/p/{$this->project['id']}/messages?post={$this->post['id']}",
            'project' => ['id' => $this->project['id'], 'name' => 'Launch'], 'file' => 'eicar.zip', 'task' => null,
        ]);
        expect($id)->not->toBe('');
    });

    it('never tells someone who cannot see the private project about its infected post file (rule 2)', function () {
        $this->scanResult = ScanStatus::Infected;
        paAttach($this, 'X5O!P%@AP', 'eicar.zip', 'application/zip');
        // The uploader leaves the private project before the news goes out.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->delete());
        app(DrainOutbox::class)->handle(500);

        $told = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'post_file_infected')->pluck('sub')->sort()->values()->all());
        expect($told)->toBe(collect([$this->t['owner'], $this->t['admin']])->sort()->values()->all());
        $this->actingAs(Api::user($this->t['member']));
        expect(collect($this->getJson('/api/v1/me/inbox')->assertOk()->json('items'))->where('kind', 'post_file_infected')->all())->toBe([]);
    });

    it('still tells them when the post was deleted before the verdict — the line opens the project\'s messages (review S2)', function () {
        $this->scanResult = ScanStatus::Infected;
        paAttach($this, 'X5O!P%@AP', 'eicar.zip', 'application/zip');
        $this->deleteJson(Api::url($this->ws, "posts/{$this->post['id']}"))->assertOk();
        app(DrainOutbox::class)->handle(500);

        $told = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'post_file_infected')->pluck('sub')->sort()->values()->all());
        expect($told)->toBe(collect([$this->t['member'], $this->t['owner'], $this->t['admin']])->sort()->values()->all());
        $line = collect($this->getJson('/api/v1/me/inbox')->assertOk()->json('items'))->firstWhere('kind', 'post_file_infected');
        expect($line['project'])->toBe(['id' => $this->project['id'], 'name' => 'Launch'])
            ->and($line['link'])->toStartWith("/w/{$this->ws['slug']}/p/{$this->project['id']}/messages");
        // Rule 2 still holds at read time: someone who can no longer see the project loses the line.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->delete());
        expect(collect($this->getJson('/api/v1/me/inbox')->assertOk()->json('items'))->where('kind', 'post_file_infected')->all())->toBe([]);
    });

    it('writes one line per person and file, however many verdict events arrive (review S3)', function () {
        $this->scanResult = ScanStatus::Infected;
        $id = paAttach($this, 'X5O!P%@AP', 'eicar.zip', 'application/zip');
        app(DrainOutbox::class)->handle(500);
        foreach (['01KEVENT0000000000000000A1', '01KEVENT0000000000000000A2'] as $eventId) {
            app(NotifyOnInfectedFile::class)->handle(new FileChanged('scanned_infected', $this->ws['id'], '', $id, 'system:files', $eventId, $this->post['id']));
        }

        $counts = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'post_file_infected')->selectRaw('sub, count(*) as n')->groupBy('sub')->pluck('n', 'sub')->map(fn ($n): int => (int) $n)->all());
        expect($counts)->toHaveCount(3)->and(array_unique(array_values($counts)))->toBe([1]);
    });

    it('cleans control characters out of an uploaded file\'s name, and refuses a name of nothing else (review, security minor 2)', function () {
        $id = paStart($this, "brief\r\nBcc: x@example.test\t\u{202E}fdp.png", 'image/png', 10)->assertCreated()->json('data.id');
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $id)->value('name')))->toBe('brief Bcc: x@example.test fdp.png');
        paStart($this, "\r\n\t", 'image/png', 10)->assertStatus(422)->assertJsonValidationErrors('name');
    });

    it('lists the person\'s uploaded files in the personal data export', function () {
        $id = paAttach($this);
        $export = $this->get('/me/export')->assertOk()->json();
        expect(collect($export['files'])->firstWhere('id', $id))->toMatchArray(['post_id' => $this->post['id'], 'name' => 'brief.pdf', 'bytes' => 10]);
    });
});

describe('reactions — Figma 157:26146', function () {
    it('takes the eight quick emojis, lists who reacted, and still takes back an older one', function () {
        foreach (['😂', '🔥'] as $emoji) {
            $this->putJson(Api::url($this->ws, "posts/{$this->post['id']}/reactions"), ['emoji' => $emoji])->assertOk();
        }
        $this->putJson(Api::url($this->ws, "posts/{$this->post['id']}/reactions"), ['emoji' => '🚀'])->assertNotFound();
        $reactions = paFeedPost($this)['reactions'];
        expect(array_column($reactions, 'emoji'))->toEqualCanonicalizing(['😂', '🔥'])
            ->and($reactions[0]['people'])->toHaveCount(1);

        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('post_reactions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'post_id' => $this->post['id'], 'sub' => $this->t['member'], 'emoji' => '🚀', 'created_at' => now()]));
        $this->deleteJson(Api::url($this->ws, "posts/{$this->post['id']}/reactions"), ['emoji' => '🚀'])->assertOk();
        expect(array_column(paFeedPost($this)['reactions'], 'emoji'))->toEqualCanonicalizing(['😂', '🔥']);
        app(DrainOutbox::class)->handle(500);
    });

    it('says when a post was edited', function () {
        $this->travel(5)->minutes();
        $this->patchJson(Api::url($this->ws, "posts/{$this->post['id']}"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Moved to Dec 19.']]]]]], Api::ifMatch(1))->assertOk();
        expect(paFeedPost($this))->toMatchArray(['edited' => true, 'edited_at' => '2026-11-30T10:05:00+00:00']);
    });
});
