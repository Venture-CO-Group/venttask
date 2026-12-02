<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Shorthands for the /api/v1/w/{slug} JSON API in feature tests. */
final class Api
{
    /** A workspace with one account per role: ['ws' => …, 'owner' => sub, 'admin' => …, 'member' => …, 'member2' => …, 'guest' => …]. */
    public static function team(string $name = 'Alpha', string $locale = 'en'): array
    {
        $subs = [];
        foreach (['owner', 'admin', 'member', 'member2', 'guest'] as $role) {
            $subs[$role] = Tenancy::sub();
            Tenancy::profile($subs[$role], $locale);
        }
        $ws = Tenancy::workspace($name, [
            $subs['owner'] => 'owner', $subs['admin'] => 'admin', $subs['member'] => 'member',
            $subs['member2'] => 'member', $subs['guest'] => 'guest',
        ]);

        return ['ws' => $ws, ...$subs];
    }

    public static function user(string $sub): UserProfile
    {
        return UserProfile::query()->findOrFail($sub);
    }

    public static function url(array $ws, string $path): string
    {
        return '/api/v1/w/'.$ws['slug'].'/'.ltrim($path, '/');
    }

    /** @return array<string, string> */
    public static function key(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    /** @return array<string, string> */
    public static function ifMatch(int $version): array
    {
        return ['If-Match' => '"'.$version.'"'];
    }

    /**
     * M7.10 (ADR-0024): a description PATCH sends the task's version and the description's own.
     *
     * @return array<string, string>
     */
    public static function ifMatchDescription(int $version, int $descriptionVersion = 1): array
    {
        return ['If-Match' => '"'.$version.'"', 'If-Match-Description' => '"'.$descriptionVersion.'"'];
    }

    /** Runs raw SQL as the given member inside the workspace scope (RLS applies, as in a request). */
    public static function inScope(array $ws, string $sub, Closure $callback, string $role = 'owner'): mixed
    {
        return app(WorkspaceScope::class)->run(WorkspaceContext::scoped($sub, $ws['id'], $role), $callback);
    }

    public static function addToProject(array $ws, string $owner, string $projectId, string $sub, string $role): void
    {
        self::inScope($ws, $owner, fn () => DB::table('project_members')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $ws['id'], 'project_id' => $projectId,
            'sub' => $sub, 'role' => $role, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
