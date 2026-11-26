<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Test helpers that go through the same server-side paths as production: ventSSO (Fake)
 * owns organisations and memberships, MembershipMirror copies them into workspace_members.
 */
final class Tenancy
{
    public static function directory(): FakeIdentityDirectory
    {
        $directory = app(IdentityDirectory::class);
        assert($directory instanceof FakeIdentityDirectory);

        return $directory;
    }

    public static function sub(): string
    {
        return 'sub-'.Str::lower((string) Str::ulid());
    }

    /** Creates a profile row as the OIDC callback would. */
    public static function profile(string $sub, string $locale = 'en'): void
    {
        DB::table('user_profiles')->insert([
            'sub' => $sub,
            'name' => 'Test '.$sub,
            'email' => $sub.'@example.test',
            'locale' => $locale,
            'timezone' => 'UTC',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * An organisation in ventSSO with the given members, mirrored into ventTask.
     *
     * @param  array<string, string>  $members  sub => role
     * @return array{id: string, slug: string, org_id: string}
     */
    public static function workspace(string $name, array $members): array
    {
        $directory = self::directory();
        $subs = array_keys($members);
        $orgId = $directory->createOrganization($subs[0], $name, 'en');

        foreach ($members as $sub => $role) {
            $directory->changeRole($orgId, $sub, $role);
        }

        $mirrored = [];
        foreach ($subs as $sub) {
            $mirrored = app(MembershipMirror::class)->syncFor($sub);
        }

        foreach ($mirrored as $membership) {
            if ($membership->orgId === $orgId) {
                return ['id' => $membership->workspaceId, 'slug' => $membership->slug, 'org_id' => $orgId];
            }
        }

        throw new \RuntimeException('Workspace was not mirrored.');
    }

    /** Adds an account to an existing workspace in ventSSO and mirrors it. */
    public static function join(array $workspace, string $sub, string $role): void
    {
        self::directory()->changeRole($workspace['org_id'], $sub, $role);
        app(MembershipMirror::class)->syncFor($sub);
    }
}
