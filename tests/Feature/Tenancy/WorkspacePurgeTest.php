<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Tenancy\Application\Actions\PurgeWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * M6.12 (spec 18): 30 days after deletion the daily purge erases the workspace — every tenant row,
 * its files in the storage, its search documents, its cached data — keeping only the append-only
 * audit trail and a tombstone row that stops the ventSSO organisation from coming back. The purge
 * runs as the owner role, so this file commits its rows (no DatabaseTransactions) and cleans up.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-01 10:00:00 UTC'));
    $this->owner = DB::connection('pgsql_owner');
    // Counts the erasures and can fail one (an interrupted purge) or run something in between.
    $this->storage = new class extends FakeFileStorage
    {
        public int $wipes = 0;

        public ?Closure $onWipe = null;

        public function deleteWorkspace(string $workspaceId): void
        {
            $this->wipes++;
            if ($this->onWipe !== null) {
                ($this->onWipe)($this->wipes);
            }
            parent::deleteWorkspace($workspaceId);
        }
    };
    app()->instance(FileStorage::class, $this->storage);
    $this->search = new class implements SearchIndex
    {
        /** @var list<string> */
        public array $erased = [];

        public function configure(): void {}

        public function upsert(string $index, array $documents): void {}

        public function delete(string $index, array $ids): void {}

        public function deleteWorkspace(string $workspaceId): void
        {
            $this->erased[] = $workspaceId;
        }

        public function search(string $sub, array $roles, string $query, int $limit): array
        {
            return ['tasks' => [], 'projects' => [], 'docs' => []];
        }
    };
    app()->instance(SearchIndex::class, $this->search);

    $this->t = Api::team('Alpha');
    $this->other = Api::team('Bravo');
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data');
    $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $project['id'], 'assignee_sub' => $this->t['member']], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Looks good']]]]]], Api::key());
    $fileId = (string) Str::ulid();
    $this->key = "{$this->ws['id']}/{$task['id']}/{$fileId}";
    $this->owner->table('files')->insert(['id' => $fileId, 'workspace_id' => $this->ws['id'], 'task_id' => $task['id'], 'uploaded_by' => $this->t['owner'], 'name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 3, 'storage_key' => $this->key, 'upload_status' => 'complete', 'scan_status' => 'clean', 'created_at' => now(), 'updated_at' => now()]);
    $this->storage->put($this->key, 'pdf', 'application/pdf');
    $this->otherKey = "{$this->other['ws']['id']}/x/y";
    $this->storage->put($this->otherKey, 'keep', 'text/plain');
});

afterEach(function () {
    foreach ([$this->t['ws']['id'], $this->other['ws']['id']] as $id) {
        $this->owner->table('workspaces')->where('id', $id)->delete(); // cascades; the audit trail stays (append-only)
    }
    $this->owner->table('user_profiles')->whereIn('sub', [...array_values(array_filter($this->t, 'is_string')), ...array_values(array_filter($this->other, 'is_string'))])->delete();
});

/** @return array<string, int> tenant table => rows of this workspace (only the non-empty ones) */
function purgeLeftovers(object $owner, string $workspaceId): array
{
    $left = [];
    foreach ($owner->select("select c.table_name from information_schema.columns c join information_schema.tables t using (table_schema, table_name)
                             where c.table_schema = 'public' and c.column_name = 'workspace_id' and t.table_type = 'BASE TABLE'") as $row) {
        $count = $owner->table($row->table_name)->where('workspace_id', $workspaceId)->count();
        if ($count > 0) {
            $left[$row->table_name] = $count;
        }
    }

    return $left;
}


it('erases a workspace deleted more than 30 days ago — rows, files, search documents — and keeps the audit trail and a tombstone', function () {
    $this->owner->table('account_org_guests')->insertOrIgnore(['org_id' => $this->ws['org_id'], 'sub' => $this->t['guest'], 'created_at' => now()]);
    $this->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
    expect(array_keys(purgeLeftovers($this->owner, $this->ws['id'])))->toContain('tasks', 'projects', 'files', 'workspace_members');

    $this->travelTo(new DateTimeImmutable('2026-12-30 10:00:00 UTC'));
    Artisan::call('workspaces:purge-deleted');
    expect(trim(Artisan::output()))->toBe('purged 0')->and($this->storage->exists($this->key))->toBeTrue();

    $this->travelTo(new DateTimeImmutable('2026-12-31 10:00:01 UTC'));
    Artisan::call('workspaces:purge-deleted');
    expect(trim(Artisan::output()))->toBe('purged 1');

    expect(array_keys(purgeLeftovers($this->owner, $this->ws['id'])))->toBe(['audit_logs'])
        ->and($this->owner->table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'workspace.purged')->pluck('actor_sub')->all())->toBe(['system:purge'])
        ->and($this->storage->exists($this->key))->toBeFalse()
        ->and($this->storage->exists($this->otherKey))->toBeTrue()
        // Review S1: erased before and again after the rows (late writers).
        ->and($this->storage->wipes)->toBe(2)
        ->and($this->search->erased)->toBe([$this->ws['id'], $this->ws['id']])
        // Review S6: the organisation's guest marks go with it.
        ->and($this->owner->table('account_org_guests')->where('org_id', $this->ws['org_id'])->count())->toBe(0);
    $tombstone = $this->owner->table('workspaces')->where('id', $this->ws['id'])->first();
    expect($tombstone->purged_at)->not->toBeNull()->and($tombstone->purge_started_at)->not->toBeNull()
        ->and($tombstone->name)->toBe('')->and($tombstone->created_by_sub)->toBeNull()->and($tombstone->deleted_by)->toBeNull()
        ->and($tombstone->org_id)->toBe($this->ws['org_id'])->and($tombstone->slug)->toBe($this->ws['slug']);
    // The other workspace is untouched.
    expect($this->owner->table('workspace_members')->where('workspace_id', $this->other['ws']['id'])->count())->toBe(5);

    // Idempotent: nothing more to do, and no second audit row.
    Artisan::call('workspaces:purge-deleted');
    expect(trim(Artisan::output()))->toBe('purged 0')
        ->and($this->owner->table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'workspace.purged')->count())->toBe(1);
});

it('never brings the purged workspace back through a sign-in or resync (the ventSSO organisation stays)', function () {
    $this->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
    $this->travelTo(new DateTimeImmutable('2027-01-15 10:00:00 UTC'));
    Artisan::call('workspaces:purge-deleted');

    foreach (['owner', 'admin', 'guest'] as $role) {
        $memberships = app(MembershipMirror::class)->syncFor($this->t[$role]);
        expect(collect($memberships)->pluck('orgId')->all())->not->toContain($this->ws['org_id']);
    }
    expect($this->owner->table('workspaces')->where('org_id', $this->ws['org_id'])->count())->toBe(1)
        ->and($this->owner->table('workspace_members')->where('workspace_id', $this->ws['id'])->count())->toBe(0);
    $this->actingAs(Api::user($this->t['owner']))->getJson('/me/workspaces')->assertJsonPath('workspaces', []);
    $this->getJson('/api/v1/me/deleted-workspaces')->assertJsonPath('data', []);
});

it('never purges a live workspace through the daily path', function () {
    expect(fn () => app(PurgeWorkspaces::class)->purge($this->owner, $this->ws['id'], 'system:purge'))->toThrow(LogicException::class);
    $this->travelTo(new DateTimeImmutable('2027-03-01 10:00:00 UTC'));
    Artisan::call('workspaces:purge-deleted');
    expect($this->owner->table('tasks')->where('workspace_id', $this->ws['id'])->count())->toBe(1)
        ->and($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('purge_started_at'))->toBeNull();
});

describe('restore against purge — review B2', function () {
    it('a purge that stopped half-way leaves nothing restorable, and the daily job finishes it', function () {
        $this->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
        $this->storage->onWipe = function (int $n): void {
            if ($n === 1) {
                throw new RuntimeException('storage unreachable');
            }
        };
        expect(fn () => app(PurgeWorkspaces::class)->purge($this->owner, $this->ws['id'], 'system:purge'))->toThrow(RuntimeException::class);
        expect($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('purge_started_at'))->not->toBeNull()
            ->and($this->owner->table('tasks')->where('workspace_id', $this->ws['id'])->count())->toBe(1); // nothing erased yet

        $this->actingAs(Api::user($this->t['owner']))->getJson('/api/v1/me/deleted-workspaces')->assertJsonPath('data', []);
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertNotFound();
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/exports", [], Api::key())->assertNotFound();

        // Day 2 of 30: the daily job still takes the started purge and finishes it.
        $this->travelTo(new DateTimeImmutable('2026-12-02 03:35:00 UTC'));
        Artisan::call('workspaces:purge-deleted');
        expect(trim(Artisan::output()))->toBe('purged 1')
            ->and(array_keys(purgeLeftovers($this->owner, $this->ws['id'])))->toBe(['audit_logs']);
    });

    it('an interrupted ops purge is not restorable either, and the daily job finishes it', function () {
        $this->storage->onWipe = function (int $n): void {
            if ($n === 2) {
                throw new RuntimeException('storage unreachable');
            }
        };
        expect(fn () => Artisan::call('workspaces:purge', ['workspace' => $this->ws['slug'], '--now' => true, '--confirm' => $this->ws['slug'], '--reason' => 'test']))
            ->toThrow(RuntimeException::class);
        expect($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('purged_at'))->toBeNull();

        $this->actingAs(Api::user($this->t['owner']))->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertNotFound();
        Artisan::call('workspaces:purge-deleted');
        expect(trim(Artisan::output()))->toBe('purged 1');
    });

    it('a restore that came first wins: the purge then refuses a live workspace and erases nothing', function () {
        $this->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
        $this->postJson("/api/v1/me/deleted-workspaces/{$this->ws['id']}/restore", [], Api::key())->assertOk();

        expect(fn () => app(PurgeWorkspaces::class)->purge($this->owner, $this->ws['id'], 'system:purge'))->toThrow(LogicException::class);
        expect($this->owner->table('tasks')->where('workspace_id', $this->ws['id'])->count())->toBe(1)
            ->and($this->storage->exists($this->key))->toBeTrue()
            ->and($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('purge_started_at'))->toBeNull();
    });

    it('a workspace brought back under a running purge is never marked purged, nor audited as such', function () {
        $this->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
        // Something clears deleted_at while the purge is erasing (RestoreWorkspace itself cannot: the mark stops it).
        $this->storage->onWipe = function (int $n): void {
            if ($n === 2) {
                $this->owner->table('workspaces')->where('id', $this->ws['id'])->update(['deleted_at' => null]);
            }
        };

        expect(fn () => app(PurgeWorkspaces::class)->purge($this->owner, $this->ws['id'], 'system:purge'))->toThrow(RuntimeException::class);
        expect($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('purged_at'))->toBeNull()
            ->and($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('name'))->toBe('Alpha')
            ->and($this->owner->table('audit_logs')->where('workspace_id', $this->ws['id'])->where('action', 'workspace.purged')->count())->toBe(0);
    });
});

describe('workspaces:purge — ops, owner decision 2026-12-01', function () {
    it('refuses without --now, the exact slug or a reason, and touches nothing', function () {
        $ok = ['--now' => true, '--confirm' => $this->ws['slug'], '--reason' => 'test'];
        expect(Artisan::call('workspaces:purge', ['workspace' => $this->ws['slug'], ...$ok, '--now' => false]))->toBe(1)
            ->and(Artisan::call('workspaces:purge', ['workspace' => $this->ws['id'], ...$ok, '--confirm' => 'alpha']))->toBe(1)
            ->and(Artisan::call('workspaces:purge', ['workspace' => $this->ws['id'], '--now' => true, '--reason' => 'test']))->toBe(1)
            ->and(Artisan::call('workspaces:purge', ['workspace' => $this->ws['id'], '--now' => true, '--confirm' => $this->ws['slug']]))->toBe(1)
            ->and(Artisan::call('workspaces:purge', ['workspace' => $this->ws['id'], ...$ok, '--reason' => '   ']))->toBe(1)
            ->and(Artisan::call('workspaces:purge', ['workspace' => 'no-such-workspace', '--now' => true, '--confirm' => 'no-such-workspace', '--reason' => 'test']))->toBe(1);
        expect($this->owner->table('workspaces')->where('id', $this->ws['id'])->value('deleted_at'))->toBeNull()
            ->and($this->storage->exists($this->key))->toBeTrue();
    });

    it('deletes and erases a live workspace at once with the same purge, audited as ops with reason and operator; a rerun is a no-op', function () {
        expect(Artisan::call('workspaces:purge', ['workspace' => $this->ws['slug'], '--now' => true, '--confirm' => $this->ws['slug'], '--reason' => 'customer asked (ticket 42)', '--operator' => 'tamas']))->toBe(0)
            ->and(trim(Artisan::output()))->toBe("purged {$this->ws['id']}");

        $audit = $this->owner->table('audit_logs')->where('workspace_id', $this->ws['id'])->whereIn('action', ['workspace.deleted', 'workspace.purged'])->get();
        expect(array_keys(purgeLeftovers($this->owner, $this->ws['id'])))->toBe(['audit_logs'])
            ->and($this->storage->exists($this->key))->toBeFalse()
            ->and($this->storage->exists($this->otherKey))->toBeTrue()
            ->and($this->search->erased)->toBe([$this->ws['id'], $this->ws['id']])
            ->and($audit->pluck('actor_sub')->unique()->values()->all())->toBe(['ops'])
            ->and($audit->count())->toBe(2);
        foreach ($audit as $row) {
            $after = json_decode((string) $row->after, true);
            expect($after)->toMatchArray(['reason' => 'customer asked (ticket 42)', 'operator' => 'tamas'])
                ->and($after['os_user'])->toBeString()->not->toBe('');
        }

        expect(Artisan::call('workspaces:purge', ['workspace' => $this->ws['id'], '--now' => true, '--confirm' => $this->ws['slug'], '--reason' => 'again']))->toBe(0)
            ->and(trim(Artisan::output()))->toBe("already purged {$this->ws['id']}");
        $this->actingAs(Api::user($this->t['admin']))->get("/w/{$this->ws['slug']}")->assertNotFound();
    });
});
