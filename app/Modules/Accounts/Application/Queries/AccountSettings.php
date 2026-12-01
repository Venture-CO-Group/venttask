<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Domain\Models\UserProfile;

/** Read access to an account's personal settings for other modules (spec 5.5: account-level). */
final class AccountSettings
{
    /** ventTask's own appearance settings in ui_prefs (M6.1). */
    public const UI_KEYS = ['theme', 'density', 'date_format', 'toast_seconds', 'reduce_motion', 'pomodoro', 'duplicate'];

    /**
     * M6.13 (owner, 2026-12-01; H51 (2)): what the task duplicate dialog copies, ticked as the person
     * last left it — on the account, so every device opens it the same (Figma 139:19635 defaults).
     */
    public const DUPLICATE = ['description' => true, 'subtasks' => true, 'assignee' => false, 'dates' => true, 'labels' => true, 'followers' => false, 'projects' => true];

    /** M6.4 U7: the Pomodoro's lengths in minutes and the focus rounds before a long break (Appearance). */
    public const POMODORO = ['focus' => 25, 'short' => 5, 'long' => 15, 'rounds' => 4];

    /** M6.10 (Figma 155:26096): the popover's switches — book focus rounds to the task, a sound, auto-start. */
    public const POMODORO_SWITCHES = ['log' => true, 'sound' => true, 'auto_start' => false];

    /** @var array<string, array{0: int, 1: int}> each length's allowed range */
    public const POMODORO_RANGES = ['focus' => [5, 90], 'short' => [1, 30], 'long' => [5, 60], 'rounds' => [2, 8]];

    public const THEMES = ['dark', 'light', 'system'];

    public const DENSITIES = ['comfortable', 'compact'];

    public const DATE_FORMATS = ['auto', 'medium', 'iso'];

    /** How long a pop-up stays; an undo toast never less than 8 s (spec, rule 4). */
    public const TOAST_SECONDS = [4, 6, 8, 12, 20];

    public function __construct(private readonly IdentityDirectory $directory) {}

    // No memoising: in long-lived processes (tests, Horizon) a cached profile outlives a change.
    private function profile(string $sub): ?UserProfile
    {
        return UserProfile::query()->whereKey($sub)->first(['sub', 'email', 'locale', 'timezone', 'week_start', 'sso_locale', 'sso_timezone']);
    }

    public function lastWorkspaceId(string $sub): ?string
    {
        $id = UserProfile::query()->whereKey($sub)->value('last_workspace_id');

        return is_string($id) ? $id : null;
    }

    /** @return array{weekStart: int|null, timezone: string, theme: string, density: string, dateFormat: string, toastSeconds: int, reduceMotion: bool|null, lightTheme: bool, pomodoro: array{focus: int, short: int, long: int, rounds: int, log: bool, sound: bool, auto_start: bool}, duplicate: array<string, bool>, sso: array{locale: bool, timezone: bool}} */
    public function preferences(string $sub): array
    {
        $row = $this->profile($sub);
        $ui = $this->ui($sub);

        return [
            'weekStart' => $row?->week_start,
            'timezone' => $row !== null ? $row->timezone : 'UTC',
            'theme' => $ui['theme'],
            'density' => $ui['density'],
            'dateFormat' => $ui['date_format'],
            'toastSeconds' => $ui['toast_seconds'],
            'reduceMotion' => $ui['reduce_motion'],
            // U5: offered only while the owner has the light theme switched on (H43).
            'lightTheme' => self::lightThemeOn(),
            'pomodoro' => $ui['pomodoro'],
            'duplicate' => $ui['duplicate'],
            // M6.13 (H42): ventSSO's time zone / language, changed only there (unless it takes the change from here).
            'sso' => $this->ssoOwned($row),
        ];
    }

    /** @return array{locale: bool, timezone: bool} which of the two come from ventSSO and can be changed only there */
    private function ssoOwned(?UserProfile $row): array
    {
        $writable = $row === null ? [] : $this->directory->writableProfileFields();
        $owned = fn (string $column, string $field): bool => is_string($row?->getAttribute($column)) && $row->getAttribute($column) !== '' && ! in_array($field, $writable, true);

        return ['locale' => $owned('sso_locale', 'locale'), 'timezone' => $owned('sso_timezone', 'timezone')];
    }

    /**
     * The theme to paint first (M6.2, H43): "system" is resolved from the browser's
     * Sec-CH-Prefers-Color-Scheme hint when it sent one (Chromium, asked for by SecurityHeaders) —
     * otherwise dark, and the browser corrects it at once. Only `light` or `dark` ever comes back.
     */
    public static function paintedTheme(string $theme, ?string $hint): string
    {
        if ($theme === 'system') {
            return self::lightThemeOn() && trim((string) $hint, '" ') === 'light' ? 'light' : 'dark';
        }

        return $theme === 'light' && self::lightThemeOn() ? 'light' : 'dark';
    }

    public static function lightThemeOn(): bool
    {
        return (bool) config('venttask.features.light_theme');
    }

    /**
     * The appearance settings with their defaults; a stored "light" reads as dark while the light
     * theme is switched off (the choice comes back when it is on again).
     *
     * @return array{theme: string, density: string, date_format: string, toast_seconds: int, reduce_motion: bool|null, pomodoro: array{focus: int, short: int, long: int, rounds: int, log: bool, sound: bool, auto_start: bool}, duplicate: array<string, bool>}
     */
    public function ui(string $sub): array
    {
        $raw = UserProfile::query()->whereKey($sub)->value('ui_prefs');
        $prefs = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $pick = fn (string $key, array $allowed, mixed $default): mixed => in_array($prefs[$key] ?? null, $allowed, true) ? $prefs[$key] : $default;
        $theme = $pick('theme', self::THEMES, 'dark');

        return [
            'theme' => $theme === 'light' && ! self::lightThemeOn() ? 'dark' : $theme,
            'density' => $pick('density', self::DENSITIES, 'comfortable'),
            'date_format' => $pick('date_format', self::DATE_FORMATS, 'auto'),
            'toast_seconds' => $pick('toast_seconds', self::TOAST_SECONDS, 8),
            'reduce_motion' => is_bool($prefs['reduce_motion'] ?? null) ? $prefs['reduce_motion'] : null,
            'pomodoro' => self::pomodoro($prefs['pomodoro'] ?? null),
            'duplicate' => self::duplicate($prefs['duplicate'] ?? null),
        ];
    }

    /** @return array<string, bool> the stored ticks over the defaults (an unknown or non-boolean one is ignored) */
    public static function duplicate(mixed $stored): array
    {
        $out = self::DUPLICATE;
        foreach (array_keys(self::DUPLICATE) as $key) {
            if (is_array($stored) && is_bool($stored[$key] ?? null)) {
                $out[$key] = $stored[$key];
            }
        }

        return $out;
    }

    /** @return array{focus: int, short: int, long: int, rounds: int, log: bool, sound: bool, auto_start: bool} the stored lengths, each in its range, else the default; the switches */
    public static function pomodoro(mixed $stored): array
    {
        $out = [...self::POMODORO, ...self::POMODORO_SWITCHES];
        foreach (self::POMODORO_SWITCHES as $key => $default) {
            $value = is_array($stored) ? ($stored[$key] ?? null) : null;
            if (is_bool($value)) {
                $out[$key] = $value;
            }
        }
        foreach (self::POMODORO_RANGES as $key => [$min, $max]) {
            $value = is_array($stored) ? ($stored[$key] ?? null) : null;
            if (is_int($value) && $value >= $min && $value <= $max) {
                $out[$key] = $value;
            }
        }

        return $out;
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
