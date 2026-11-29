<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Personal settings are account-level (spec 5.5, 13.6): the same in every workspace. */
final class UpdateProfile
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly IdentityDirectory $directory,
    ) {}

    /**
     * @param  array{locale?: string, timezone?: string, week_start?: int|null}  $changes
     * @return array{locale: string, week_start: int|null, timezone: string}
     */
    public function handle(string $sub, array $changes): array
    {
        $pushed = [];
        $profile = DB::transaction(function () use ($sub, $changes, &$pushed): UserProfile {
            $profile = UserProfile::query()->lockForUpdate()->findOrFail($sub);
            $profile->forceFill(array_intersect_key($changes, array_flip(['locale', 'timezone', 'week_start'])));

            $changed = $profile->getDirty();
            if ($changed !== []) {
                $before = array_intersect_key($profile->getOriginal(), $changed);
                $profile->save();
                $this->audit->record('profile.updated', null, 'user_profile', $sub, $before, $changed, $sub);
                $pushed = array_intersect_key($changed, array_flip(['locale', 'timezone']));
            }

            return $profile;
        });

        // M6.1: language and time zone are ventSSO's too — sent there when it can take them. The
        // switch itself never waits on it (the language changes at once); a refusal is logged.
        $pushed = array_intersect_key($pushed, array_flip($this->directory->writableProfileFields()));
        if ($pushed !== []) {
            try {
                $this->directory->updateProfile($sub, array_map(fn ($v): string => (string) $v, $pushed), 'profile:'.Str::ulid());
            } catch (Throwable $e) {
                Log::warning('identity.profile_push_failed', ['event' => 'identity.profile_push_failed', 'sub' => $sub, 'fields' => array_keys($pushed), 'error' => $e::class]);
            }
        }

        return [
            'locale' => $profile->locale,
            'week_start' => $profile->week_start,
            'timezone' => $profile->timezone,
        ];
    }
}
