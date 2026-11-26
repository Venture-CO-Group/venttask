<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Platform\ProbeRename;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

require_once __DIR__.'/PrimitivesSupport.php';

beforeEach(function () {
    ProbeRename::$undone = [];
    ProbeRename::$contexts = [];
    $this->sub = Tenancy::sub();
    Tenancy::profile($this->sub);
    $this->ws = Tenancy::workspace('Alpha', [$this->sub => 'owner']);
    $this->ctx = WorkspaceContext::scoped($this->sub, $this->ws['id'], 'owner');
});

function renameWithUndo(WorkspaceContext $ctx, string $workspaceId): string
{
    return app(WorkspaceScope::class)->run($ctx, function () use ($workspaceId): string {
        DB::table('workspaces')->where('id', $workspaceId)->update(['name' => 'Renamed']);

        return app(UndoTokens::class)->issue(ProbeRename::class, ['workspace_id' => $workspaceId, 'previous_name' => 'Alpha'])->token;
    });
}

function workspaceName(WorkspaceContext $ctx): string
{
    return app(WorkspaceScope::class)->run($ctx, fn () => (string) DB::table('workspaces')->where('id', $ctx->workspaceId)->value('name'));
}

it('restores the change with POST /api/v1/undo/{token}, once', function () {
    $token = renameWithUndo($this->ctx, $this->ws['id']);
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));

    $this->postJson("/api/v1/undo/{$token}")->assertOk()->assertJsonPath('undone', true);
    expect(workspaceName($this->ctx))->toBe('Alpha');

    $this->postJson("/api/v1/undo/{$token}")->assertStatus(410)->assertJsonPath('code', 'undo_expired');
    expect(ProbeRename::$undone)->toHaveCount(1);
});

it('expires after 60 seconds on the server', function () {
    $token = renameWithUndo($this->ctx, $this->ws['id']);
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));

    $this->travel(61)->seconds();

    $this->postJson("/api/v1/undo/{$token}")->assertStatus(410)->assertJsonPath('code', 'undo_expired');
    expect(workspaceName($this->ctx))->toBe('Renamed');
});

it('belongs to the issuing user only (another member gets 404)', function () {
    $token = renameWithUndo($this->ctx, $this->ws['id']);
    $colleague = Tenancy::sub();
    Tenancy::profile($colleague);
    Tenancy::directory()->changeRole($this->ws['org_id'], $colleague, 'admin');
    app(MembershipMirror::class)->syncFor($colleague);

    $this->actingAs(UserProfile::query()->findOrFail($colleague))
        ->postJson("/api/v1/undo/{$token}")->assertNotFound();
    expect(ProbeRename::$undone)->toBe([]);
});

it('works only inside its own workspace: after losing the membership it is 404', function () {
    $token = renameWithUndo($this->ctx, $this->ws['id']);
    Tenancy::directory()->removeMember($this->ws['org_id'], $this->sub);
    app(MembershipMirror::class)->syncFor($this->sub);

    $this->actingAs(UserProfile::query()->findOrFail($this->sub))
        ->postJson("/api/v1/undo/{$token}")->assertNotFound();
});

it('answers 404 for an unknown token and stores only a hash', function () {
    $token = renameWithUndo($this->ctx, $this->ws['id']);
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));

    $this->postJson('/api/v1/undo/'.str_repeat('A', 43))->assertNotFound();
    $stored = app(WorkspaceScope::class)->run($this->ctx, fn () => DB::table('undo_tokens')->pluck('token_hash')->all());
    expect($stored)->not->toContain($token)->and($stored)->toContain(hash('sha256', $token));
});

it('issues tokens only inside a workspace-scoped context', function () {
    expect(fn () => app(UndoTokens::class)->issue(ProbeRename::class, []))->toThrow(LogicException::class);
});

it('refuses an undo handler that is not Undoable', function () {
    expect(fn () => app(WorkspaceScope::class)->run($this->ctx, fn () => app(UndoTokens::class)->issue(stdClass::class, [])))
        ->toThrow(InvalidArgumentException::class);
});

it('re-authorises on redemption: the handler runs in a scoped context with the current role', function () {
    $token = renameWithUndo($this->ctx, $this->ws['id']);
    Tenancy::directory()->changeRole($this->ws['org_id'], $this->sub, 'guest');
    app(MembershipMirror::class)->syncFor($this->sub);

    $this->actingAs(UserProfile::query()->findOrFail($this->sub))->postJson("/api/v1/undo/{$token}")->assertOk();

    expect(ProbeRename::$contexts[0]->workspaceId)->toBe($this->ws['id'])
        ->and(ProbeRename::$contexts[0]->role)->toBe('guest');
});
