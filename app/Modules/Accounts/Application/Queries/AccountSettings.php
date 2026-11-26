<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Models\UserProfile;

/** Read access to an account's personal settings for other modules (spec 5.5: account-level). */
final class AccountSettings
{
    public function lastWorkspaceId(string $sub): ?string
    {
        $id = UserProfile::query()->whereKey($sub)->value('last_workspace_id');

        return is_string($id) ? $id : null;
    }

    /** @return array{weekStart: int|null, timezone: string} */
    public function preferences(string $sub): array
    {
        $row = UserProfile::query()->whereKey($sub)->first(['week_start', 'timezone']);

        return [
            'weekStart' => $row?->week_start,
            'timezone' => $row !== null ? $row->timezone : 'UTC',
        ];
    }

    public function locale(string $sub): string
    {
        $locale = UserProfile::query()->whereKey($sub)->value('locale');

        return is_string($locale) ? $locale : (string) config('venttask.fallback_locale');
    }
}
