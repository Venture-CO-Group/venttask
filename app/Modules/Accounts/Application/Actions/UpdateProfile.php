<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Models\UserProfile;

/** Personal settings are account-level (spec 5.5, 13.6): the same in every workspace. */
final class UpdateProfile
{
    /**
     * @param  array{locale?: string, timezone?: string, week_start?: int|null}  $changes
     * @return array{locale: string, week_start: int|null, timezone: string}
     */
    public function handle(string $sub, array $changes): array
    {
        $profile = UserProfile::query()->findOrFail($sub);
        // TODO M0.6: audit entry (profile.updated) with before/after.
        $profile->forceFill(array_intersect_key($changes, array_flip(['locale', 'timezone', 'week_start'])))->save();

        return [
            'locale' => $profile->locale,
            'week_start' => $profile->week_start,
            'timezone' => $profile->timezone,
        ];
    }
}
