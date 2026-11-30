<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use App\Modules\Accounts\Domain\Models\UserProfile;

/** The account's own profile and settings, for the personal data export. */
final class ProfileData implements PersonalDataSource
{
    public function section(): string
    {
        return 'profile';
    }

    public function for(string $sub): array
    {
        $p = UserProfile::query()->find($sub);

        return $p === null ? [] : [
            'id' => $p->sub, 'name' => $p->name, 'email' => $p->email, 'language' => $p->locale,
            'timezone' => $p->timezone, 'week_start' => $p->week_start, 'created_at' => $p->getAttribute('created_at')?->toIso8601String(),
            // M6.1
            'display_name' => $p->getAttribute('display_name'), 'job_title' => $p->getAttribute('job_title'),
            'department' => $p->getAttribute('department'), 'about' => $p->getAttribute('bio'),
            'appearance' => $p->getAttribute('ui_prefs'),
            'out_of_office' => app(OutOfOffice::class)->mine($sub),
        ];
    }
}
