<?php

declare(strict_types=1);

use App\Modules\Api\Domain\ApiTokenFormat;
use App\Modules\Api\Http\Middleware\AllowApiToken;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Billing\Domain\Entitlements;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M7.6 (ADR-0020, Figma 167:26622 + dev notes 1–5): personal API keys. A key is a member's own,
 * workspace-bound delegation: `vtk_` + 32 random bytes (base62) + a CRC32 checksum, stored as its
 * SHA-256 and an 8-character prefix, shown once. Bearer requests run without a session or CSRF, with
 * the owner's live role (rule 1, rule 2), only on routes marked `api.token`.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-02 10:00:00 UTC'));
    $this->t = Api::team('Alpha');
    $this->ws = $this->t['ws'];
});

/** Creates a key as $sub through the settings API and returns the response. */
function keyCreate(object $test, string $sub, array $body = [], ?array $ws = null): TestResponse
{
    $test->actingAs(Api::user($sub));

    return $test->postJson(Api::url($ws ?? $test->ws, 'api-tokens'), ['name' => 'Zapier sync', 'scope' => 'write', ...$body], Api::key());
}

/** A fresh key's secret, made by $sub. */
function keyFor(object $test, string $sub, string $scope = 'write', ?array $ws = null): string
{
    return (string) keyCreate($test, $sub, ['scope' => $scope], $ws)->assertCreated()->json('token');
}

/** @return array<string, string> */
function bearer(string $token, array $extra = []): array
{
    return ['Authorization' => 'Bearer '.$token, ...$extra];
}

function keyAudit(array $ws, string $sub, string $action): int
{
    return (int) Api::inScope($ws, $sub, fn () => DB::table('audit_logs')->where('workspace_id', $ws['id'])->where('action', $action)->count());
}

describe('the key itself', function () {
    it('has the vtk_ format with a checksum, is shown once and stored only as a hash and a prefix', function () {
        $res = keyCreate($this, $this->t['member'])->assertCreated();
        $token = (string) $res->json('token');

        expect($token)->toMatch('/^vtk_[0-9A-Za-z]{43}[0-9A-Za-z]{6}$/')
            ->and(ApiTokenFormat::isWellFormed($token))->toBeTrue()
            ->and($res->json('data.prefix'))->toBe(substr($token, 0, 8))
            ->and($res->json('data.scope'))->toBe('write')
            ->and($res->json('data.status'))->toBe('active')
            ->and($res->json('data.expires_at'))->toBe('2027-03-02T10:00:00Z'); // 90 days by default

        $row = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('api_tokens')->first(), 'member');
        expect($row->token_hash)->toBe(hash('sha256', $token))
            ->and(json_encode($row))->not->toContain(substr($token, 8));

        // The list, the settings page and the audit never carry it again.
        $this->getJson(Api::url($this->ws, 'api-tokens'))->assertOk()->assertDontSee(substr($token, 8));
        $this->get("/w/{$this->ws['slug']}/settings/api-keys")->assertOk()->assertDontSee(substr($token, 8))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/ApiKeys'));
        expect(json_encode(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('audit_logs')->get()->all(), 'member')))->not->toContain(substr($token, 8))
            ->and(keyAudit($this->ws, $this->t['member'], 'api_token.created'))->toBe(1);
    });

    it('rejects a key whose checksum does not match before looking it up', function () {
        $token = keyFor($this, $this->t['member']);
        $broken = substr($token, 0, 10).($token[10] === 'a' ? 'b' : 'a').substr($token, 11);

        expect(ApiTokenFormat::isWellFormed($broken))->toBeFalse()
            ->and(ApiTokenFormat::isWellFormed('vtk_short'))->toBeFalse()
            ->and(ApiTokenFormat::isWellFormed(str_replace('vtk_', 'xyz_', $token)))->toBeFalse();
    });

    it('validates the name, the scope and the expiry (at most 365 days, never none)', function () {
        keyCreate($this, $this->t['member'], ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
        keyCreate($this, $this->t['member'], ['name' => str_repeat('x', 61)])->assertStatus(422)->assertJsonValidationErrors('name');
        keyCreate($this, $this->t['member'], ['scope' => 'admin'])->assertStatus(422)->assertJsonValidationErrors('scope');
        keyCreate($this, $this->t['member'], ['expires_at' => '2027-12-03T10:00:01Z'])->assertStatus(422)->assertJsonValidationErrors('expires_at');
        keyCreate($this, $this->t['member'], ['expires_at' => '2026-12-01T10:00:00Z'])->assertStatus(422)->assertJsonValidationErrors('expires_at');
        keyCreate($this, $this->t['member'], ['expires_at' => null])->assertCreated()->assertJsonPath('data.expires_at', '2027-03-02T10:00:00Z');
        // A browser clock a few minutes ahead (the 365-day preset): accepted, capped at exactly 365 days.
        keyCreate($this, $this->t['member'], ['expires_at' => '2027-12-02T10:05:00Z'])->assertCreated()->assertJsonPath('data.expires_at', '2027-12-02T10:00:00Z');
        keyCreate($this, $this->t['member'], ['scope' => 'read', 'expires_at' => '2027-12-02T10:00:00Z'])->assertCreated()
            ->assertJsonPath('data.scope', 'read')->assertJsonPath('data.expires_at', '2027-12-02T10:00:00Z');
    });

    it('runs the effect once per Idempotency-Key and never replays the secret', function () {
        $this->actingAs(Api::user($this->t['member']));
        $key = Api::key();
        $this->postJson(Api::url($this->ws, 'api-tokens'), ['name' => 'Once', 'scope' => 'read'], $key)->assertCreated();
        $this->postJson(Api::url($this->ws, 'api-tokens'), ['name' => 'Once', 'scope' => 'read'], $key)->assertStatus(409)->assertJsonPath('code', 'idempotency_not_replayable');
        expect(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('api_tokens')->count(), 'member'))->toBe(1);
    });
});

describe('Bearer requests — the owner\'s live permissions, no session', function () {
    it('lists the projects the owner sees — a private one they were not added to stays 404 (rule 2)', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->assertCreated()->json('data.id');
        $open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open', 'template' => 'kanban'], Api::key())->assertCreated()->json('data.id');
        $token = keyFor($this, $this->t['member'], 'read');
        app('auth')->forgetGuards();

        $ids = collect($this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertOk()->json('data'))->pluck('id')->all();
        expect($ids)->toContain($open)->not->toContain($private);
        $this->getJson(Api::url($this->ws, "projects/{$private}"), bearer($token))->assertNotFound();
        $tasks = $this->getJson(Api::url($this->ws, "projects/{$open}/tasks"), bearer($token))->assertOk()->json('data');
        expect($tasks)->not->toBeEmpty();
        $this->getJson(Api::url($this->ws, 'tasks/'.$tasks[0]['id']), bearer($token))->assertOk();
    });

    it('needs no session cookie and no CSRF token, sets no cookie and ignores a session sent along', function () {
        $token = keyFor($this, $this->t['member']);
        app('auth')->forgetGuards();

        $res = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'From a script'], bearer($token, ['Idempotency-Key' => 'k-1']))->assertCreated();
        $creator = fn (string $id) => Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('tasks')->where('id', $id)->value('created_by'));
        expect($res->headers->getCookies())->toBe([])
            ->and($creator($res->json('data.id')))->toBe($this->t['member']);

        // A session of someone else rides along: the key decides who acts.
        $this->actingAs(Api::user($this->t['owner']));
        $second = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Still the member'], bearer($token, ['Idempotency-Key' => 'k-2']))->assertCreated();
        expect($creator($second->json('data.id')))->toBe($this->t['member']);
    });

    it('keeps the Idempotency-Key and If-Match rules (rule 7)', function () {
        $token = keyFor($this, $this->t['member']);
        $first = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Once'], bearer($token, ['Idempotency-Key' => 'same']))->assertCreated();
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Once'], bearer($token, ['Idempotency-Key' => 'same']))
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));

        $id = $first->json('data.id');
        $this->patchJson(Api::url($this->ws, "tasks/{$id}"), ['title' => 'No version'], bearer($token))->assertStatus(428);
        $this->patchJson(Api::url($this->ws, "tasks/{$id}"), ['title' => 'Renamed'], bearer($token, Api::ifMatch(1)))->assertOk();
        $this->patchJson(Api::url($this->ws, "tasks/{$id}"), ['title' => 'Stale'], bearer($token, Api::ifMatch(1)))->assertStatus(409);
    });

    it('answers 403 to a read key on anything but GET / HEAD', function () {
        $token = keyFor($this, $this->t['member'], 'read');
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertOk();
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'No'], bearer($token, Api::key()))
            ->assertForbidden()->assertJsonPath('code', 'api_token_read_only');
        $task = keyFor($this, $this->t['member']);
        $id = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Mine'], bearer($task, Api::key()))->assertCreated()->json('data.id');
        $this->patchJson(Api::url($this->ws, "tasks/{$id}"), ['title' => 'No'], bearer($token, Api::ifMatch(1)))
            ->assertForbidden()->assertJsonPath('code', 'api_token_read_only');
    });

    it('cannot cross workspaces: another workspace of the same owner and a stranger\'s are both 404', function () {
        $bravo = Tenancy::workspace('Bravo', [$this->t['member'] => 'owner']);
        $charlie = Tenancy::workspace('Charlie', [$this->t['owner'] => 'owner']);
        $token = keyFor($this, $this->t['member']);
        $own = keyFor($this, $this->t['member'], 'write', $bravo);

        $this->getJson(Api::url($bravo, 'projects'), bearer($token))->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->getJson(Api::url($charlie, 'projects'), bearer($token))->assertNotFound();
        $this->getJson('/api/v1/w/no-such-workspace/projects', bearer($token))->assertNotFound();
        $this->getJson(Api::url($bravo, 'projects'), bearer($own))->assertOk();
        $this->getJson(Api::url($this->ws, 'projects'), bearer($own))->assertNotFound();
    });

    it('answers 401 in the standard format to a revoked, expired, unknown, mistyped or malformed key', function () {
        $revoked = keyFor($this, $this->t['member']);
        $id = $this->getJson(Api::url($this->ws, 'api-tokens'))->json('data.0.id');
        $this->deleteJson(Api::url($this->ws, "api-tokens/{$id}"))->assertOk();
        $expired = (string) keyCreate($this, $this->t['member'], ['expires_at' => '2026-12-03T10:00:00Z'])->json('token');
        $this->travel(2)->days();
        $unknown = ApiTokenFormat::generate();
        $mistyped = substr($unknown, 0, -1).($unknown[-1] === 'A' ? 'B' : 'A');

        foreach ([$revoked, $expired, $unknown, $mistyped, 'vtk_nope'] as $token) {
            $this->getJson(Api::url($this->ws, 'projects'), bearer($token))
                ->assertUnauthorized()
                ->assertExactJson(['message' => 'The API key is not valid.', 'errors' => [], 'code' => 'api_token_invalid'])
                ->assertHeader('WWW-Authenticate', 'Bearer');
        }
    });

    it('leaves any other Bearer value alone: no key path, the request goes on as without it (owner decision 2026-12-02)', function () {
        // Signed in: the session answers; a proxy's Bearer header changes nothing.
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, 'projects'), bearer('eyJhbGciOiJSUzI1NiJ9.proxy'))->assertOk();
        $this->getJson('/me/workspaces', bearer('not-a-key'))->assertOk();
        // Not signed in: the usual sign-in refusal, not the key's.
        app('auth')->forgetGuards();
        $res = $this->getJson(Api::url($this->ws, 'projects'), bearer('not-a-key'))->assertUnauthorized();
        expect($res->json('code'))->not->toBe('api_token_invalid');
    });

    it('never lets something that starts like a key fall back to the session (security re-review M1)', function () {
        $token = keyFor($this, $this->t['member'], 'read');
        $this->actingAs(Api::user($this->t['member']));
        foreach (["Bearer {$token} extra", "Bearer {$token}, Bearer {$token}", 'bearer VTK_'.substr($token, 4), "Bearer vtk_x\ty"] as $header) {
            $this->getJson(Api::url($this->ws, 'projects'), ['Authorization' => $header])
                ->assertUnauthorized()->assertJsonPath('code', 'api_token_invalid');
        }
        // Spelled with another case or surrounding blanks, a well-formed key is still the key.
        $this->getJson(Api::url($this->ws, 'projects'), ['Authorization' => "  BEARER {$token} "])->assertOk();
    });

    it('answers a script that does not ask for JSON (curl) in the JSON error format, never with a redirect or a page', function () {
        $token = keyFor($this, $this->t['member']);
        app('auth')->forgetGuards();
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => '*/*', 'HTTP_IDEMPOTENCY_KEY' => 'curl-1'];

        $invalid = $this->call('POST', Api::url($this->ws, 'tasks'), ['title' => ''], [], [], $server);
        expect($invalid->status())->toBe(422)->and($invalid->json('code'))->toBe('validation_failed')->and($invalid->json('errors.title'))->not->toBeNull();
        $missing = $this->call('GET', Api::url($this->ws, 'tasks/01JAAAAAAAAAAAAAAAAAAAAAAA'), [], [], [], $server);
        expect($missing->status())->toBe(404)->and($missing->json('code'))->toBe('not_found');
        $other = $this->call('GET', '/api/v1/w/no-such-workspace/projects', [], [], [], $server);
        expect($other->status())->toBe(404)->and($other->headers->get('Content-Type'))->toContain('application/json');
        $ok = $this->call('GET', Api::url($this->ws, 'projects'), [], [], [], $server);
        expect($ok->status())->toBe(200)->and($ok->json('data'))->toBeArray();
    });

    it('reaches only the routes marked api.token — never key management, the account, settings, exports or deletion', function () {
        $token = keyFor($this, $this->t['owner']);
        foreach ([
            ['GET', Api::url($this->ws, 'api-tokens')],
            ['POST', Api::url($this->ws, 'api-tokens')],
            ['GET', Api::url($this->ws, 'me/integrations')],
            ['POST', Api::url($this->ws, 'assistant/plan')],
            ['POST', Api::url($this->ws, 'deletion')],
            ['GET', Api::url($this->ws, 'exports')],
            ['GET', Api::url($this->ws, 'workspace-integrations')],
            ['POST', Api::url($this->ws, 'members/me/leave')],
            ['GET', '/api/v1/me/deleted-workspaces'],
            ['GET', '/me/workspaces'],
            ['GET', "/w/{$this->ws['slug']}/settings/api-keys"],
            ['POST', '/api/v1/undo/whatever'],
        ] as [$method, $uri]) {
            $this->json($method, $uri, ['name' => 'Alpha'], bearer($token, Api::key()))->assertNotFound();
        }
    });

    it('marks every key-reachable route as workspace-scoped, and none of the forbidden ones', function () {
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => in_array('api.token', $route->gatherMiddleware(), true));
        expect($routes->count())->toBeGreaterThanOrEqual(20);
        foreach ($routes as $route) {
            expect($route->uri())->toStartWith('api/v1/w/{slug}/')
                ->and($route->uri())->not->toMatch('#/(me|assistant|api-tokens|deletion|exports|imports|workspace-integrations|invitations|invite-link|ownership|members/|trash|crdt)(/|$)#');
        }
    });

    it('rate-limits each key on its own (429 in the standard format)', function () {
        config(['venttask.api.requests_per_minute' => 3]);
        $one = keyFor($this, $this->t['member'], 'read');
        $two = keyFor($this, $this->t['member'], 'read');
        foreach (range(1, 3) as $i) {
            $this->getJson(Api::url($this->ws, 'projects'), bearer($one))->assertOk();
        }
        $this->getJson(Api::url($this->ws, 'projects'), bearer($one))->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
        $this->getJson(Api::url($this->ws, 'projects'), bearer($two))->assertOk();
    });

    it('limits refused attempts per client before any lookup, and logs each refusal without the key', function () {
        config(['venttask.api.failures_per_minute' => 3]);
        $good = keyFor($this, $this->t['member'], 'read');
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            $lines[] = $message->message.' '.json_encode($message->context);
        });
        foreach (range(1, 3) as $i) {
            $this->getJson(Api::url($this->ws, 'projects'), bearer(ApiTokenFormat::generate()))->assertUnauthorized();
        }
        // The fourth try from the same client waits — even with a good key (no lookup before the limit).
        $this->getJson(Api::url($this->ws, 'projects'), bearer($good))->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
        $refusals = array_values(array_filter($lines, fn (string $l) => str_starts_with($l, 'api_token_rejected')));
        expect($refusals)->toHaveCount(3)->and($refusals[0])->toContain('"reason":"unknown_revoked_or_expired"')
            ->and(implode("\n", $lines))->not->toContain(substr($good, 8));
    });

    it('checks the key once more after the workspace scope is computed', function () {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->getName() === 'tasks.update');
        $order = app('router')->gatherRouteMiddleware($route);
        $scope = array_search(ScopeToWorkspace::class, $order, true);
        $check = array_search(AllowApiToken::class, $order, true);
        expect($scope)->not->toBeFalse()->and($check)->toBeGreaterThan($scope);
    });

    it('records the last use at most once a minute and audits the first use once', function () {
        $token = keyFor($this, $this->t['member'], 'read');
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertOk();
        $this->travel(10)->seconds();
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertOk();
        $used = fn () => Api::inScope($this->ws, $this->t['member'], fn () => (string) DB::table('api_tokens')->value('last_used_at'), 'member');
        expect($used())->toStartWith('2026-12-02 10:00:00');
        $this->travel(2)->minutes();
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertOk();
        expect($used())->toStartWith('2026-12-02 10:02:10')
            ->and(keyAudit($this->ws, $this->t['member'], 'api_token.first_used'))->toBe(1);
    });

    it('never writes the key to the log, even on a refusal', function () {
        $token = keyFor($this, $this->t['member']);
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            $lines[] = $message->message.' '.json_encode($message->context);
        });
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token));
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token.'x'))->assertUnauthorized()->assertDontSee(substr($token, 8));
        $this->getJson(Api::url($this->ws, 'me/integrations'), bearer($token))->assertNotFound()->assertDontSee(substr($token, 8));
        expect(implode("\n", $lines))->not->toContain(substr($token, 8));
    });
});

describe('who manages keys (dev note 1)', function () {
    it('shows a member only their own keys and an owner / admin everyone\'s, with the owner\'s name', function () {
        keyFor($this, $this->t['member']);
        keyFor($this, $this->t['member2']);

        $this->actingAs(Api::user($this->t['member']));
        $mine = $this->getJson(Api::url($this->ws, 'api-tokens'))->assertOk();
        expect($mine->json('data'))->toHaveCount(1)
            ->and($mine->json('data.0.owner.sub'))->toBe($this->t['member'])
            ->and($mine->json('data.0.can_revoke'))->toBeTrue()
            ->and($mine->json('can_see_all'))->toBeFalse();

        foreach (['owner', 'admin'] as $role) {
            $this->actingAs(Api::user($this->t[$role]));
            $all = $this->getJson(Api::url($this->ws, 'api-tokens'))->assertOk();
            expect($all->json('data'))->toHaveCount(2)->and($all->json('can_see_all'))->toBeTrue()
                ->and(collect($all->json('data'))->pluck('can_revoke')->unique()->all())->toBe([true]);
        }
    });

    it('lets an admin revoke a member\'s key but never a member another\'s (404 — it does not exist for them)', function () {
        keyFor($this, $this->t['member2']);
        $this->actingAs(Api::user($this->t['admin']));
        $id = $this->getJson(Api::url($this->ws, 'api-tokens'))->json('data.0.id');

        $this->actingAs(Api::user($this->t['member']));
        $this->deleteJson(Api::url($this->ws, "api-tokens/{$id}"))->assertNotFound();
        $this->actingAs(Api::user($this->t['admin']));
        $this->deleteJson(Api::url($this->ws, "api-tokens/{$id}"))->assertOk();
        expect(keyAudit($this->ws, $this->t['admin'], 'api_token.revoked'))->toBe(1);
    });

    it('gives a guest 404 on the page, the list and the create', function () {
        $this->actingAs(Api::user($this->t['guest']));
        $this->get("/w/{$this->ws['slug']}/settings/api-keys")->assertNotFound();
        $this->getJson(Api::url($this->ws, 'api-tokens'))->assertNotFound();
        keyCreate($this, $this->t['guest'])->assertNotFound();
        keyCreate($this, $this->t['guest'], ['name' => '', 'scope' => 'nope'])->assertNotFound(); // never a 422 that confirms the route
    });

    it('revokes with an Undo: the key answers 401 at once, works again after Undo, and the row is dimmed', function () {
        $token = keyFor($this, $this->t['member']);
        $id = $this->getJson(Api::url($this->ws, 'api-tokens'))->json('data.0.id');
        $undo = $this->deleteJson(Api::url($this->ws, "api-tokens/{$id}"))->assertOk()->assertJsonPath('data.status', 'revoked')->json('undo_token');

        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertUnauthorized();
        $this->actingAs(Api::user($this->t['member']))->postJson("/api/v1/undo/{$undo}")->assertSuccessful();
        app('auth')->forgetGuards();
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, 'api-tokens'))->assertJsonPath('data.0.status', 'active');
        expect(keyAudit($this->ws, $this->t['member'], 'api_token.restored'))->toBe(1);
    });

    it('keeps expired and revoked keys listed (dimmed) for 30 days, then no longer (ApiTokensPruneTest deletes them)', function () {
        keyFor($this, $this->t['member']);
        $id = $this->getJson(Api::url($this->ws, 'api-tokens'))->json('data.0.id');
        $this->deleteJson(Api::url($this->ws, "api-tokens/{$id}"))->assertOk();
        keyCreate($this, $this->t['member'], ['expires_at' => '2026-12-03T10:00:00Z'])->assertCreated();
        $this->travel(2)->days();
        expect(collect($this->getJson(Api::url($this->ws, 'api-tokens'))->json('data'))->pluck('status')->sort()->values()->all())->toBe(['expired', 'revoked']);

        $this->travel(31)->days();
        expect($this->getJson(Api::url($this->ws, 'api-tokens'))->json('data'))->toBe([]);
    });
});

describe('a key dies with its owner\'s access (dev note 4)', function () {
    it('is revoked when its owner is removed, and answers 401', function () {
        $token = keyFor($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']))->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'unassign'])->assertSuccessful();
        app('auth')->forgetGuards();

        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertUnauthorized();
        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('api_tokens')->first());
        expect($row->revoked_at)->not->toBeNull()->and($row->revoked_by)->toBe('system');
    });

    it('is revoked when its owner leaves', function () {
        $token = keyFor($this, $this->t['member']);
        $this->postJson(Api::url($this->ws, 'members/me/leave'), ['tasks' => 'unassign'])->assertSuccessful();
        app('auth')->forgetGuards();
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertUnauthorized();
    });

    it('is revoked the moment its owner becomes a guest (owner decision 2026-12-02)', function () {
        $token = keyFor($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']))->patchJson(Api::url($this->ws, "members/{$this->t['member']}"), ['role' => 'guest'])->assertOk();
        app('auth')->forgetGuards();

        // At the role change itself, before any use of the key.
        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('api_tokens')->first());
        expect($row->revoked_at)->not->toBeNull()->and($row->revoked_by)->toBe('system');
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertUnauthorized();
        $this->actingAs(Api::user($this->t['owner']))->patchJson(Api::url($this->ws, "members/{$this->t['member']}"), ['role' => 'member'])->assertOk();
        app('auth')->forgetGuards();
        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertUnauthorized();
    });

    it('is revoked when the workspace is deleted', function () {
        $token = keyFor($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']))->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
        app('auth')->forgetGuards();

        $this->getJson(Api::url($this->ws, 'projects'), bearer($token))->assertUnauthorized();
        $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('api_tokens')->get(['revoked_at', 'revoked_by'])->all());
        expect($rows)->toHaveCount(1)->and($rows[0]->revoked_at)->not->toBeNull()->and($rows[0]->revoked_by)->toBe('system');
    });
});

describe('entitlement api.enabled (rule 10)', function () {
    it('is open by default; when it is off, keys only read and no new key is issued', function () {
        $read = keyFor($this, $this->t['member']);
        app()->instance(Billing::class, new class implements Billing
        {
            public function entitlementsFor(string $workspaceId): Entitlements
            {
                return new Entitlements(['api.enabled' => false]);
            }

            public function changeSeatQuantity(string $workspaceId, int $seats, string $idempotencyKey): void {}
        });

        $this->getJson(Api::url($this->ws, 'projects'), bearer($read))->assertOk();
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'No'], bearer($read, Api::key()))->assertStatus(402)->assertJsonPath('code', 'api_not_entitled');
        keyCreate($this, $this->t['member'])->assertStatus(402)->assertJsonPath('code', 'api_not_entitled');
        expect(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('api_tokens')->count(), 'member'))->toBe(1);
    });
});
