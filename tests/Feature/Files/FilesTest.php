<?php

declare(strict_types=1);

use App\Modules\Files\Application\Actions\PurgeFiles;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Tasks\Application\Actions\PurgeTrash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M2.2 (spec 9, ADR-0006): files on a task. The server never touches the bytes on their way: the
 * browser puts them at a presigned URL; completing checks what arrived; the scan decides what
 * may be downloaded (always as an attachment) and previewed (only clean, re-encoded).
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->scanResult = ScanStatus::Unscanned;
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
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'visibility' => 'private'])->assertCreated()->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'commenter');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
    $this->task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero', 'project_id' => $this->project['id']])->assertCreated()->json('data');
});

function startUpload(object $test, string $name = 'hero.png', string $mime = 'image/png', int $bytes = 10): TestResponse
{
    return $test->withHeaders(Api::key())->postJson(Api::url($test->ws, "tasks/{$test->task['id']}/files"), compact('name', 'mime', 'bytes'));
}

function attach(object $test, ?string $contents = null, string $name = 'notes.txt', string $mime = 'text/plain'): array
{
    $contents ??= 'ten bytes!';
    $id = startUpload($test, $name, $mime, strlen($contents))->assertCreated()->json('data.id');
    $test->storage->arrive(storageKey($test, $id), $contents);
    $test->postJson(Api::url($test->ws, "files/{$id}/complete"))->assertOk();

    return ['id' => $id];
}

function storageKey(object $test, string $id): string
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
}

function files(object $test): array
{
    return $test->getJson(Api::url($test->ws, "tasks/{$test->task['id']}/files"))->assertOk()->json('data');
}

describe('uploading — M2.2', function () {
    it('hands out a presigned PUT for one object whose key holds no file name', function () {
        $response = startUpload($this, 'Árvíztűrő report.pdf', 'application/pdf', 2048)->assertCreated();
        $key = storageKey($this, $response->json('data.id'));

        expect($key)->toBe("{$this->ws['id']}/{$this->task['id']}/{$response->json('data.id')}")
            ->and($response->json('upload.method'))->toBe('PUT')
            ->and($response->json('upload.url'))->not->toContain('report');
    });

    it('keeps a file only once it arrived exactly as announced', function () {
        $id = startUpload($this, 'a.txt', 'text/plain', 10)->assertCreated()->json('data.id');
        $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertStatus(409)->assertJsonPath('code', 'file_not_uploaded');

        $id = startUpload($this, 'b.txt', 'text/plain', 10)->assertCreated()->json('data.id');
        $key = storageKey($this, $id);
        $this->storage->arrive($key, 'far more than ten bytes');
        $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertStatus(409);
        expect($this->storage->exists($key))->toBeFalse()->and(files($this))->toBe([]);
    });

    it('keeps a copy the browser cannot reach: a second PUT after the scan changes nothing', function () {
        $id = startUpload($this, 'c.txt', 'text/plain', 10)->assertCreated()->json('data.id');
        $uploadKey = storageKey($this, $id);
        $this->storage->arrive($uploadKey, 'ten bytes!');
        $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertOk();
        $kept = storageKey($this, $id);
        expect($kept)->not->toBe($uploadKey)->and($kept)->toStartWith($uploadKey.'/')
            ->and($this->storage->exists($uploadKey))->toBeFalse();

        $this->storage->arrive($uploadKey, 'EICAR!!!!!'); // the presigned PUT is still valid
        expect($this->storage->get($kept))->toBe('ten bytes!')->and(storageKey($this, $id))->toBe($kept);
    });

    it('does not hand out a file before its scan finished', function () {
        $file = attach($this);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $file['id'])->update(['scan_status' => 'pending']));
        $this->getJson(Api::url($this->ws, "files/{$file['id']}/download"))->assertStatus(409)->assertJsonPath('code', 'file_scanning');
    });

    it('lets commenters and up attach; a viewer gets 403, a stranger 404', function () {
        $this->actingAs(Api::user($this->t['guest']));
        startUpload($this)->assertForbidden();
        $this->actingAs(Api::user($this->t['member2']));
        startUpload($this)->assertCreated();

        $stranger = Tenancy::sub();
        Tenancy::profile($stranger);
        Tenancy::join($this->ws, $stranger, 'member');
        $this->actingAs(Api::user($stranger));
        startUpload($this)->assertNotFound();
        $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/files"))->assertNotFound();
    });

    it('refuses a blocked type (422), a file over the plan\'s size (402), and one over the quota (402) — nothing existing is touched', function () {
        startUpload($this, 'setup.EXE', 'application/octet-stream')->assertUnprocessable()->assertJsonPath('code', 'file_type_blocked');
        config(['venttask.default_entitlements' => ['file.max_mb' => 1] + config('venttask.default_entitlements')]);
        startUpload($this, 'big.zip', 'application/zip', 2 * 1024 * 1024)->assertStatus(402)->assertJsonPath('code', 'file_too_large');

        $kept = attach($this);
        config(['venttask.default_entitlements' => ['storage.gb' => 0] + config('venttask.default_entitlements')]);
        startUpload($this)->assertStatus(402)->assertJsonPath('code', 'storage_quota_exceeded');
        expect(collect(files($this))->pluck('id')->all())->toBe([$kept['id']]);
    });

    it('lets only the uploader complete their upload', function () {
        $id = startUpload($this, 'a.txt', 'text/plain', 10)->assertCreated()->json('data.id');
        $this->storage->arrive(storageKey($this, $id), 'ten bytes!');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "files/{$id}/complete"))->assertForbidden();
    });
});

describe('scanning, downloading, previews — M2.2', function () {
    it('unscanned (ventSec not reachable): downloadable as an attachment, no preview, tried again later', function () {
        $file = attach($this);
        $line = files($this)[0];
        expect($line['scan_status'])->toBe('unscanned')->and($line['can'])->toBe(['download' => true, 'preview' => false, 'remove' => true]);

        expect($this->getJson(Api::url($this->ws, "files/{$file['id']}/download"))->assertOk()->json('url'))->toContain('disposition=attachment');
        $this->getJson(Api::url($this->ws, "files/{$file['id']}/preview"))->assertNotFound();
    });

    it('clean image: a re-encoded thumbnail without the original\'s metadata', function () {
        $this->scanResult = ScanStatus::Clean;
        $png = (function (): string {
            $img = imagecreatetruecolor(1200, 800);
            ob_start();
            imagepng($img);

            return (string) ob_get_clean();
        })();
        $file = attach($this, $png, 'hero.png', 'image/png');

        expect(files($this)[0]['can']['preview'])->toBeTrue();
        $thumb = $this->storage->get(storageKey($this, $file['id']).'.thumb.jpg');
        expect(getimagesizefromstring($thumb))->toMatchArray([0 => 640, 1 => 427, 'mime' => 'image/jpeg']);
        $this->getJson(Api::url($this->ws, "files/{$file['id']}/preview"))->assertOk();
    });

    it('infected: quarantined, and nobody can download it', function () {
        $this->scanResult = ScanStatus::Infected;
        $file = attach($this, 'X5O!P%@AP', 'eicar.txt');
        $original = "{$this->ws['id']}/{$this->task['id']}/{$file['id']}";

        $quarantined = storageKey($this, $file['id']);
        expect($quarantined)->toStartWith('quarantine/'.$original.'/')->and($this->storage->exists($quarantined))->toBeTrue()
            ->and($this->storage->exists(substr($quarantined, strlen('quarantine/'))))->toBeFalse()->and($this->storage->exists($original))->toBeFalse()
            ->and(files($this)[0]['scan_status'])->toBe('infected')->and(files($this)[0]['can']['download'])->toBeFalse();
        $this->getJson(Api::url($this->ws, "files/{$file['id']}/download"))->assertForbidden()->assertJsonPath('code', 'file_infected');
        app(DrainOutbox::class)->handle(500);
        $told = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'file_infected')->pluck('sub')->sort()->values()->all());
        expect($told)->toBe(collect([$this->t['owner'], $this->t['admin']])->sort()->values()->all()); // the uploader (owner) and the admin
    });

    it('queues the unscanned for another try', function () {
        attach($this);
        $this->artisan('files:rescan')->assertSuccessful();
    });
});

describe('removing — M2.2', function () {
    it('lets the uploader or an editor remove (Undo brings it back); another commenter may not', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $file = attach($this);
        $this->actingAs(Api::user($this->t['owner']));
        $own = attach($this);

        $this->actingAs(Api::user($this->t['member2']));
        $this->deleteJson(Api::url($this->ws, "files/{$own['id']}"))->assertForbidden();
        $token = $this->deleteJson(Api::url($this->ws, "files/{$file['id']}"))->assertOk()->json('undo_token');
        expect(collect(files($this))->pluck('id')->all())->toBe([$own['id']]);
        $this->postJson("/api/v1/undo/{$token}")->assertOk();
        expect(files($this))->toHaveCount(2);

        $this->actingAs(Api::user($this->t['member']));
        $this->deleteJson(Api::url($this->ws, "files/{$own['id']}"))->assertOk();
    });

    it('writes attaching and removing on the task\'s timeline, and counts files on the board', function () {
        $file = attach($this, null, 'brief.pdf', 'application/pdf');
        attach($this);
        $this->deleteJson(Api::url($this->ws, "files/{$file['id']}"))->assertOk();

        $kinds = collect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/timeline"))->json('items'))->where('type', 'activity')->pluck('kind')->all();
        expect($kinds)->toBe(['created', 'file_attached', 'file_attached', 'file_removed']);
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->assertJsonPath('data.0.files', 1);
    });

    it('deletes the bytes of files removed 30 days ago, and of abandoned uploads', function () {
        $file = attach($this);
        $key = storageKey($this, $file['id']);
        $abandoned = startUpload($this)->json('data.id');
        $this->deleteJson(Api::url($this->ws, "files/{$file['id']}"))->assertOk();
        $this->travel(31)->days();

        $purged = Api::inScope($this->ws, $this->t['owner'], fn () => app(PurgeFiles::class)->run(DB::connection(), now()->subDays(30), now()->subDay()));
        expect($purged)->toBe(2)->and($this->storage->exists($key))->toBeFalse()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->whereIn('id', [$file['id'], $abandoned])->count()))->toBe(0);
    });
});

describe('deleted for good — M3 review', function () {
    it('releases the bytes with the rows: one task from the trash, with its subtask\'s files', function () {
        $sub = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Sub', 'parent_id' => $this->task['id']], Api::key())->assertCreated()->json('data');
        $own = storageKey($this, attach($this)['id']);
        $parent = $this->task;
        $this->task = $sub;
        $below = storageKey($this, attach($this)['id']);
        $this->task = $parent;
        $this->deleteJson(Api::url($this->ws, "tasks/{$parent['id']}"))->assertOk();
        expect($this->storage->exists($own))->toBeTrue(); // in the trash it can still come back

        $this->deleteJson(Api::url($this->ws, "trash/tasks/{$parent['id']}"))->assertOk();
        expect($this->storage->exists($own))->toBeFalse()->and($this->storage->exists($below))->toBeFalse();
    });

    it('releases them when the trash is emptied, and when its 30 days are over', function () {
        $first = storageKey($this, attach($this)['id']);
        $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk();
        $this->deleteJson(Api::url($this->ws, 'trash'))->assertOk();
        expect($this->storage->exists($first))->toBeFalse();

        $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Later', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data');
        $second = storageKey($this, attach($this)['id']);
        $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk();
        $this->travel(31)->days();
        app(PurgeTrash::class)->workspace($this->ws['id'], now()->subDays(30));
        expect($this->storage->exists($second))->toBeFalse();
    });
});

it('refuses an upload plainly while no file store is configured (H3)', function () {
    config(['venttask.drivers.file_storage' => 'off']);
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/files"), ['name' => 'a.pdf', 'mime' => 'application/pdf', 'bytes' => 10], Api::key())
        ->assertStatus(503)->assertJsonPath('code', 'files_unavailable');
});

/* M6.0 B10: the attachments list says whether uploads work here, so the panel can say so first. */
it('tells the panel whether uploads are available', function () {
    $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/files"))->assertOk()->assertJsonPath('meta.uploads_available', true);

    config(['venttask.drivers.file_storage' => 'off']);
    $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/files"))->assertOk()->assertJsonPath('meta.uploads_available', false);
});

it('refuses plainly when the s3 driver is on but its config is incomplete', function () {
    config(['venttask.drivers.file_storage' => 's3', 'venttask.files.s3.secret' => null]);
    $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/files"))->assertOk()->assertJsonPath('meta.uploads_available', false);
    startUpload($this)->assertStatus(503)->assertJsonPath('code', 'files_unavailable');
});
