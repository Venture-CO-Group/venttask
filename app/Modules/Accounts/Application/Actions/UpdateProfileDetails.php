<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Application\Queries\ProfileDetails;
use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Accounts\Domain\ProfileFieldReadOnly;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\VersionConflict;
use Illuminate\Support\Facades\DB;

/**
 * Settings · Profile (M6.1, rule 3): name, display name, job title and department belong to ventSSO —
 * written there first (IdentityDirectory::updateProfile), mirrored into user_profiles only after it
 * took them. `bio` is ventTask's own. One person edits only their own profile (the sub is the
 * session's); If-Match on profile_version keeps two tabs from overwriting each other.
 */
final class UpdateProfileDetails
{
    public function __construct(
        private readonly IdentityDirectory $directory,
        private readonly ProfileDetails $details,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array<string, string|null>  $changes  name, display_name, job_title, department, bio
     * @return array<string, mixed> the profile as ProfileDetails::view shows it
     */
    public function handle(string $sub, array $changes, int $version, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($sub, $changes, $version, $idempotencyKey): array {
            $profile = UserProfile::query()->lockForUpdate()->findOrFail($sub);
            if ((int) $profile->getAttribute('profile_version') !== $version) {
                throw new VersionConflict(ProfileDetails::view($profile), (int) $profile->getAttribute('profile_version'));
            }

            $changes = array_map(fn (?string $v): ?string => $v === null || trim($v) === '' ? null : trim($v), $changes);
            $changed = array_filter($changes, fn (?string $v, string $k): bool => $profile->getAttribute($k) !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                return ProfileDetails::view($profile);
            }

            $refused = array_values(array_diff(array_keys($changed), $this->details->writable()));
            if ($refused !== []) {
                throw new ProfileFieldReadOnly($refused);
            }

            $sso = array_intersect_key($changed, array_flip(ProfileDetails::FORM_FIELDS));
            if ($sso !== []) {
                // ventSSO first: if it refuses, nothing changes here (the client puts the field back).
                // The client's key is namespaced (app, action, person) before it leaves (final M6 review, S5).
                $this->directory->updateProfile($sub, $sso, 'venttask:profile:'.$sub.':'.hash('sha256', $idempotencyKey));
            }

            $before = array_intersect_key($profile->getAttributes(), $changed);
            $profile->forceFill([...$changed, 'profile_version' => $version + 1])->save();
            // Identifiers only in the log: the values themselves are personal data.
            $this->audit->record('profile.details_updated', null, 'user_profile', $sub, ['fields' => array_keys($before)], ['fields' => array_keys($changed)], $sub);

            return ProfileDetails::view($profile);
        });
    }
}
