<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Platform\Domain\IdempotencyKey;
use App\Modules\Platform\Http\Middleware\Idempotent;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspaces;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->sub = Tenancy::sub();
    Tenancy::profile($this->sub);
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
    $this->calls = 0;
    $calls = &$this->calls;
    Route::middleware(['web', 'auth', 'idempotent'])->post('/probe/create', function () use (&$calls) {
        $calls++;

        return response()->json(['id' => 'thing-'.$calls], 201);
    });
    Route::middleware(['web', 'auth', 'idempotent:required'])->post('/probe/must', fn () => response()->json(['ok' => true], 201));
    Route::middleware(['web', 'auth', 'idempotent'])->post('/probe/fail', function () use (&$calls) {
        $calls++;
        abort(500);
    });
});

it('applies the effect once for the same key and replays the first response', function () {
    $first = $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'key-1'])->assertCreated();
    $second = $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'key-1'])->assertCreated();

    expect($this->calls)->toBe(1)
        ->and($second->json())->toBe($first->json())
        ->and($second->headers->get('Idempotency-Replayed'))->toBe('true');
});

it('answers 409 when the same key comes with a different payload', function () {
    $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'key-2'])->assertCreated();

    $this->postJson('/probe/create', ['name' => 'B'], ['Idempotency-Key' => 'key-2'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'idempotency_key_reused');
    expect($this->calls)->toBe(1);
});

it('keeps keys per account: another user with the same key gets its own effect', function () {
    $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'shared'])->assertCreated();

    $other = Tenancy::sub();
    Tenancy::profile($other);
    $this->actingAs(UserProfile::query()->findOrFail($other))
        ->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'shared'])
        ->assertCreated()
        ->assertJsonPath('id', 'thing-2');
});

it('answers 409 while the first request with the key is still running', function () {
    DB::table('idempotency_keys')->insert([
        'id' => (string) Str::ulid(), 'sub' => $this->sub, 'key' => 'busy', 'method' => 'POST', 'path' => 'probe/create',
        'request_hash' => hash('sha256', 'whatever'), 'status' => null, 'created_at' => now(), 'expires_at' => now()->addDay(),
    ]);

    $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'busy'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'idempotency_in_progress');
});

it('lets a retry run again after a server error', function () {
    $this->postJson('/probe/fail', [], ['Idempotency-Key' => 'retry'])->assertStatus(500);
    $this->postJson('/probe/fail', [], ['Idempotency-Key' => 'retry'])->assertStatus(500);

    expect($this->calls)->toBe(2);
});

it('requires the header where the route demands it', function () {
    $this->postJson('/probe/must', [])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
    $this->postJson('/probe/must', [], ['Idempotency-Key' => 'k'])->assertCreated();
});

it('rejects a malformed key', function () {
    $this->postJson('/probe/create', [], ['Idempotency-Key' => str_repeat('x', 256)])
        ->assertStatus(400)->assertJsonPath('code', 'idempotency_key_invalid');
});

it('accepts an Idempotency-Key on workspace creation', function () {
    $this->post('/workspaces', ['name' => 'Once'], ['Idempotency-Key' => 'ws-1'])->assertRedirect();
    $this->post('/workspaces', ['name' => 'Once'], ['Idempotency-Key' => 'ws-1'])->assertRedirect();

    expect(collect(Tenancy::directory()->membershipsFor($this->sub))->where('name', 'Once'))->toHaveCount(1);
});

it('derives server-side keys deterministically, never at random', function () {
    $key = IdempotencyKey::for('notify', 'user-1', 'task-9', 'email');

    expect($key)->toBe(IdempotencyKey::for('notify', 'user-1', 'task-9', 'email'))
        ->and($key)->not->toBe(IdempotencyKey::for('notify', 'user-1', 'task-9', 'push'));
});

it('treats an expired key as new: the effect runs again after the 24 h window', function () {
    $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'old'])->assertCreated();
    $this->travel(25)->hours();

    $this->postJson('/probe/create', ['name' => 'B'], ['Idempotency-Key' => 'old'])->assertCreated()->assertJsonPath('id', 'thing-2');
});

it('frees a key left "running" by a crashed process once it expires', function () {
    DB::table('idempotency_keys')->insert([
        'id' => (string) Str::ulid(), 'sub' => $this->sub, 'key' => 'crashed', 'method' => 'POST', 'path' => 'probe/create',
        'request_hash' => hash('sha256', 'x'), 'status' => null, 'created_at' => now()->subDays(2), 'expires_at' => now()->subDay(),
    ]);

    $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'crashed'])->assertCreated();
});

it('hashes the raw body: the same fields in another order are a different request', function () {
    $this->call('POST', '/probe/create', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'raw'], '{"a":1,"b":2}')->assertCreated();
    $this->call('POST', '/probe/create', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'raw'], '{"b":2,"a":1}')
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
});

it('frees a claim left running by a crashed process after a short lease, not after 24 h', function () {
    DB::table('idempotency_keys')->insert([
        'id' => (string) Str::ulid(), 'sub' => $this->sub, 'key' => 'stuck', 'method' => 'POST', 'path' => 'probe/create',
        'request_hash' => hash('sha256', 'x'), 'status' => null, 'created_at' => now()->subMinutes(11), 'expires_at' => now()->addHours(23),
    ]);

    $this->postJson('/probe/create', ['name' => 'A'], ['Idempotency-Key' => 'stuck'])->assertCreated();
});

it('claims the key outside the scope transaction (Idempotent runs before the scope middlewares)', function () {
    $priority = app(Kernel::class)->getMiddlewarePriority();
    $idempotent = array_search(Idempotent::class, $priority, true);

    expect($idempotent)->toBeInt()
        ->toBeLessThan(array_search(ScopeToWorkspace::class, $priority, true))
        ->toBeLessThan(array_search(ScopeToMyWorkspaces::class, $priority, true));
});

it('creates the ventSSO organisation once for a retried key even if the first attempt failed after it', function () {
    $directory = Tenancy::directory();
    $first = $directory->createOrganization($this->sub, 'Retry', 'en', 'workspace.create:k1');
    $second = $directory->createOrganization($this->sub, 'Retry', 'en', 'workspace.create:k1');

    expect($second)->toBe($first);
});
