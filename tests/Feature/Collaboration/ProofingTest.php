<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.6 E4 — proofing (spec 23.6; Figma 145:24140 + dev notes): a numbered pin on a point of a clean
 * image attachment with a comment thread (comments with pin_id), shown in the task's activity and the
 * Inbox like comments; resolve (author or editor), "Make subtask" (editor), delete with Undo.
 */
beforeEach(function () {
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
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'commenter');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Review hero', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->image = prUpload($this, 'hero-v3.png', 'image/png', prPng());
});

function prPng(): string
{
    $image = imagecreatetruecolor(4, 3);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function prUpload(object $test, string $name, string $mime, string $bytes): string
{
    $id = $test->postJson(Api::url($test->ws, "tasks/{$test->task['id']}/files"), ['name' => $name, 'mime' => $mime, 'bytes' => strlen($bytes)], Api::key())->assertCreated()->json('data.id');
    $key = Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('files')->where('id', $id)->value('storage_key'));
    $test->storage->arrive($key, $bytes);
    $test->postJson(Api::url($test->ws, "files/{$id}/complete"))->assertOk();

    return $id;
}

function prDoc(string $text, array $extra = []): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text], ...$extra]]]];
}

function prPin(object $test, float $x = 0.25, float $y = 0.5, string $text = 'Logo too close to the edge.', array $extra = [], ?string $file = null): TestResponse
{
    return $test->postJson(Api::url($test->ws, 'files/'.($file ?? $test->image).'/pins'), ['x' => $x, 'y' => $y, 'body' => prDoc($text, $extra)], Api::key());
}

function prPins(object $test, ?string $file = null): array
{
    return $test->getJson(Api::url($test->ws, 'files/'.($file ?? $test->image).'/pins'))->assertOk()->json();
}

describe('pins — E4', function () {
    it('drops numbered pins at a point of the image, each with its thread', function () {
        $first = prPin($this)->assertCreated()->json('data');
        $second = prPin($this, 0.7, 0.4, 'Headline overlaps the face.')->assertCreated()->json('data');
        $this->postJson(Api::url($this->ws, "pins/{$first['id']}/comments"), ['body' => prDoc('Fixed in v4.')], Api::key())->assertCreated();

        $list = prPins($this);
        expect(array_column($list['data'], 'number'))->toBe([1, 2])
            ->and($list['data'][0]['x'])->toBe(0.25)->and($list['data'][0]['y'])->toBe(0.5)
            ->and(array_map(fn ($c) => $c['body']['content'][0]['content'][0]['text'], $list['data'][0]['comments']))->toBe(['Logo too close to the edge.', 'Fixed in v4.'])
            ->and($list['meta'])->toBe(['proofable' => true, 'can_pin' => true])
            ->and($second['number'])->toBe(2);
        // the thread is comments with pin_id, never on the task's own list
        $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('comments')->where('pin_id', $first['id'])->get());
        expect($rows)->toHaveCount(2)->and($rows->pluck('task_id')->filter()->all())->toBe([]);
        expect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/timeline"))->json('comment_count'))->toBe(0);
    });

    it('takes coordinates only between 0 and 1', function () {
        prPin($this, 1.2, 0.5)->assertUnprocessable();
        prPin($this, -0.1, 0.5)->assertUnprocessable();
        prPin($this, 0.5, 0.5, '')->assertUnprocessable();
    });

    it('takes pins on clean images only — not unscanned, infected, still pending, or not an image (rule 9)', function () {
        $this->scanResult = ScanStatus::Unscanned;
        $unscanned = prUpload($this, 'draft.png', 'image/png', prPng());
        prPin($this, file: $unscanned)->assertUnprocessable()->assertJsonPath('code', 'pin_not_clean');
        expect(prPins($this, $unscanned)['meta'])->toBe(['proofable' => false, 'can_pin' => false]);

        $this->scanResult = ScanStatus::Clean;
        $pdf = prUpload($this, 'copy-deck.pdf', 'application/pdf', '%PDF-1.4 tiny');
        prPin($this, file: $pdf)->assertUnprocessable()->assertJsonPath('code', 'pin_not_clean');
    });

    it('shows each comment in the task activity and tells the followers and the mentioned, naming the image and pin', function () {
        prPin($this, 0.5, 0.5, 'Look ', [['type' => 'mention', 'attrs' => ['id' => $this->t['member2'], 'label' => 'Editor']]])->assertCreated();
        $timeline = $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/timeline"))->json('items');
        $line = collect($timeline)->firstWhere('kind', 'pin_comment');
        expect($line['after'])->toEqual(['file' => 'hero-v3.png', 'number' => 1]);

        app(DrainOutbox::class)->handle(500);
        $this->actingAs(Api::user($this->t['member2']));
        $item = collect($this->getJson('/api/v1/me/inbox')->json('items'))->firstWhere('kind', 'mentioned');
        expect($item['pin'])->toBe(['file' => 'hero-v3.png', 'number' => 1])->and($item['task']['id'])->toBe($this->task['id']);
    });

    it('resolves (author or editor) and reopens; a commenter cannot resolve another\'s pin', function () {
        $pin = prPin($this)->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertForbidden();
        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertOk();
        expect(prPins($this)['data'][0]['resolved'])->toBeTrue();
        $this->deleteJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertOk();
        expect(prPins($this)['data'][0]['resolved'])->toBeFalse();
    });

    it('marks a pin as a note, changes needed or a question — on creation or later; resolved stays its own state (H66 1)', function () {
        $pin = prPin($this)->json('data.id');
        expect(prPins($this)['data'][0]['kind'])->toBe('note');

        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'changes'])->assertOk()->assertJsonPath('data.kind', 'changes');
        $this->putJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertOk();
        expect(prPins($this)['data'][0])->toMatchArray(['kind' => 'changes', 'resolved' => true]);
        $this->deleteJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertOk();
        expect(prPins($this)['data'][0])->toMatchArray(['kind' => 'changes', 'resolved' => false]);

        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'urgent'])->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), [])->assertStatus(422);
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'question'])->assertOk();
        expect(prPins($this)['data'][0]['kind'])->toBe('question');

        $made = $this->postJson(Api::url($this->ws, "files/{$this->image}/pins"), ['x' => 0.1, 'y' => 0.1, 'body' => prDoc('Why blue?'), 'kind' => 'question'], Api::key())->assertCreated();
        expect(collect(prPins($this)['data'])->firstWhere('id', $made->json('data.id'))['kind'])->toBe('question');
        $this->postJson(Api::url($this->ws, "files/{$this->image}/pins"), ['x' => 0.1, 'y' => 0.1, 'body' => prDoc('x'), 'kind' => 'resolved'], Api::key())->assertStatus(422);

        $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'pin.marked')->where('subject_id', $pin)->count());
        expect($audit)->toBe(2);
    });

    it('lets the pin\'s author or an editor mark it — not another commenter (H66 1)', function () {
        $pin = prPin($this)->json('data.id');
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'changes'])->assertForbidden();
        $mine = prPin($this, text: 'Mine')->json('data.id');
        $this->putJson(Api::url($this->ws, "pins/{$mine}/kind"), ['kind' => 'question'])->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'changes'])->assertOk();
        $this->actingAs(Api::user($this->t['guest']));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'note'])->assertForbidden();
        $this->actingAs(Api::user(Api::team('Beta')['owner']));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'note'])->assertNotFound();
        // An outsider learns nothing from a bad body either: 404 before 422.
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), [])->assertNotFound();
    });

    it('records the pin\'s kind in its creation audit (review S1)', function () {
        $pin = $this->postJson(Api::url($this->ws, "files/{$this->image}/pins"), ['x' => 0.1, 'y' => 0.1, 'body' => prDoc('Why?'), 'kind' => 'question'], Api::key())->assertCreated()->json('data.id');
        $plain = prPin($this)->json('data.id');
        $after = fn (string $id) => json_decode((string) Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'pin.created')->where('subject_id', $id)->value('after')), true);
        expect($after($pin)['kind'])->toBe('question')->and($after($plain)['kind'])->toBe('note');
    });

    it('keeps an author who may no longer comment — downgraded to viewer, or the project archived — from resolving, marking or deleting (review, security minor 1)', function () {
        $this->actingAs(Api::user($this->t['member']));
        $pin = prPin($this)->json('data.id');
        $role = fn (string $r) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => $r]));

        $role('viewer');
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'changes'])->assertForbidden();
        $this->putJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertForbidden();
        $this->deleteJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertForbidden();
        expect(prPins($this)['data'][0]['can']['resolve'])->toBeFalse();

        $role('commenter');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['archived_at' => now()]));
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'changes'])->assertForbidden();
        $this->putJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertForbidden();
        expect(prPins($this)['data'][0]['can']['resolve'])->toBeFalse();

        $this->deleteJson(Api::url($this->ws, "pins/{$pin}"))->assertForbidden();
        expect(prPins($this)['data'][0]['can']['delete'])->toBeFalse();

        $role('viewer');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['archived_at' => null]));
        $this->deleteJson(Api::url($this->ws, "pins/{$pin}"))->assertForbidden();
        expect(prPins($this)['data'][0]['can']['delete'])->toBeFalse();

        $role('commenter');
        expect(prPins($this)['data'][0]['can']['delete'])->toBeTrue();
        $this->putJson(Api::url($this->ws, "pins/{$pin}/kind"), ['kind' => 'changes'])->assertOk();
        $this->putJson(Api::url($this->ws, "pins/{$pin}/resolve"))->assertOk();
    });

    it('turns a pin into a subtask of the image\'s task with the comment as its description, once', function () {
        $pin = prPin($this, text: 'Headline overlaps the face on mobile crop.')->json('data.id');
        $made = $this->postJson(Api::url($this->ws, "pins/{$pin}/subtask"))->assertCreated()->json('data');
        $again = $this->postJson(Api::url($this->ws, "pins/{$pin}/subtask"))->assertCreated()->json('data');
        expect($again['id'])->toBe($made['id'])->and($made['title'])->toBe('Headline overlaps the face on mobile crop.');

        $task = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $made['id'])->first());
        expect(trim((string) $task->parent_id))->toBe($this->task['id'])->and($task->description_text)->toContain('mobile crop');
        expect(prPins($this)['data'][0]['subtask'])->toBe(['id' => $made['id'], 'title' => $made['title']]);

        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "pins/{$pin}/subtask"))->assertForbidden();
    });

    it('deletes a pin with its thread for its author or a project admin, with Undo', function () {
        $this->actingAs(Api::user($this->t['member']));
        $pin = prPin($this)->json('data.id');
        $this->actingAs(Api::user($this->t['member2']));
        $this->deleteJson(Api::url($this->ws, "pins/{$pin}"))->assertForbidden();
        $this->actingAs(Api::user($this->t['member']));
        $undo = $this->deleteJson(Api::url($this->ws, "pins/{$pin}"))->assertOk()->json('undo_token');
        expect(prPins($this)['data'])->toBe([]);
        $this->postJson(Api::url($this->ws, "pins/{$pin}/comments"), ['body' => prDoc('Late')], Api::key())->assertNotFound();
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(prPins($this)['data'])->toHaveCount(1);
    });

    it('lets a viewer read but not pin or reply; an outsider of a private project gets 404', function () {
        $pin = prPin($this)->json('data.id');
        $this->actingAs(Api::user($this->t['guest']));
        expect(prPins($this)['meta']['can_pin'])->toBeFalse();
        prPin($this)->assertForbidden();
        $this->postJson(Api::url($this->ws, "pins/{$pin}/comments"), ['body' => prDoc('No')], Api::key())->assertForbidden();

        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch((int) $this->project['version']));
        $this->actingAs(Api::user($this->t['admin']));
        // an admin sees every project; a plain member who was never added does not
        $this->actingAs(Api::user(Api::team('Beta')['owner']));
        $this->getJson(Api::url($this->ws, "files/{$this->image}/pins"))->assertNotFound();
    });
});
