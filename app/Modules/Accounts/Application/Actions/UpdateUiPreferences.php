<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Domain\Models\UserProfile;
use Illuminate\Support\Facades\DB;

/**
 * Appearance (M6.1, Figma 135:16061): ventTask's own per-person settings in user_profiles.ui_prefs —
 * theme, density, date format, toast time, reduced motion. The same on every device; the browser
 * keeps a copy only to avoid a flash before the page arrives.
 */
final class UpdateUiPreferences
{
    public function __construct(private readonly AccountSettings $settings) {}

    /**
     * @param  array{theme?: string, density?: string, date_format?: string, toast_seconds?: int, reduce_motion?: bool|null, pomodoro?: array<string, int|bool>, duplicate?: array<string, bool>}  $changes
     * @return array<string, mixed> AccountSettings::ui
     */
    public function handle(string $sub, array $changes): array
    {
        DB::transaction(function () use ($sub, $changes): void {
            $profile = UserProfile::query()->lockForUpdate()->findOrFail($sub);
            /** @var array<string, mixed> $prefs */
            $prefs = is_array($profile->getAttribute('ui_prefs')) ? $profile->getAttribute('ui_prefs') : [];
            if (isset($changes['pomodoro']) && is_array($prefs['pomodoro'] ?? null)) {
                $changes['pomodoro'] = [...$prefs['pomodoro'], ...$changes['pomodoro']]; // M6.10: the switches stay when only the lengths come
            }
            if (isset($changes['duplicate']) && is_array($prefs['duplicate'] ?? null)) {
                $changes['duplicate'] = [...$prefs['duplicate'], ...$changes['duplicate']]; // M6.13: the other ticks stay
            }
            $profile->forceFill(['ui_prefs' => [...$prefs, ...array_intersect_key($changes, array_flip(AccountSettings::UI_KEYS))]])->save();
        });

        return $this->settings->ui($sub);
    }
}
