<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * M6.13 (H19) + review S3: the nightly safety net for a missed `user.deleted` webhook. Every profile
 * not yet erased is asked of ventSSO; one it no longer has is erased as if the webhook had come —
 * but only with every brake holding, because a fault (wrong base URL, a ventSSO outage that answers
 * 404) must never erase real people:
 *
 * - canary: the most recently active profile is asked first and must answer "exists", else abort;
 * - two-phase: the first "gone" only marks the profile (reconcile_suspect_at); it is erased when a
 *   run at least SUSPECT_HOURS later still hears "gone"; "exists" clears the mark;
 * - ratio brake: more "gone" answers than max(MIN_BRAKE, RATIO × profiles) — and never more than
 *   MAX_PER_RUN — aborts the whole run (no marks, no erasures);
 * - one batch question per ≤ 500 accounts (owner decision 2026-12-02: ventSSO v1.12
 *   POST /users/exists, scope admin:users:exists); a batch without a usable answer (non-200,
 *   malformed) aborts the run — it never counts as "gone";
 * - circuit breaker: BREAKER consecutive accounts without an answer abort the run;
 * - ceiling: at most $maxChecks profiles or $maxSeconds per run (least recently checked first);
 * - every abort is logged for a human; erasures are audited as system:reconcile.
 *
 * ventSSO answers false only when the user row is gone (VentSsoAccountCheck).
 */
final class ReconcileAccounts
{
    public const ACTOR = 'system:reconcile';

    public const MAX_PER_RUN = 25;

    public const RATIO = 0.02;

    public const MIN_BRAKE = 3;

    public const BREAKER = 5;

    public const SUSPECT_HOURS = 20;

    public function __construct(
        private readonly SsoAccountCheck $check,
        private readonly EraseAccount $erase,
    ) {}

    /**
     * @return array{status: 'done'|'aborted', reason: string|null, checked: int, suspected: int, erased: int}
     */
    public function handle(int $maxChecks = 5000, int $maxSeconds = 1800): array
    {
        $result = fn (string $status, ?string $reason, int $checked = 0, int $suspected = 0, int $erased = 0): array => ['status' => $status, 'reason' => $reason, 'checked' => $checked, 'suspected' => $suspected, 'erased' => $erased];
        $profiles = DB::table('user_profiles')->whereNull('erased_at');
        $total = (clone $profiles)->count();
        if ($total === 0) {
            return $result('done', null);
        }

        // Canary: someone surely alive must answer "exists" — else ventSSO (or our view of it) is wrong tonight.
        // Re-review nit: only a ventSSO id can answer (numeric, int64-safe); a row without updated_at is never the newest.
        $canary = (string) (clone $profiles)->whereRaw("sub ~ '^[1-9][0-9]{0,17}\$'")
            ->orderByRaw('updated_at desc nulls last')->orderByDesc('sub')->value('sub');
        if ($canary === '') {
            return $this->abort($result, 'canary', 0);
        }
        $first = $this->check->existsMany([$canary]);
        if ($first === null) {
            return $this->abort($result, 'unavailable', 0);
        }
        if (($first[$canary] ?? null) !== true) {
            return $this->abort($result, 'canary', 0);
        }

        $started = microtime(true);
        $answers = [$canary => true];
        $gone = 0;
        $silent = 0;
        $subs = (clone $profiles)->where('sub', '<>', $canary)
            ->orderByRaw('reconcile_checked_at asc nulls first')->orderBy('sub')
            ->limit(max(0, $maxChecks - 1))->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        // One question per batch (ventSSO v1.12 POST /users/exists, ≤ 500 ids — owner decision 2026-12-02).
        foreach (array_chunk($subs, SsoAccountCheck::MAX_BATCH) as $batch) {
            if (microtime(true) - $started > $maxSeconds) {
                Log::warning('identity.reconcile_ceiling', ['event' => 'identity.reconcile_ceiling', 'checked' => count($answers)]);
                break;
            }
            $batchAnswers = $this->check->existsMany($batch);
            if ($batchAnswers === null) {
                return $this->abort($result, 'unavailable', count($answers)); // non-200 or malformed: never erase on it
            }
            foreach ($batch as $sub) {
                $answer = $batchAnswers[$sub] ?? null;
                $answers[$sub] = $answer;
                // Circuit breaker (re-review nit): ventSSO answers every id it is asked, so a run of
                // accounts without an answer means something is off (ids that are not ventSSO's, a
                // partial outage behind a 200) — stop before a skewed run decides anything.
                $silent = $answer === null ? $silent + 1 : 0;
                if ($silent >= self::BREAKER) {
                    return $this->abort($result, 'breaker', count($answers));
                }
                $gone += $answer === false ? 1 : 0;
            }
        }
        $brake = min(self::MAX_PER_RUN, max(self::MIN_BRAKE, (int) ceil(self::RATIO * $total)));
        if ($gone > $brake) {
            return $this->abort($result, 'ratio', count($answers), ['gone' => $gone, 'brake' => $brake]);
        }

        // Every brake held: apply the answers.
        $now = CarbonImmutable::now();
        $suspected = 0;
        $erased = 0;
        foreach ($answers as $sub => $answer) {
            $sub = (string) $sub;
            $row = DB::table('user_profiles')->where('sub', $sub)->first(['reconcile_suspect_at']);
            $marks = ['reconcile_checked_at' => $now];
            if ($answer === true) {
                $marks['reconcile_suspect_at'] = null;
            } elseif ($answer === false) {
                $since = $row?->reconcile_suspect_at === null ? null : CarbonImmutable::parse((string) $row->reconcile_suspect_at);
                if ($since !== null && $since->lte($now->subHours(self::SUSPECT_HOURS))) {
                    $this->erase->handle($sub, self::ACTOR);
                    $erased++;

                    continue;
                }
                $marks['reconcile_suspect_at'] = $since ?? $now;
                $suspected += $since === null ? 1 : 0;
            }
            DB::table('user_profiles')->where('sub', $sub)->update($marks);
        }
        Log::info('identity.reconciled', ['event' => 'identity.reconciled', 'checked' => count($answers), 'suspected' => $suspected, 'erased' => $erased]);

        return $result('done', null, count($answers), $suspected, $erased);
    }

    /**
     * @param  callable(string, ?string, int=, int=, int=): array{status: 'done'|'aborted', reason: string|null, checked: int, suspected: int, erased: int}  $result
     * @param  array<string, int>  $context
     * @return array{status: 'done'|'aborted', reason: string|null, checked: int, suspected: int, erased: int}
     */
    private function abort(callable $result, string $reason, int $checked, array $context = []): array
    {
        Log::warning('identity.reconcile_aborted', ['event' => 'identity.reconcile_aborted', 'reason' => $reason, 'checked' => $checked, ...$context]);

        return $result('aborted', $reason, $checked);
    }
}
