<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Models\UserProfile;

/**
 * Settings · Profile (M6.1, Figma 135:15751): the mirror of the ventSSO profile plus ventTask's own
 * `bio`, which fields ventSSO can write today, and where the rest is edited (ventSSO, with a way back).
 */
final class ProfileDetails
{
    /** The profile form's ventSSO fields (the language and time zone live on the Appearance tab). */
    public const FORM_FIELDS = ['name', 'display_name', 'job_title', 'department'];

    public function __construct(private readonly IdentityDirectory $directory) {}

    /**
     * @return array{name: string|null, display_name: string|null, email: string|null, photo_url: string|null, job_title: string|null, department: string|null, bio: string|null, version: int, writable: list<string>, sso: array{profile: string, security: string, privacy: string}}
     */
    public function of(string $sub, string $returnTo): array
    {
        $p = UserProfile::query()->findOrFail($sub);

        return [
            ...self::view($p),
            'writable' => $this->writable(),
            'sso' => self::ssoLinks($returnTo),
        ];
    }

    /**
     * @return array{name: string|null, display_name: string|null, email: string|null, photo_url: string|null, job_title: string|null, department: string|null, bio: string|null, version: int}
     */
    public static function view(UserProfile $p): array
    {
        $text = fn (string $key): ?string => is_string($v = $p->getAttribute($key)) && $v !== '' ? $v : null;

        return [
            'name' => $text('name'),
            'display_name' => $text('display_name'),
            'email' => $text('email'),
            'photo_url' => $text('photo_url'),
            'job_title' => $text('job_title'),
            'department' => $text('department'),
            'bio' => $text('bio'),
            'version' => (int) $p->getAttribute('profile_version'),
        ];
    }

    /** @return list<string> the form fields that can be saved from ventTask (bio always: it is ours) */
    public function writable(): array
    {
        $sso = array_values(array_intersect(self::FORM_FIELDS, $this->directory->writableProfileFields()));

        return [...$sso, 'bio'];
    }

    /** @return array{profile: string, security: string, privacy: string} ventSSO's own pages, with the way back here */
    public static function ssoLinks(string $returnTo): array
    {
        $base = rtrim((string) config('services.ventsso.base_url'), '/');
        $query = '?return_to='.rawurlencode($returnTo);

        return ['profile' => $base.'/account/profile'.$query, 'security' => $base.'/account/security'.$query, 'privacy' => $base.'/account/privacy'.$query];
    }
}
