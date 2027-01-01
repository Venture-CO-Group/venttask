<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Jobs;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\MailRejected;
use App\Modules\Tenancy\Application\Actions\Invitations;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends (or sends again) one invitation through ventMail (spec 5.4): a fresh link token each time
 * (only its hash is kept — a resent invitation's old link stops working), in the language the
 * inviter chose, else the inviter's own (M8.0). It names the invited address: the one to sign in or
 * create the Venture account with. The token never leaves this job except inside the e-mail.
 */
final class SendInvitation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const ACTOR = 'system:invitations';

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly string $workspaceId, public readonly string $invitationId)
    {
        $this->onQueue('notify');
    }

    public function handle(WorkspaceScope $scope, ConnectionInterface $db, Mailer $mailer, Messages $messages, ProfileNames $names, AccountSettings $accounts): void
    {
        $scope->run(WorkspaceContext::scoped(self::ACTOR, $this->workspaceId, 'owner'), function () use ($db, $mailer, $messages, $names, $accounts): void {
            $invitation = $db->table('invitations as i')->join('workspaces as w', 'w.id', '=', 'i.workspace_id')
                ->where('i.id', $this->invitationId)->where('i.status', 'pending')->where('i.expires_at', '>', now())
                ->first(['i.id', 'i.email', 'i.role', 'i.locale', 'i.note', 'i.invited_by', 'i.expires_at', 'w.name as workspace']);
            if ($invitation === null) {
                return; // revoked, taken or expired meanwhile: nothing to send
            }
            $token = Str::random(48);
            $db->table('invitations')->where('id', $this->invitationId)->update([
                'previous_token_hashes' => $db->raw(Invitations::KEEP_OLD_LINK), 'token_hash' => hash('sha256', $token), 'sent_at' => now(), 'updated_at' => now(),
            ]);
            // M8.0: the language the inviter chose, else the inviter's own — never English by default.
            $locale = SupportedLocale::tryFrom((string) $invitation->locale)
                ?? SupportedLocale::tryFrom($accounts->locale((string) $invitation->invited_by))
                ?? SupportedLocale::English;
            $locale = $locale->value;
            $inviter = $names->of([(string) $invitation->invited_by])[(string) $invitation->invited_by] ?? '';
            $values = [
                'name' => $inviter !== '' ? $inviter : $messages->format($locale, 'realtime.someone'),
                'workspace' => (string) $invitation->workspace,
                'role' => (string) $invitation->role,
                'email' => (string) $invitation->email, // M8.0: the address to sign in or sign up with
            ];
            try {
                $mailer->send('venttask_invitation', (string) $invitation->email, $locale, [
                    'subject' => $messages->format($locale, 'mail.invite.subject', $values),
                    'heading' => $messages->format($locale, 'mail.invite.heading', $values),
                    // ventMail's template shows the address itself (1.6.1); until that is live the intro names it too (H87).
                    'intro' => $messages->format($locale, config('venttask.ventmail.invitation_address_in_intro') ? 'mail.invite.intro' : 'mail.invite.introShort', $values),
                    'note' => is_string($invitation->note) && $invitation->note !== '' ? $invitation->note : null,
                    'cta_label' => $messages->format($locale, 'mail.invite.accept'),
                    'cta_url' => rtrim((string) config('app.url'), '/').'/invite/'.$token,
                    'expires' => $messages->format($locale, 'mail.invite.expires', ['days' => 7]),
                    'footer' => $messages->format($locale, 'mail.invite.footer'),
                    'locale' => $locale,
                    'recipient' => (string) $invitation->email, // the name agreed with ventMail: the address it was sent to
                ], "invitation:{$this->invitationId}:".substr(hash('sha256', $token), 0, 16)); // ventMail reserves "invite:"
            } catch (MailRejected $e) {
                // Refused for good (e.g. a suppressed address): five more tries would not help. The
                // inviter can resend once the address is fixed.
                Log::warning('invitation.mail_rejected', ['event' => 'invitation.mail_rejected', 'workspace_id' => $this->workspaceId, 'invitation_id' => $this->invitationId, 'code' => $e->reason]);
            }
        });
    }
}
