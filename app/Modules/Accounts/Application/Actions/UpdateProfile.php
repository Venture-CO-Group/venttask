<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Support\Facades\DB;

/** Personal settings are account-level (spec 5.5, 13.6): the same in every workspace. */
final class UpdateProfile
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array{locale?: string, timezone?: string, week_start?: int|null}  $changes
     * @return array{locale: string, week_start: int|null, timezone: string}
     */
    public function handle(string $sub, array $changes): array
    {
        $profile = DB::transaction(function () use ($sub, $changes): UserProfile {
            $profile = UserProfile::query()->lockForUpdate()->findOrFail($sub);
            $profile->forceFill(array_intersect_key($changes, array_flip(['locale', 'timezone', 'week_start'])));

            $changed = $profile->getDirty();
            if ($changed !== []) {
                $before = array_intersect_key($profile->getOriginal(), $changed);
                $profile->save();
                $this->audit->record('profile.updated', null, 'user_profile', $sub, $before, $changed, $sub);
            }

            return $profile;
        });

        return [
            'locale' => $profile->locale,
            'week_start' => $profile->week_start,
            'timezone' => $profile->timezone,
        ];
    }
}
