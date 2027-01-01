<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Import\Application\Actions\AsanaConnection;
use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Import\Infrastructure\HttpAsanaApi;
use App\Modules\Import\Infrastructure\NullTokenSealer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Api;
use Tests\Support\FakeTokenSealer;

uses(DatabaseTransactions::class);

/*
 * M4.3 (spec 11.1 B, 11.3–11.4, ADR-0010): the token import. Asana is faked at the HTTP level;
 * the token is sealed for the run and gone when it ends; comments keep their authors; attachments
 * come only from Asana's hosts; a 429 waits as told.
 */
const PAT = '2/1209876543210/abcdefghijklmnopqrstuvwxyz';
const ASANA = 'https://app.asana.com/api/1.0';

beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    app()->instance(TokenSealer::class, new FakeTokenSealer);
    $this->waits = [];
    app()->instance(AsanaApi::class, new HttpAsanaApi(app(Factory::class), ASANA, ['app.asana.com', 'asana-user-private-us-east-1.s3.amazonaws.com'], function (int $s) {
        $this->waits[] = $s;
    }));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
});

/** A small Asana: one project, a task with a subtask, a comment by a member and one by an outsider, two attachments. */
function fakeAsana(object $test, array $extra = []): void
{
    $task = fn (string $gid, string $name, array $more = []) => [...['gid' => $gid, 'name' => $name, 'completed' => false, 'num_subtasks' => 0, 'projects' => [['gid' => '1201', 'name' => 'Launch']],
        'memberships' => [['project' => ['gid' => '1201', 'name' => 'Launch'], 'section' => ['name' => 'To do']]], 'assignee' => null, 'followers' => [], 'tags' => [], 'custom_fields' => []], ...$more];
    Http::fake([
        ...$extra,
        'app.asana.com/api/1.0/users/me*' => Http::response(['data' => ['name' => 'Tamás', 'email' => 'owner@example.test', 'workspaces' => [['gid' => '111', 'name' => 'Venture']]]]),
        'app.asana.com/api/1.0/projects?*' => Http::response(['data' => [['gid' => '1201', 'name' => 'Launch', 'archived' => false, 'team' => ['name' => 'Ops']]], 'next_page' => null]),
        'app.asana.com/api/1.0/projects/1201/tasks*' => Http::response(['data' => [$task('1301', 'Hero copy', ['num_subtasks' => 1, 'assignee' => ['gid' => '1401', 'name' => 'Member', 'email' => $test->t['member'].'@example.test']])]]),
        'app.asana.com/api/1.0/projects/1201*' => Http::response(['data' => ['gid' => '1201', 'name' => 'Launch', 'notes' => '', 'team' => ['name' => 'Ops']]]),
        'app.asana.com/api/1.0/tasks/1301/subtasks*' => Http::response(['data' => [$task('1302', 'Draft', ['projects' => [], 'memberships' => []])]]),
        'app.asana.com/api/1.0/tasks/1301/stories*' => Http::response(['data' => [
            ['gid' => 's1', 'resource_subtype' => 'comment_added', 'text' => "Looks good\nShip it", 'created_at' => '2026-03-01T10:00:00.000Z', 'created_by' => ['gid' => '1401', 'name' => 'Member', 'email' => $test->t['member'].'@example.test']],
            ['gid' => 's2', 'resource_subtype' => 'comment_added', 'text' => 'From the agency', 'created_at' => '2026-03-02T10:00:00.000Z', 'created_by' => ['gid' => '1409', 'name' => 'Kata Külső', 'email' => 'kata@agency.test']],
            ['gid' => 's3', 'resource_subtype' => 'assigned', 'text' => 'assigned to you'],
        ]]),
        'app.asana.com/api/1.0/tasks/1302/stories*' => Http::response(['data' => []]),
        'app.asana.com/api/1.0/attachments?parent=1301*' => Http::response(['data' => [['gid' => '1501', 'name' => 'brief.pdf', 'host' => 'asana'], ['gid' => '1502', 'name' => 'Plan', 'host' => 'gdrive', 'view_url' => 'https://docs.google.com/document/d/xyz']]]),
        'app.asana.com/api/1.0/attachments?parent=1302*' => Http::response(['data' => []]),
        'app.asana.com/api/1.0/attachments/1501*' => Http::response(['data' => ['gid' => '1501', 'name' => 'brief.pdf', 'host' => 'asana', 'download_url' => 'https://asana-user-private-us-east-1.s3.amazonaws.com/brief.pdf?sig=1']]),
        'asana-user-private-us-east-1.s3.amazonaws.com/*' => Http::response('%PDF-1.4 brief', 200, ['Content-Length' => '14']),
    ]);
}

function connectAndChoose(object $test): void
{
    $test->postJson(Api::url($test->ws, "imports/{$test->run}/asana/connect"), ['token' => PAT])->assertOk()->assertJsonPath('data.workspaces.0.gid', '111');
    $projects = $test->getJson(Api::url($test->ws, "imports/{$test->run}/asana/projects?workspace=111"))->assertOk()->json('data');
    $test->postJson(Api::url($test->ws, "imports/{$test->run}/asana/projects"), ['workspace' => '111', 'projects' => [['gid' => $projects[0]['gid'], 'name' => $projects[0]['name']]]])->assertStatus(202);
}

function inScope(object $test, Closure $read): mixed
{
    return Api::inScope($test->ws, $test->t['owner'], $read);
}

it('is closed while the token cannot be sealed — no own crypto in its place', function () {
    app()->instance(TokenSealer::class, new NullTokenSealer);
    fakeAsana($this);
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/asana/connect"), ['token' => PAT])->assertStatus(503)->assertJsonPath('code', 'import_api_unavailable');
    Http::assertNothingSent();
    $this->get("/w/{$this->ws['slug']}/import")->assertInertia(fn ($p) => $p->where('asanaAvailable', false));
});

it('keeps the token sealed for the run only: never stored plain, never sent back, never logged', function () {
    Log::spy();
    fakeAsana($this);
    $response = $this->postJson(Api::url($this->ws, "imports/{$this->run}/asana/connect"), ['token' => PAT])->assertOk();
    expect($response->getContent())->not->toContain(PAT);
    $row = inScope($this, fn () => DB::table('import_runs')->where('id', $this->run)->first());
    expect($row->token_sealed)->not->toBeNull()->and(json_encode($row))->not->toContain(PAT)
        ->and(json_encode(inScope($this, fn () => DB::table('audit_logs')->get())))->not->toContain(PAT)
        ->and(json_encode($this->getJson(Api::url($this->ws, "imports/{$this->run}"))->json()))->not->toContain('token_sealed');
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.PAT));
    Log::shouldNotHaveReceived('warning', fn (...$args) => str_contains(json_encode($args) ?: '', PAT));
    Log::shouldNotHaveReceived('info', fn (...$args) => str_contains(json_encode($args) ?: '', PAT));
});

it('refuses a token broken into two lines before anything can log it', function () {
    fakeAsana($this);
    $response = $this->postJson(Api::url($this->ws, "imports/{$this->run}/asana/connect"), ['token' => "2/120987\n6543210/SECRETTOKEN"])->assertUnprocessable();
    expect($response->getContent())->not->toContain('SECRETTOKEN');
    Http::assertNothingSent();
});

it('stores nothing for a token Asana refuses', function () {
    Http::fake(['app.asana.com/*' => Http::response(['errors' => [['message' => 'Not Authorized']]], 401)]);
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/asana/connect"), ['token' => PAT])->assertUnprocessable()->assertJsonPath('code', 'import_token_rejected');
    expect(inScope($this, fn () => DB::table('import_runs')->where('id', $this->run)->value('token_sealed')))->toBeNull();
});

it('brings comments with their authors and attachments, then forgets the token; again, nothing twice', function () {
    fakeAsana($this);
    connectAndChoose($this);
    $file = $this->getJson(Api::url($this->ws, "imports/{$this->run}"))->json('data.files.0');
    expect([$file['status'], $file['name'], $file['counts']['tasks'], $file['counts']['subtasks']])->toBe(['ready', 'Launch', 1, 1]);

    $this->putJson(Api::url($this->ws, "imports/{$this->run}/mapping"), ['people' => ['asana:1401' => ['action' => 'member', 'sub' => $this->t['member']]], 'fields' => []])->assertOk();
    $this->putJson(Api::url($this->ws, "imports/{$this->run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/start"))->assertStatus(202);
    $result = $this->getJson(Api::url($this->ws, "imports/{$this->run}"))->json('data');
    expect($result['status'])->toBe('done')
        ->and(inScope($this, fn () => DB::table('import_runs')->where('id', $this->run)->value('token_sealed')))->toBeNull(); // ADR-0010

    $task = inScope($this, fn () => trim((string) DB::table('external_refs')->where('external_id', '1301')->value('entity_id')));
    $comments = collect($this->getJson(Api::url($this->ws, "tasks/{$task}/timeline"))->assertOk()->json('items'))->where('type', 'comment')->values();
    expect($comments->pluck('author.name')->all())->toContain('Kata Külső')
        ->and($comments->firstWhere('author.name', 'Kata Külső')['imported'])->toBe(['from' => 'asana', 'external' => true])
        ->and($comments->firstWhere('author.sub', $this->t['member'])['imported']['external'])->toBeFalse()
        ->and($comments)->toHaveCount(3); // two comments + the Drive link; the "assigned" story is not a comment
    $stored = inScope($this, fn () => DB::table('files')->where('task_id', $task)->first());
    expect($stored->name)->toBe('brief.pdf')->and($this->storage->get((string) $stored->storage_key))->toBe('%PDF-1.4 brief');

    // The same project again: tasks unchanged, comments and files not repeated.
    $this->run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
    connectAndChoose($this);
    $this->putJson(Api::url($this->ws, "imports/{$this->run}/mapping"), ['people' => [], 'fields' => []])->assertOk();
    $this->putJson(Api::url($this->ws, "imports/{$this->run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/start"))->assertStatus(202);
    expect($this->getJson(Api::url($this->ws, "imports/{$this->run}"))->json('data.report.files.0.created'))->toBe(0)
        ->and(inScope($this, fn () => DB::table('comments')->where('task_id', $task)->count()))->toBe(3)
        ->and(inScope($this, fn () => DB::table('files')->where('task_id', $task)->count()))->toBe(1);
});

it('reports a file Asana refuses, takes one listed twice once, and keeps the link when the token is gone', function () {
    $start = function (): array {
        $this->putJson(Api::url($this->ws, "imports/{$this->run}/mapping"), ['people' => [], 'fields' => []])->assertOk();
        $this->putJson(Api::url($this->ws, "imports/{$this->run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();
        $this->postJson(Api::url($this->ws, "imports/{$this->run}/start"))->assertStatus(202);

        return $this->getJson(Api::url($this->ws, "imports/{$this->run}"))->json('data');
    };
    $file = fn (string $gid, string $name) => ['gid' => $gid, 'name' => $name, 'host' => 'asana', 'view_url' => "https://app.asana.com/0/{$gid}"];
    fakeAsana($this, [
        '*app.asana.com/api/1.0/attachments?parent=1301*' => Http::response(['data' => [$file('1509', 'refused.pdf'), $file('1501', 'brief.pdf'), $file('1501', 'brief.pdf')]]),
        'app.asana.com/api/1.0/attachments/1509*' => Http::response(['errors' => []], 404),
    ]);
    connectAndChoose($this);
    $done = $start();
    expect([$done['status'], $done['report']['files'][0]['attachments'], $done['report']['files'][0]['attachments_failed']])->toBe(['done', 1, 1]);

    $this->run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
    connectAndChoose($this);
    inScope($this, fn () => DB::table('import_runs')->where('id', $this->run)->update(['token_sealed' => null]));
    expect($start()['status'])->toBe('done')
        ->and(json_encode(inScope($this, fn () => DB::table('comments')->get()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->toContain('app.asana.com/0/1509');
});

it('waits as Asana tells on a 429, and never downloads from a host that is not Asana\'s', function () {
    Http::fake([
        'app.asana.com/api/1.0/users/me*' => Http::sequence()->push(['errors' => []], 429, ['Retry-After' => '7'])->push(['data' => ['name' => 'T', 'workspaces' => []]]),
        '*' => Http::response('nope', 200),
    ]);
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/asana/connect"), ['token' => PAT])->assertOk();
    expect($this->waits)->toBe([7]);

    $api = app(AsanaApi::class);
    $token = new SecretToken(PAT);
    foreach (['https://evil.test/x', 'http://app.asana.com/x', 'https://app.asana.com:8443/x', 'https://user@app.asana.com/x', 'file:///etc/passwd'] as $url) {
        expect($api->download($token, $url, 1000))->toBeNull($url);
    }
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.test') || str_starts_with($r->url(), 'http://') || str_contains($r->url(), ':8443'));
});

it('forgets the token when a queued run is cancelled, and when a draft is left alone for a day', function () {
    fakeAsana($this);
    connectAndChoose($this);
    $sealed = fn () => inScope($this, fn () => DB::table('import_runs')->where('id', $this->run)->value('token_sealed'));
    expect($sealed())->not->toBeNull();
    $this->travel(25)->hours();
    // The hourly imports:forget-tokens runs this on the owner connection; the test's rows live in its transaction.
    expect(inScope($this, fn () => app(AsanaConnection::class)->forgetStale(DB::connection())))->toBe(1);
    expect($sealed())->toBeNull();
    $this->travelBack();

    $this->run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
    connectAndChoose($this);
    inScope($this, fn () => DB::table('import_runs')->where('id', $this->run)->update(['status' => 'queued']));
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($sealed())->toBeNull();
});

it('stops a download as soon as it passes the limit, announced or not', function () {
    Http::fake(['asana-user-private-us-east-1.s3.amazonaws.com/*' => Http::response(str_repeat('x', 5000))]);
    expect(app(AsanaApi::class)->download(new SecretToken(PAT), 'https://asana-user-private-us-east-1.s3.amazonaws.com/big?sig=1', 1000))->toBeNull()
        ->and(app(AsanaApi::class)->download(new SecretToken(PAT), 'https://asana-user-private-us-east-1.s3.amazonaws.com/big?sig=1', 10000))->toHaveLength(5000);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 's3.amazonaws.com') && $r->hasHeader('Authorization'));
});

it('lets only owners and admins connect', function () {
    fakeAsana($this);
    $this->actingAs(Api::user($this->t['member']));
    $this->postJson(Api::url($this->ws, "imports/{$this->run}/asana/connect"), ['token' => PAT])->assertForbidden();
    Http::assertNothingSent();
});
