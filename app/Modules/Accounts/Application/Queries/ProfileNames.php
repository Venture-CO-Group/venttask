<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Models\UserProfile;

/** Display names of accounts (user_profiles is platform-level, not a tenant table). */
final class ProfileNames
{
    /**
     * @param  list<string>  $subs
     * @return array<string, string> sub → name (an account never signed in has none)
     */
    public function of(array $subs): array
    {
        if ($subs === []) {
            return [];
        }

        return UserProfile::query()->whereIn('sub', array_values(array_unique($subs)))
            ->pluck('name', 'sub')
            ->map(fn ($name): string => (string) $name)
            ->all();
    }
}
