<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Models\UserProfile;

/** Read access to an account's personal settings for other modules (spec 5.5: account-level). */
final class AccountSettings
{
    // No memoising: in long-lived processes (tests, Horizon) a cached profile outlives a change.
    private function profile(string $sub): ?UserProfile
    {
        return UserProfile::query()->whereKey($sub)->first(['sub', 'email', 'locale', 'timezone', 'week_start']);
    }

    public function lastWorkspaceId(string $sub): ?string
    {
        $id = UserProfile::query()->whereKey($sub)->value('last_workspace_id');

        return is_string($id) ? $id : null;
    }

    /** @return array{weekStart: int|null, timezone: string} */
    public function preferences(string $sub): array
    {
        $row = $this->profile($sub);

        return [
            'weekStart' => $row?->week_start,
            'timezone' => $row !== null ? $row->timezone : 'UTC',
        ];
    }

    /** Where e-mail goes (ventMail sends it; it is never logged). */
    public function email(string $sub): ?string
    {
        $email = $this->profile($sub)?->email;

        return is_string($email) && $email !== '' ? $email : null;
    }

    public function locale(string $sub): string
    {
        $locale = $this->profile($sub)?->locale;

        return is_string($locale) ? $locale : (string) config('venttask.fallback_locale');
    }

    /**
     * Addresses and languages of several accounts (member lists, invitations) — never logged.
     *
     * @param  list<string>  $subs
     * @return array<string, array{email: string|null, locale: string}>
     */
    public function contacts(array $subs): array
    {
        if ($subs === []) {
            return [];
        }

        return UserProfile::query()->whereIn('sub', $subs)->get(['sub', 'email', 'locale'])
            ->mapWithKeys(fn (UserProfile $p): array => [(string) $p->sub => ['email' => is_string($p->email) && $p->email !== '' ? $p->email : null, 'locale' => is_string($p->locale) ? $p->locale : 'en']])
            ->all();
    }
}
