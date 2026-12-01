<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Models\UserProfile;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * M6.4 U7 (Figma 142:22586 + dev notes): the person's Pomodoro as it stands — the phase, its round,
 * whether it runs, and how many seconds were left at a moment the server stamped (so a reload, or
 * another device, picks it up where it was). While a focus phase runs, notifications are held:
 * e-mail waits until it ends (the Inbox still collects).
 */
final class FocusSession
{
    public const PHASES = ['focus', 'short', 'long'];

    /**
     * `pinned`: M6.10 (Figma 155:26173) — up to 3 tasks picked for this focus session (ids only; the
     * page shows those of them the person still sees).
     *
     * @return array{phase: string, round: int, running: bool, left_seconds: int, at: string, task_id: string|null, pinned: list<string>}|null
     */
    public function of(string $sub): ?array
    {
        $raw = UserProfile::query()->whereKey($sub)->value('ui_prefs');
        $prefs = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $s = $prefs['focus_session'] ?? null;
        if (! is_array($s) || ! in_array($s['phase'] ?? null, self::PHASES, true) || ! is_string($s['at'] ?? null)) {
            return null;
        }

        return [
            'phase' => (string) $s['phase'],
            'round' => max(1, (int) ($s['round'] ?? 1)),
            'running' => (bool) ($s['running'] ?? false),
            'left_seconds' => max(0, (int) ($s['left_seconds'] ?? 0)),
            'at' => (string) $s['at'],
            'task_id' => is_string($s['task_id'] ?? null) ? $s['task_id'] : null,
            'pinned' => array_values(array_slice(array_filter((array) ($s['pinned'] ?? []), fn ($id): bool => is_string($id) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1), 0, 3)),
        ];
    }

    /** Until when the person's notifications are held (a running focus phase), or null. */
    public function holdUntil(string $sub, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $session = $this->of($sub);
        if ($session === null || $session['phase'] !== 'focus' || ! $session['running']) {
            return null;
        }
        $end = CarbonImmutable::parse($session['at'])->addSeconds($session['left_seconds'])->toDateTimeImmutable();

        return $end > $now ? $end : null;
    }
}
