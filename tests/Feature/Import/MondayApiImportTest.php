<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Import\Application\Actions\AsanaConnection;
use App\Modules\Import\Application\Actions\ForgetErasedHandOvers;
use App\Modules\Import\Application\Actions\MondayConnection;
use App\Modules\Import\Application\Jobs\FetchMondayBoard;
use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Import\Infrastructure\NullMondayApi;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Api;
use Tests\Support\FakeMonday;
use Tests\Support\FakeTokenSealer;

uses(DatabaseTransactions::class);

/*
 * M8.1.2 (ADR-0028): boards through the monday.com API. Faked at the HTTP level; the token is sealed
 * for the run and gone when it ends, goes only to monday's API host, and never with a download.
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    app()->instance(TokenSealer::class, new FakeTokenSealer);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->monday = new FakeMonday($this->t['member'].'@example.test');
    app()->instance(MondayApi::class, $this->monday->api());
    $this->monday->start();
    $this->actingAs(Api::user($this->t['owner']));
    $this->newRun = fn (): string => $this->run = $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->json('data.id');
    ($this->newRun)();
    $this->url = fn (string $path = ''): string => Api::url($this->ws, "imports/{$this->run}{$path}");
    $this->db = fn (Closure $read): mixed => Api::inScope($this->ws, $this->t['owner'], $read);
    $this->connect = fn () => $this->postJson(($this->url)('/monday/connect'), ['token' => FakeMonday::TOKEN]);
    $this->choose = fn () => $this->postJson(($this->url)('/monday/boards'), ['boards' => [['id' => '9001', 'name' => 'Launch']]]);
    $this->sealed = fn () => ($this->db)(fn () => DB::table('import_runs')->where('id', $this->run)->value('token_sealed'));
    $this->start = function (array $people = []): array {
        $this->putJson(($this->url)('/mapping'), ['people' => $people, 'fields' => []])->assertOk();
        $this->putJson(($this->url)('/options'), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();
        $this->postJson(($this->url)('/start'))->assertStatus(202);

        return $this->getJson(($this->url)())->json('data');
    };
    $this->task = fn (string $id): object => ($this->db)(fn () => DB::table('tasks')->where('id', DB::table('external_refs')->where('source', 'monday')->where('entity_type', 'task')->where('external_id', $id)->value('entity_id'))->first());
});

it('is closed while the switch is off or the token cannot be sealed', function () {
    app()->instance(MondayApi::class, new NullMondayApi);
    ($this->connect)()->assertStatus(503)->assertJsonPath('code', 'import_api_unavailable');
    expect(($this->sealed)())->toBeNull()->and(app(MondayConnection::class)->available())->toBeFalse();
    Http::assertNothingSent();
});

it('is off by default', function () {
    app()->forgetInstance(MondayApi::class);
    expect(config('venttask.drivers.monday_api'))->toBe('null')->and(app(MondayApi::class))->toBeInstanceOf(NullMondayApi::class);
});

it('keeps the token sealed for the run only: never stored plain, never sent back, never logged', function () {
    Log::spy();
    $response = ($this->connect)()->assertOk()->assertJsonPath('data.account', 'Venture');
    expect($response->getContent())->not->toContain(FakeMonday::TOKEN)->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $row = ($this->db)(fn () => DB::table('import_runs')->where('id', $this->run)->first());
    expect($row->token_sealed)->not->toBeNull()->and($row->api_provider)->toBe('monday')->and(json_encode($row))->not->toContain(FakeMonday::TOKEN)
        ->and(json_encode(($this->db)(fn () => DB::table('audit_logs')->get())))->not->toContain(FakeMonday::TOKEN)
        ->and(json_encode($this->getJson(($this->url)())->json()))->not->toContain('token_sealed');
    Http::assertSent(fn (Request $r) => $r->url() === FakeMonday::URL && $r->hasHeader('Authorization', FakeMonday::TOKEN) && $r->hasHeader('API-Version', '2026-10'));
    foreach (['warning', 'info', 'error'] as $level) {
        Log::shouldNotHaveReceived($level, fn (...$args) => str_contains(json_encode($args) ?: '', FakeMonday::TOKEN));
    }
});

it('stores nothing for a token monday refuses, or one that is not a token', function () {
    $this->monday->first['Me'] = [Http::response(['errors' => [['message' => 'Not Authenticated']]], 401)];
    ($this->connect)()->assertUnprocessable()->assertJsonPath('code', 'import_monday_token_rejected');
    expect(($this->sealed)())->toBeNull();
    $this->postJson(($this->url)('/monday/connect'), ['token' => "abcdefghijkl\r\nX-Evil: 1"])->assertUnprocessable();
    expect($this->monday->asked)->toBe(['Me']);
});

it('offers the boards, without the ones monday keeps for subitems', function () {
    ($this->connect)()->assertOk();
    $this->getJson(($this->url)('/monday/boards'))->assertOk()->assertExactJson(['data' => [['id' => '9001', 'name' => 'Launch', 'workspace' => 'Ops']]]);
});

it('brings a board: items, subitems, people, dates, fields, dependencies, comments and files; again, nothing twice', function () {
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    $file = $this->getJson(($this->url)())->json('data.files.0');
    expect([$file['status'], $file['name'], $file['counts']['tasks'], $file['counts']['subtasks'], $file['counts']['completed']])->toBe(['ready', 'Launch', 2, 1, 2]);

    $people = ['monday:71' => ['action' => 'member', 'sub' => $this->t['member']]];
    $done = ($this->start)($people);
    expect($done['status'])->toBe('done')->and(($this->sealed)())->toBeNull() // ADR-0010
        ->and(collect($done['report']['warnings'])->pluck('count', 'code')->all())->toMatchArray(['teams_unread' => 1]);

    $hero = ($this->task)('501');
    $audit = ($this->task)('502');
    $draft = ($this->task)('503');
    expect([$hero->title, $hero->assignee_sub, substr((string) $hero->start_on, 0, 10), substr((string) $hero->due_on, 0, 10), $hero->completed_at])->toBe(['Hero copy', $this->t['member'], '2026-03-01', '2026-03-05', null])
        ->and((string) $hero->created_at)->toStartWith('2026-02-01 08:00')
        ->and((string) $audit->completed_at)->toStartWith('2026-02-20 08:00') // "Shipped" is a done label there
        ->and(trim((string) $draft->parent_id))->toBe(trim((string) $hero->id))->and($draft->completed_at)->not->toBeNull()
        ->and(($this->db)(fn () => trim((string) DB::table('task_dependencies')->where('task_id', $hero->id)->value('blocker_id'))))->toBe(trim((string) $audit->id))
        ->and(($this->db)(fn () => DB::table('sections')->where('project_id', $done['report']['files'][0]['project_id'])->pluck('name')->all()))->toContain('To do', 'Empty group')
        ->and(($this->db)(fn () => DB::table('projects')->where('id', $done['report']['files'][0]['project_id'])->value('name')))->toBe('Launch');

    $fields = ($this->db)(fn () => DB::table('custom_fields')->where('project_id', $done['report']['files'][0]['project_id'])->pluck('type', 'name')->all());
    expect($fields)->toMatchArray(['Status' => 'select', 'Priority' => 'select', 'Budget' => 'number', 'Channels' => 'multi_select', 'Approved' => 'checkbox', 'Client' => 'text'])
        ->and($fields)->not->toHaveKeys(['Files', 'Depends on', 'Timeline', 'Tags', 'Owner'])
        ->and(($this->db)(fn () => DB::table('custom_field_options')->whereIn('name', ['Shipped', 'High'])->pluck('color', 'name')->all()))->toEqual(['Shipped' => 'pay', 'High' => 'sec']);

    $comments = collect($this->getJson(Api::url($this->ws, 'tasks/'.trim((string) $hero->id).'/timeline'))->assertOk()->json('items'))->where('type', 'comment')->values();
    expect($comments)->toHaveCount(3) // the update, its reply, the Drive link; the empty update is none
        ->and($comments->firstWhere('author.sub', $this->t['member'])['imported'])->toBe(['from' => 'monday', 'external' => false])
        ->and($comments->firstWhere('author.name', 'Kata Külső')['imported']['external'])->toBeTrue()
        ->and(json_encode($comments->firstWhere('author.name', 'Kata Külső'), JSON_UNESCAPED_UNICODE))->toContain('Looks good')->toContain('Agreed');
    $stored = ($this->db)(fn () => DB::table('files')->where('task_id', $hero->id)->get());
    expect($stored)->toHaveCount(1)->and($stored[0]->name)->toBe('brief.pdf')->and($this->storage->get((string) $stored[0]->storage_key))->toBe('%PDF-1.4 brief');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), FakeMonday::FILES) && $r->hasHeader('Authorization'));

    ($this->newRun)();
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    $report = ($this->start)($people)['report']['files'][0];
    expect([$report['created'], $report['updated'], $report['unchanged']])->toBe([0, 0, 3])
        ->and(($this->db)(fn () => DB::table('comments')->where('task_id', $hero->id)->count()))->toBe(3)
        ->and(($this->db)(fn () => DB::table('files')->where('task_id', $hero->id)->count()))->toBe(1);
});

it('waits as monday tells when a budget is used up, and asks for less when a page is too much', function () {
    $this->monday->first['Me'] = [
        Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'COMPLEXITY_BUDGET_EXHAUSTED', 'retry_in_seconds' => 12]]]]),
        Http::response(['errors' => []], 429, ['Retry-After' => '7']),
    ];
    $this->monday->first['Board'] = [Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'REQUEST_MAX_COMPLEXITY_EXCEEDED']]]])];
    ($this->connect)()->assertOk();
    expect($this->monday->waits)->toBe([12, 7]);
    ($this->choose)()->assertStatus(202);
    expect($this->getJson(($this->url)())->json('data.files.0.status'))->toBe('ready');
    $limits = collect(Http::recorded(fn (Request $r) => ($r['operationName'] ?? '') === 'Board'))->map(fn (array $pair) => json_decode($pair[0]->body(), true)['variables']['limit'])->values()->all();
    expect($limits[1])->toBeLessThan($limits[0]);
});

it('says so when the account\'s daily calls are used up, and does not try again', function () {
    ($this->connect)()->assertOk();
    $this->monday->first['Board'] = [Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'DAILY_LIMIT_EXCEEDED']]]], 429, ['Retry-After' => '40000'])];
    Queue::fake();
    ($this->choose)()->assertStatus(202);
    $job = Queue::pushed(FetchMondayBoard::class)->first();
    $job->withFakeQueueInteractions();
    $job->handle();
    $job->assertFailed();
    $job->failed($job->job->failedWith);
    expect($this->getJson(($this->url)())->json('data.files.0'))->toMatchArray(['status' => 'unreadable', 'error_code' => 'import_monday_daily_limit'])
        ->and($this->monday->waits)->toBe([]);
});

// The javascript: link of the fake board counts as one that could not come, in both tests.
it('finishes without the files when monday stops answering during the run', function () {
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    $this->monday->first['Assets'] = [Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'DAILY_LIMIT_EXCEEDED']]]], 429)];
    $done = ($this->start)();
    expect($done['status'])->toBe('done')->and($done['report']['files'][0]['attachments_failed'])->toBe(2)->and(($this->sealed)())->toBeNull();
});

it('asks for the files of many tasks at once, each file once, and goes on when one is gone', function () {
    $this->monday->hero = ['assets' => [['id' => '801', 'name' => 'brief.pdf'], ['id' => '801', 'name' => 'brief.pdf'], ['id' => '802', 'name' => 'gone.pdf']],
        'subitems' => [['id' => '503', 'name' => 'Draft', 'created_at' => null, 'assets' => [['id' => '803', 'name' => 'draft.pdf']], 'column_values' => []]]];
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    $link = fn (string $id): array => ['id' => $id, 'public_url' => 'https://'.FakeMonday::FILES."/{$id}.pdf?sig=1"];
    $this->monday->first['Assets'] = [Http::response(['data' => ['assets' => [$link('801'), $link('803')]], 'errors' => [['message' => 'x', 'extensions' => ['code' => 'ASSET_UNAVAILABLE']]]])];
    $done = ($this->start)();
    expect($done['status'])->toBe('done')
        ->and(array_count_values($this->monday->asked)['Assets'])->toBe(1)
        ->and(($this->db)(fn () => DB::table('files')->orderBy('name')->pluck('name')->all()))->toBe(['brief.pdf', 'draft.pdf'])
        ->and(collect($done['report']['warnings'])->pluck('count', 'code')->all())->toMatchArray(['attachments_failed' => 2]);
});

it('undoes what it brought, also the comments and files on a task an earlier run made', function () {
    $this->monday->hero = ['assets' => []];
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    ($this->start)();
    $hero = ($this->task)('501');
    $count = fn (string $table): int => ($this->db)(fn () => DB::table($table)->where('task_id', $hero->id)->whereNull('deleted_at')->count());
    $before = $count('comments');
    $this->monday->hero = [];
    $this->monday->first['Updates'] = [Http::response(['data' => ['items' => [['id' => '501', 'updates' => [['id' => 'u9', 'text_body' => 'Later', 'created_at' => '2026-04-01T10:00:00Z', 'creator' => null, 'replies' => []]]]]]])];
    ($this->newRun)();
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    ($this->start)();
    expect([$count('comments'), $count('files')])->toBe([$before + 1, 1]);
    $this->postJson(($this->url)('/undo'))->assertOk();
    expect([$count('comments'), $count('files')])->toBe([$before, 0])->and(($this->task)('501')->deleted_at)->toBeNull();
});

it('follows the pages of updates, and keeps the page size that worked', function () {
    $update = fn (int $n): array => ['id' => "p{$n}", 'text_body' => "No {$n}", 'created_at' => '2026-03-01T10:00:00Z', 'creator' => null, 'replies' => []];
    $busy = Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'COMPLEXITY_BUDGET_EXHAUSTED', 'retry_in_seconds' => 1]]]]);
    $this->monday->first['Updates'] = [
        $busy, $busy, $busy,
        Http::response(['data' => ['items' => [['id' => '501', 'updates' => array_map($update, range(1, 100))], ['id' => '503', 'updates' => []]]]]),
        ...array_fill(0, 5, Http::response(['data' => ['items' => []]])),
        Http::response(['data' => ['items' => [['id' => '501', 'updates' => [$update(101)]]]]]),
    ];
    $ids = array_map(strval(...), range(501, 560));
    $updates = $this->monday->api()->updates(new SecretToken(FakeMonday::TOKEN), $ids);
    expect($updates['501'])->toHaveCount(101);
    $sent = collect(Http::recorded())->map(fn (array $pair) => json_decode($pair[0]->body(), true)['variables'])->values();
    expect(count($sent[2]['ids']))->toBe(50)->and($sent->slice(3)->max(fn (array $v) => count($v['ids'])))->toBe(10)
        ->and($sent->last()['page'])->toBe(2);
});

it('never downloads from a host that is not monday\'s file store, nor more than the limit', function () {
    $api = $this->monday->api();
    foreach (['https://evil.test/x', 'http://'.FakeMonday::FILES.'/x', 'https://'.FakeMonday::FILES.':8443/x', 'https://user@'.FakeMonday::FILES.'/x', 'https://s3.amazonaws.com/files-monday-com/x', 'https://api.monday.com/v2', 'file:///etc/passwd'] as $url) {
        expect($api->download(new SecretToken(FakeMonday::TOKEN), $url, 1000))->toBeNull($url);
    }
    Http::assertNothingSent();
    expect($api->download(new SecretToken(FakeMonday::TOKEN), 'https://'.FakeMonday::FILES.'/brief.pdf?sig=1', 5))->toBeNull();
});

it('keeps one service per import: a token is never sent to the other one', function () {
    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    $asked = count($this->monday->asked);
    $this->postJson(($this->url)('/asana/connect'), ['token' => '2/1209876543210/abcdefghijklmnop'])->assertUnprocessable()->assertJsonPath('code', 'import_one_service');
    $this->getJson(($this->url)('/asana/projects?workspace=111'))->assertUnprocessable();
    $context = fn () => app(AsanaConnection::class)->tokenFor(WorkspaceContext::scoped($this->t['owner'], $this->ws['id'], 'owner'), $this->run);
    expect(($this->db)($context))->toBeNull()->and($this->monday->asked)->toHaveCount($asked);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'asana.com'));
});

it('forgets the token when the draft is discarded, the queued run cancelled, or left alone for a day', function () {
    ($this->connect)()->assertOk();
    $this->travel(25)->hours();
    expect(($this->db)(fn () => app(MondayConnection::class)->forgetStale(DB::connection())))->toBe(1)->and(($this->sealed)())->toBeNull();
    $this->travelBack();

    ($this->connect)()->assertOk();
    ($this->choose)()->assertStatus(202);
    ($this->db)(fn () => DB::table('import_runs')->where('id', $this->run)->update(['status' => 'queued']));
    $this->postJson(($this->url)('/cancel'))->assertOk();
    expect(($this->sealed)())->toBeNull();

    ($this->newRun)();
    ($this->connect)()->assertOk();
    $this->deleteJson(($this->url)())->assertSuccessful();
    expect(($this->sealed)())->toBeNull();
});

it('does not take a token back into a run that went on while monday answered', function () {
    $run = $this->run;
    $this->monday->first['Me'] = [function () use ($run) {
        DB::table('import_runs')->where('id', $run)->update(['status' => 'queued']); // the other tab started it

        return Http::response(['data' => ['me' => ['id' => '71', 'name' => 'T', 'account' => ['name' => 'V']]]]);
    }];
    ($this->connect)()->assertUnprocessable();
    expect(($this->sealed)())->toBeNull();
});

it('keeps nothing of a board whose draft was discarded while it was read', function () {
    ($this->connect)()->assertOk();
    $run = $this->run;
    $db = $this->db;
    $this->monday->first['Users'] = [function () use ($run, $db) {
        expect($db(fn () => DB::table('import_sources')->where('run_id', $run)->delete()))->toBe(1);

        return Http::response(['data' => ['users' => []]]);
    }];
    Queue::fake();
    ($this->choose)()->assertStatus(202);
    $key = ($this->db)(fn () => (string) DB::table('import_sources')->where('run_id', $run)->value('file_key'));
    Queue::pushed(FetchMondayBoard::class)->first()->handle();
    expect($this->storage->exists($key))->toBeFalse();
});

it('takes at most 50 boards in all, and lets one workspace read one at a time', function () {
    ($this->connect)()->assertOk();
    Queue::fake();
    $boards = fn (int $from, int $to): array => ['boards' => array_map(fn (int $n): array => ['id' => (string) $n, 'name' => "B{$n}"], range($from, $to))];
    $this->postJson(($this->url)('/monday/boards'), $boards(1, 40))->assertStatus(202);
    $this->postJson(($this->url)('/monday/boards'), $boards(31, 51))->assertUnprocessable()->assertJsonPath('code', 'import_too_many_files');
    $this->postJson(($this->url)('/monday/boards'), $boards(31, 50))->assertStatus(202);
    Queue::assertPushed(FetchMondayBoard::class, 50);
    $job = Queue::pushed(FetchMondayBoard::class)->first();
    expect($job->middleware()[0]->getLockKey($job))->toContain((string) $this->ws['id'])
        ->and(config('queue.connections.'.config('horizon.defaults.import.connection').'.retry_after'))->toBeGreaterThan($job->timeout)
        ->and(($this->db)(fn () => DB::table('audit_logs')->where('action', 'import.sources_chosen')->count()))->toBe(2);
});

it('shows a board only to the admin whose token it is', function () {
    ($this->connect)()->assertOk();
    $this->actingAs(Api::user($this->t['admin']));
    $this->getJson(($this->url)('/monday/boards'))->assertUnprocessable()->assertJsonPath('code', 'import_token_gone');
    ($this->choose)()->assertUnprocessable();
    expect($this->monday->asked)->toBe(['Me']);
});

it('uses no token for an uploaded file that pretends to be a snapshot', function () {
    ($this->connect)()->assertOk();
    foreach (['{"monday":{"id":"1","name":"X","items":[{"id":"1","name":"T","assets":[{"id":"999","name":"x.pdf"}]}]}}' => 'unreadable',
        '{"data":[{"gid":"t9","name":"T","__attachments":[{"gid":"999","name":"x.pdf","host":"asana","view_url":null}]}]}' => 'ready'] as $json => $status) {
        $file = $this->postJson(($this->url)('/files'), ['name' => 'x.json', 'bytes' => strlen($json)], Api::key())->json('data.id');
        $this->storage->arrive(($this->db)(fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $json);
        $this->postJson(($this->url)("/files/{$file}/uploaded"))->assertOk();
        expect(($this->db)(fn () => DB::table('import_sources')->where('id', $file)->value('status')))->toBe($status);
    }
    expect(($this->start)()['status'])->toBe('done')->and($this->monday->asked)->toBe(['Me']);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'asana.com'));
});

it('gives a board up after three starts, also when the worker was killed each time', function () {
    ($this->connect)()->assertOk();
    Queue::fake();
    ($this->choose)()->assertStatus(202);
    $job = Queue::pushed(FetchMondayBoard::class)->first();
    Cache::put("import-fetch-starts:{$job->sourceId}", 3, 60);
    $asked = count($this->monday->asked);
    $job->withFakeQueueInteractions()->handle();
    $job->assertFailed();
    expect($this->monday->asked)->toHaveCount($asked);
});

it('forgets the token of an erased account', function () {
    ($this->connect)()->assertOk();
    $sub = ($this->db)(fn () => (string) DB::table('import_runs')->where('id', $this->run)->value('token_sub'));
    expect($sub)->not->toBe('');
    // The erasure runs on the owner connection; here it borrows the test's, inside its transaction.
    DB::purge('pgsql_owner');
    app('db')->extend('pgsql_owner', fn () => DB::connection('pgsql'));
    try {
        ($this->db)(fn () => app(ForgetErasedHandOvers::class)->handle(new AccountErased($sub)));
    } finally {
        app('db')->forgetExtension('pgsql_owner');
        DB::purge('pgsql_owner');
    }
    expect(($this->sealed)())->toBeNull()->and(($this->db)(fn () => DB::table('import_runs')->where('id', $this->run)->value('token_sub')))->toBeNull();
});

it('ends a run whose job was lost, and its token with it', function () {
    ($this->connect)()->assertOk();
    ($this->db)(fn () => DB::table('import_runs')->where('id', $this->run)->update(['status' => 'running', 'updated_at' => now()->subHours(25)]));
    expect(($this->db)(fn () => app(MondayConnection::class)->forgetStale(DB::connection())))->toBe(1)->and(($this->sealed)())->toBeNull()
        ->and(($this->db)(fn () => DB::table('import_runs')->where('id', $this->run)->value('status')))->toBe('failed');
});

it('lets only owners and admins connect, and nobody from another workspace', function () {
    $other = Api::team();
    $this->actingAs(Api::user($other['owner']));
    $this->postJson(Api::url($other['ws'], "imports/{$this->run}/monday/connect"), ['token' => FakeMonday::TOKEN])->assertNotFound();
    $this->getJson(Api::url($other['ws'], "imports/{$this->run}/monday/boards"))->assertNotFound();
    $this->actingAs(Api::user($this->t['member']));
    ($this->connect)()->assertForbidden();
    Http::assertNothingSent();
});
