<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Localization\Domain\SupportedLocale;
use DateTimeZone;

/**
 * M6.13 (H42, owner 2026-12-01): the profile mirror of ventSSO — name, display name (or nickname),
 * photo, job title, department, time zone and language. A claim that is present overwrites the
 * mirror; an absent one leaves it as it is (ventSSO leaves out what the person did not fill in or
 * share). ventSSO owns the time zone and the language: a valid `zoneinfo` / `locale` wins over the
 * local choice and is remembered as ventSSO's (sso_timezone, sso_locale). When the source is
 * complete (a sign-in's claims) and gives none, the local value is the person's own again.
 *
 * Two sources, two vocabularies (review S4): the sign-in claims use the OIDC names (name, nickname,
 * picture, zoneinfo, locale, job_title, department); the Admin API user (ventSSO v1.12 UserResource,
 * PR #46) has name, display_name, locale, zoneinfo, job_title, department, version — no photo, so a
 * refresh keeps the photo of the last sign-in. The e-mail is mirrored only at sign-in.
 *
 * The caller saves (sign-in) or this saves (webhook refresh). Never logs a value (personal data).
 */
final class MirrorVentSsoProfile
{
    /** @param  array<string, mixed>  $claims  OIDC claims or the Admin API's user object */
    public function apply(UserProfile $profile, array $claims, bool $complete): UserProfile
    {
        $text = fn (string $key, int $max = 255): ?string => is_string($claims[$key] ?? null) && trim($claims[$key]) !== '' ? mb_substr(trim($claims[$key]), 0, $max) : null;

        $changes = [];
        if (($name = $text('name')) !== null) {
            $changes['name'] = $name;
        }
        if (($display = $text('display_name') ?? $text('nickname')) !== null) {
            $changes['display_name'] = $display;
        }
        foreach (['job_title', 'department'] as $key) {
            if (($value = $text($key)) !== null) {
                $changes[$key] = $value;
            }
        }
        $picture = $text('picture', 2048);
        if ($picture !== null && str_starts_with(strtolower($picture), 'https://') && filter_var($picture, FILTER_VALIDATE_URL) !== false) {
            $changes['photo_url'] = $picture;
        }

        $zone = self::zone($claims['zoneinfo'] ?? null);
        if ($zone !== null) {
            $changes['timezone'] = $zone;
            $changes['sso_timezone'] = $zone;
        } elseif ($complete || array_key_exists('zoneinfo', $claims)) {
            // The Admin API (ventSSO v1.12 UserResource) always names zoneinfo: null there means ventSSO has none.
            $changes['sso_timezone'] = null;
        }
        $locale = self::locale($claims['locale'] ?? null);
        if ($locale !== null) {
            $changes['locale'] = $locale;
            $changes['sso_locale'] = $locale;
        } elseif ($complete || array_key_exists('locale', $claims)) {
            // The Admin API always names the locale: null there means ventSSO has none.
            $changes['sso_locale'] = null;
        }

        return $profile->forceFill($changes);
    }

    private static function zone(mixed $claim): ?string
    {
        return is_string($claim) && in_array($claim, DateTimeZone::listIdentifiers(), true) ? $claim : null;
    }

    private static function locale(mixed $claim): ?string
    {
        return is_string($claim) ? SupportedLocale::tryFrom(strtolower(substr($claim, 0, 2)))?->value : null;
    }
}
