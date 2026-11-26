<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use RuntimeException;

final class SignInWithVentSso
{
    public function __construct(private readonly MembershipMirror $memberships) {}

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

        // Name and e-mail follow ventSSO; locale and timezone are the user's own after the first sign-in.
        $profile->fill(['name' => $ventUser->getName(), 'email' => $ventUser->getEmail()])->save();

        $this->memberships->syncFor($sub);

        return $profile;
    }

    private static function claimedLocale(mixed $claim): ?SupportedLocale
    {
        return is_string($claim) ? SupportedLocale::tryFrom(strtolower(substr($claim, 0, 2))) : null;
    }
}
