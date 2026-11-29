<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Platform\Domain\Contracts\ServiceTokens;
use App\Modules\Platform\Domain\ServiceCaller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.7 (spec 4, 17): ventHub reads a person's "today" and notification feed through the internal
 * API with a ventSSO service token (scope venttask.internal.read). Until a verifier is configured
 * the API does not exist. Only the person's own workspaces; nothing of another account.
 */
function hubTokens(array $scopes = ['venttask.internal.read']): void
{
    app()->instance(ServiceTokens::class, new class($scopes) implements ServiceTokens
    {
        public function __construct(private array $scopes) {}

        public function enabled(): bool
        {
            return true;
        }

        public function caller(string $bearer): ?ServiceCaller
        {
            return $bearer === 'hub-token' ? new ServiceCaller('venthub', $this->scopes) : null;
        }
    });
}

it('does not exist while no service-token verifier is configured', function () {
    $t = Api::team();
    $this->getJson("/api/internal/v1/users/{$t['member']}/today", ['Authorization' => 'Bearer hub-token'])->assertNotFound();
});

it('asks for a valid token with the right scope', function () {
    $t = Api::team();
    hubTokens();
    $this->getJson("/api/internal/v1/users/{$t['member']}/today")->assertUnauthorized();
    $this->getJson("/api/internal/v1/users/{$t['member']}/today", ['Authorization' => 'Bearer forged'])->assertUnauthorized();
    app()->instance(ServiceTokens::class, new class implements ServiceTokens
    {
        public function enabled(): bool
        {
            return true;
        }

        public function caller(string $bearer): ?ServiceCaller
        {
            return new ServiceCaller('ventsupport', ['venttask.internal.read']); // valid, but not ventHub
        }
    });
    $this->getJson("/api/internal/v1/users/{$t['member']}/today", ['Authorization' => 'Bearer x'])->assertForbidden();
    hubTokens(['venttask.other']);
    $this->getJson("/api/internal/v1/users/{$t['member']}/today", ['Authorization' => 'Bearer hub-token'])->assertForbidden()->assertJsonPath('code', 'insufficient_scope');
});

it("gives ventHub a person's today: counts and tasks from their own workspaces, with links", function () {
    $t = Api::team();
    $other = Api::team('Elsewhere');
    $this->actingAs(Api::user($other['owner']));
    $this->postJson(Api::url($other['ws'], 'tasks'), ['title' => 'Someone else\'s', 'due_on' => now()->toDateString()], Api::key())->assertCreated();
    $this->actingAs(Api::user($t['member']));
    $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Due today', 'due_on' => now()->toDateString(), 'assignee_sub' => $t['member']], Api::key())->assertCreated();
    auth()->logout();

    hubTokens();
    $data = $this->getJson("/api/internal/v1/users/{$t['member']}/today", ['Authorization' => 'Bearer hub-token'])->assertOk()->json('data');

    expect($data['counts']['today'])->toBe(1)
        ->and(collect($data['tasks'])->pluck('title')->all())->toBe(['Due today'])
        ->and($data['tasks'][0]['url'])->toContain("/w/{$t['ws']['slug']}?task=")
        ->and(json_encode($data))->not->toContain("Someone else's");
});

it('gives ventHub the notification feed, cursor-paged, and 404 for an account it does not know', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'For you', 'assignee_sub' => $t['member']], Api::key())->assertCreated();
    app(DrainOutbox::class)->handle(500);
    auth()->logout();

    hubTokens();
    $page = $this->getJson("/api/internal/v1/users/{$t['member']}/notifications", ['Authorization' => 'Bearer hub-token'])->assertOk();
    expect($page->json())->toHaveKeys(['data', 'next_cursor'])
        ->and($page->json('data.0.kind'))->toBe('assigned')
        ->and($page->json('data.0.task.title'))->toBe('For you')
        ->and($page->json('data.0.url'))->toContain("/w/{$t['ws']['slug']}?task=");

    $this->getJson('/api/internal/v1/users/no-such-account/today', ['Authorization' => 'Bearer hub-token'])->assertNotFound();
});
