<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Accounts\Infrastructure\SsoOrganizations;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use RuntimeException;

final class SignInWithVentSso
{
    public function __construct(
        private readonly MembershipMirror $memberships,
        private readonly SsoOrganizations $organizations,
        private readonly MirrorVentSsoProfile $mirror,
    ) {}

    /** @param  string|null  $acceptLanguage  the browser's Accept-Language, used on first sign-in only */
    public function handle(SocialiteUser $ventUser, ?string $acceptLanguage = null): UserProfile
    {
        $sub = (string) $ventUser->getId();
        if ($sub === '') {
            throw new RuntimeException('ventSSO returned no sub.');
        }

        $profile = UserProfile::query()->find($sub);

        if ($profile === null) {
            // ventSSO's locale claim first, then the browser language if it is one of the five, else en.
            $claim = $ventUser instanceof AbstractUser ? ($ventUser->getRaw()['locale'] ?? null) : null;
            $locale = self::claimedLocale($claim) ?? SupportedLocale::fromBrowser($acceptLanguage);
            $profile = new UserProfile(['sub' => $sub, 'locale' => $locale->value]);
        }

        // Name and e-mail follow ventSSO. M6.13 (H42): so do the display name, photo, job title and
        // department; ventSSO's time zone and language win over the local ones when it gives them.
        $profile->fill(['name' => $ventUser->getName(), 'email' => self::verifiedEmail($ventUser)])->forceFill(['erased_at' => null]);
        $this->mirror->apply($profile, $ventUser instanceof AbstractUser ? $ventUser->getRaw() : [], complete: true)->save();

        // ventSSO v1.11: the person's organisations come with the sign-in (`organizations` scope).
        $claim = $ventUser instanceof AbstractUser ? ($ventUser->getRaw()['organizations'] ?? null) : null;
        if (is_array($claim)) {
            $this->organizations->remember($sub, $claim);
        }

        $this->memberships->syncFor($sub);

        return $profile;
    }

    /**
     * Invitations, invite-link domains and import hand-overs trust this address (M5.6 security B1):
     * an explicit `email_verified` other than true drops it. ventSSO sends verified addresses only
     * (HUMAN-QUEUE H26), so an absent claim keeps it.
     */
    private static function verifiedEmail(SocialiteUser $ventUser): ?string
    {
        $raw = $ventUser instanceof AbstractUser ? $ventUser->getRaw() : [];
        if (array_key_exists('email_verified', $raw) && $raw['email_verified'] !== true) {
            return null;
        }

        return $ventUser->getEmail();
    }

    private static function claimedLocale(mixed $claim): ?SupportedLocale
    {
        return is_string($claim) ? SupportedLocale::tryFrom(strtolower(substr($claim, 0, 2))) : null;
    }
}
