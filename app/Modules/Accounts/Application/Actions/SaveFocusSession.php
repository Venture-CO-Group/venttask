<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Application\Queries\FocusSession;
use App\Modules\Accounts\Domain\Models\UserProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * M6.4 U7: the person's own Pomodoro state in ui_prefs.focus_session — the client says the phase,
 * round, whether it runs and the seconds left; the server stamps the moment (dev note 2: the state
 * survives a reload, its clock is the server's). A null phase ends the session.
 */
final class SaveFocusSession
{
    public function __construct(private readonly FocusSession $sessions) {}

    /**
     * @param  array{phase: string|null, round?: int, running?: bool, left_seconds?: int, task_id?: string|null, pinned?: list<string>|null}  $state
     * @return array{phase: string, round: int, running: bool, left_seconds: int, at: string, task_id: string|null, pinned: list<string>}|null
     */
    public function handle(string $sub, array $state): ?array
    {
        DB::transaction(function () use ($sub, $state): void {
            $profile = UserProfile::query()->lockForUpdate()->findOrFail($sub);
            /** @var array<string, mixed> $prefs */
            $prefs = is_array($profile->getAttribute('ui_prefs')) ? $profile->getAttribute('ui_prefs') : [];
            if ($state['phase'] === null) {
                unset($prefs['focus_session']);
            } else {
                $prefs['focus_session'] = [
                    'phase' => $state['phase'],
                    'round' => (int) ($state['round'] ?? 1),
                    'running' => (bool) ($state['running'] ?? false),
                    'left_seconds' => (int) ($state['left_seconds'] ?? 0),
                    'at' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
                    'task_id' => $state['task_id'] ?? null,
                    // M6.10: the picked tasks stay unless the client sends new ones.
                    'pinned' => $state['pinned'] ?? (is_array($prefs['focus_session']['pinned'] ?? null) ? $prefs['focus_session']['pinned'] : []),
                ];
            }
            $profile->forceFill(['ui_prefs' => $prefs])->save();
        });

        return $this->sessions->of($sub);
    }
}
