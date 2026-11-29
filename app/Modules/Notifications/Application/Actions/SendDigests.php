<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\MailRejected;
use App\Modules\Tasks\Application\Queries\MyDay;
use App\Modules\Tenancy\Application\Queries\AllMembers;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The daily digest (spec 10, Figma 117:8741): today's and overdue tasks from all of one's
 * workspaces, at the person's own hour and days, in their language — once per local day
 * (digest_runs), and only when there is something to say. ventMail's template `venttask_digest`.
 */
final class SendDigests
{
    private const LIST = 20;

    public function __construct(
        private readonly Mailer $mailer,
        private readonly NotificationSettings $settings,
        private readonly AccountSettings $accounts,
        private readonly MyWorkspaces $workspaces,
        private readonly MyDay $day,
        private readonly AsPerson $person,
        private readonly Messages $messages,
        private readonly AllMembers $members,
        private readonly OutOfOffice $away,
    ) {}

    /** @param  ConnectionInterface  $db  the owner connection (every account), or a scoped one */
    public function run(ConnectionInterface $db, DateTimeImmutable $now): int
    {
        $sent = 0;
        foreach ($this->members->subs($db) as $sub) {
            $settings = $this->settings->of($sub);
            if (! $settings['digest']['enabled'] || ! ($settings['events']['due']['digest'] ?? false)) {
                continue;
            }
            // M6.1: no digest while away (unless the person asked to keep it).
            if (($this->away->routing($sub, $now)['pause_digest'] ?? false) === true) {
                continue;
            }
            try {
                $zone = new DateTimeZone((string) $this->accounts->preferences($sub)['timezone']);
            } catch (Throwable) {
                $zone = new DateTimeZone('UTC');
            }
            $local = $now->setTimezone($zone);
            if ($local->format('H') !== substr($settings['digest']['time'], 0, 2) || ! in_array((int) $local->format('N'), $settings['digest']['days'], true)) {
                continue;
            }
            $email = $this->accounts->email($sub);
            $first = $db->affectingStatement('insert into digest_runs (sub, local_date, ran_at) values (?, ?, now()) on conflict do nothing', [$sub, $local->format('Y-m-d')]);
            if ($first === 0 || $email === null) {
                continue; // already done today (another worker), or nowhere to send it
            }
            $memberships = $this->workspaces->handle($sub);
            $blocks = $this->person->run($sub, fn (): array => $this->day->handle($sub, $memberships)['blocks']);
            $today = array_values(array_filter($blocks['today'], fn (array $t): bool => ! ($t['completed'] ?? false)));
            $overdue = $blocks['overdue'];
            $tasks = [...$overdue, ...$today];
            $db->table('digest_runs')->where('sub', $sub)->where('local_date', $local->format('Y-m-d'))->update(['tasks' => count($tasks)]);
            if ($tasks === []) {
                continue;
            }
            $locale = $this->accounts->locale($sub);
            $lines = array_map(fn (array $t): string => $this->messages->format($locale, 'mail.digest.line', ['task' => (string) $t['title'], 'workspace' => (string) ($t['workspace']['name'] ?? '')]), array_slice($tasks, 0, self::LIST));
            $base = rtrim((string) config('app.url'), '/');
            $slug = (string) ($memberships[0]['slug'] ?? '');
            try {
                $this->mailer->send('venttask_digest', $email, $locale, [
                    'subject' => $this->messages->format($locale, 'mail.digest.subject', ['count' => count($tasks)]),
                    'heading' => $this->messages->format($locale, 'mail.digest.heading'),
                    'summary' => $this->messages->format($locale, 'mail.digest.summary', ['today' => count($today), 'overdue' => count($overdue)]),
                    'tasks' => implode("\n", $lines),
                    'more' => count($tasks) > self::LIST ? $this->messages->format($locale, 'mail.digest.more', ['count' => count($tasks) - self::LIST]) : null,
                    'cta_label' => $this->messages->format($locale, 'mail.digest.open'),
                    'cta_url' => "{$base}/w/{$slug}",
                    'settings_label' => $this->messages->format($locale, 'mail.settings'),
                    'settings_url' => "{$base}/w/{$slug}/settings/notifications",
                    'footer' => $this->messages->format($locale, 'mail.footer'),
                    'locale' => $locale,
                ], "digest:{$sub}:{$local->format('Y-m-d')}");
            } catch (MailRejected) {
                continue; // refused for good: today's run stays recorded, so it is not tried again every hour
            } catch (Throwable $e) {
                // Not done after all: the next run this hour tries again (same Idempotency-Key); the others go on.
                $db->table('digest_runs')->where('sub', $sub)->where('local_date', $local->format('Y-m-d'))->delete();
                Log::warning('mail.digest_failed', ['event' => 'mail.digest_failed', 'sub' => $sub, 'error' => $e::class]);

                continue;
            }
            $sent++;
        }

        return $sent;
    }
}
