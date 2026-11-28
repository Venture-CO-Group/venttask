<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Localization\Application\Queries\Messages;

/** Display names of accounts (user_profiles is platform-level, not a tenant table). */
final class ProfileNames
{
    public function __construct(private readonly Messages $messages) {}

    /**
     * @param  list<string>  $subs
     * @return array<string, string> sub → name (an account never signed in has none; an erased one
     *                               is "Deleted user" in the reader's language — spec 18)
     */
    public function of(array $subs): array
    {
        if ($subs === []) {
            return [];
        }

        $deleted = null;

        return UserProfile::query()->whereIn('sub', array_values(array_unique($subs)))
            ->get(['sub', 'name', 'erased_at'])
            ->mapWithKeys(function (UserProfile $p) use (&$deleted): array {
                if ($p->getAttribute('erased_at') !== null) {
                    $deleted ??= $this->messages->text(app()->getLocale(), 'people.deleted');

                    return [$p->sub => $deleted];
                }

                return [$p->sub => (string) $p->name];
            })
            ->all();
    }
}
