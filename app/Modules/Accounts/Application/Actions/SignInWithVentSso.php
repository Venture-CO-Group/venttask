<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use RuntimeException;

final class SignInWithVentSso
{
    public function __construct(private readonly MembershipMirror $memberships) {}

    public function handle(SocialiteUser $ventUser): UserProfile
    {
        $sub = (string) $ventUser->getId();
        if ($sub === '') {
            throw new RuntimeException('ventSSO returned no sub.');
        }

        $profile = UserProfile::query()->find($sub);

        if ($profile === null) {
            $profile = new UserProfile(['sub' => $sub, 'locale' => self::supportedLocale($ventUser instanceof AbstractUser ? ($ventUser->getRaw()['locale'] ?? null) : null)]);
        }

        // Name and e-mail follow ventSSO; locale and timezone are the user's own after the first sign-in.
        $profile->fill(['name' => $ventUser->getName(), 'email' => $ventUser->getEmail()])->save();

        $this->memberships->syncFor($sub);

        return $profile;
    }

    private static function supportedLocale(mixed $claim): string
    {
        $language = is_string($claim) ? strtolower(substr($claim, 0, 2)) : '';

        /** @var list<string> $supported */
        $supported = config('venttask.locales');

        return in_array($language, $supported, true) ? $language : (string) config('venttask.fallback_locale');
    }
}
