<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileImports;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\InboundMessage;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * M6.8 I2 (spec 23.8, Figma 136:17085 dev note 2): an e-mail to a personal address becomes a task —
 * subject → title, plain-text body → description (Tiptap paragraphs, never HTML), attachments →
 * files (scanned before anyone opens them, rule 9), cc'd workspace members who can see the task →
 * followers. It lands where the person chose (their private tasks in a workspace, or a project there
 * they may add to); the task is theirs: created by and assigned to them, in their own scope.
 *
 * Accepted only from the account's ventSSO-verified address (the profile keeps verified addresses
 * only) and only when ventMail authenticated the sender's domain (InboundMessage::authenticated).
 * Everything else — an unknown or revoked address, another sender, a spoofed one, an erased account,
 * too many in an hour — is dropped without a trace beyond a log line with ids (never the token, the
 * address or any content), and the webhook answers the same either way.
 * Each message once: per address and Message-ID (else ventMail's delivery id), with its effect.
 */
final class ReceiveInboundMail
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AsMember $asMember,
        private readonly AsPerson $asPerson,
        private readonly MyWorkspaces $workspaces,
        private readonly ProjectAccess $projects,
        private readonly TaskAccess $access,
        private readonly CreateTask $tasks,
        private readonly Followers $followers,
        private readonly FileImports $files,
        private readonly ProcessedEvents $processed,
        private readonly AuditLog $audit,
        private readonly Messages $messages,
    ) {}

    /** @return list<string> the ids of the tasks made (empty when everything was dropped) */
    public function handle(InboundMessage $message): array
    {
        $made = [];
        foreach ($message->recipients as $token) {
            $taskId = $this->deliver($message, $token);
            if ($taskId !== null) {
                $made[] = $taskId;
            }
        }
        if ($message->recipients === []) {
            $this->drop($message, null, 'no_recipient');
        }

        return $made;
    }

    private function deliver(InboundMessage $message, string $token): ?string
    {
        // The token's shape first (lower-case base32, 32 characters): anything else is not looked up.
        $address = preg_match('/^[a-z2-7]{32}$/', $token) === 1
            ? $this->db->table('inbound_addresses')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first()
            : null;
        if ($address === null) {
            return $this->drop($message, null, 'unknown_address');
        }
        $addressId = (string) $address->id;
        $sub = (string) $address->sub;
        $limitKey = 'inbound:address:'.$addressId;
        if (RateLimiter::tooManyAttempts($limitKey, (int) config('venttask.integrations.inbound_per_address_hour'))) {
            return $this->drop($message, $addressId, 'rate_limited');
        }
        RateLimiter::hit($limitKey, 3600);

        $profile = $this->db->table('user_profiles')->where('sub', $sub)->whereNull('erased_at')->first(['email', 'locale']);
        $verified = is_string($profile?->email) ? mb_strtolower(trim($profile->email)) : '';
        if ($verified === '' || ! hash_equals($verified, $message->from)) {
            return $this->drop($message, $addressId, 'sender_not_verified');
        }
        if (! $message->authenticated) {
            return $this->drop($message, $addressId, 'sender_not_authenticated');
        }

        $key = substr(hash('sha256', $addressId."\n".($message->messageId ?? $message->deliveryId)), 0, 26);
        $made = null;
        $this->processed->once('inbound-mail', $key, function () use ($message, $address, $sub, $profile, &$made): void {
            $made = $this->create($message, $address, $sub, (string) ($profile->locale ?? 'en'));
        });
        if ($made === null) {
            return $this->drop($message, $addressId, 'duplicate_or_no_workspace');
        }

        return $made;
    }

    private function create(InboundMessage $message, object $address, string $sub, string $locale): ?string
    {
        $make = fn (WorkspaceContext $context): string => $this->make($context, $message, $address, $locale);
        // The chosen workspace while I am a member there (re-checked now, rule 1); else my first one.
        $made = $address->target_workspace_id === null ? null : $this->asMember->run($sub, trim((string) $address->target_workspace_id), $make);
        if ($made === null) {
            $first = $this->asPerson->run($sub, fn (): array => $this->workspaces->handle($sub))[0] ?? null;
            $made = $first === null ? null : $this->asMember->run($sub, $first['id'], $make);
        }

        return $made;
    }

    private function make(WorkspaceContext $context, InboundMessage $message, object $address, string $locale): string
    {
        $projectId = $address->target_project_id === null ? null : trim((string) $address->target_project_id);
        // The chosen project still visible and open to my edits? Otherwise my private tasks.
        if ($projectId !== null && ! ($this->projects->roleFor($context, $projectId)?->canEditTasks() ?? false)) {
            $projectId = null;
        }
        $title = trim(preg_replace('/\s+/u', ' ', $message->subject) ?? '');
        $title = $title === '' ? $this->messages->text($locale, 'notify.inbound.no_subject') : mb_substr($title, 0, 500);

        $task = $this->tasks->handle($context, ['title' => $title, 'project_id' => $projectId, 'assignee_sub' => $context->sub]);

        $text = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $message->text)), 0, (int) config('venttask.integrations.inbound_max_text'));
        $blocks = SubmitForm::paragraphs($text);
        if ($blocks !== []) {
            $clean = RichText::clean(['type' => 'doc', 'content' => $blocks], null, true, $context->workspaceId);
            $this->db->table('tasks')->where('id', $task->id)->update(['description' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'description_text' => $clean->text]);
        }

        $stored = 0;
        foreach ($message->attachments as $attachment) {
            // A blocked type or a full quota is skipped (null); the rest wait for the scan.
            $stored += $this->files->store($context, $task->id, $attachment['name'], $attachment['bytes'], 'email') === null ? 0 : 1;
        }

        $followers = $this->followersFrom($context, $task->id, $message->copied);
        if ($followers !== []) {
            $this->followers->add($context, $task->id, $followers);
        }

        $this->db->table('inbound_addresses')->where('id', $address->id)->update(['last_received_at' => now()]);
        // Ids and counts only: no address, subject or body.
        $this->audit->record('task.created_from_email', $context->workspaceId, 'task', $task->id, null, [
            'inbound_address_id' => (string) $address->id, 'delivery_id' => $message->deliveryId, 'files' => $stored, 'followers' => count($followers),
        ], $context->sub);
        Log::info('inbound_mail_task', ['event' => 'inbound_mail_task', 'workspace_id' => $context->workspaceId, 'task_id' => $task->id, 'delivery_id' => $message->deliveryId]);

        return $task->id;
    }

    /**
     * Copied addresses that are this workspace's members (by their verified e-mail) and can see the
     * task — a private task has none but me (rule 2). Never someone outside the workspace.
     *
     * @param  list<string>  $addresses
     * @return list<string>
     */
    private function followersFrom(WorkspaceContext $context, string $taskId, array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }
        $rows = $this->db->select(
            'select m.sub, m.role from workspace_members m join user_profiles p on p.sub = m.sub
              where m.workspace_id = ? and p.erased_at is null and lower(p.email) = any(?::text[])',
            [$context->workspaceId, '{'.implode(',', array_map(fn (string $a): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $a).'"', $addresses)).'}'],
        );
        $subs = [];
        foreach ($rows as $row) {
            $member = (string) $row->sub;
            if ($member !== $context->sub && $this->access->roleForId(WorkspaceContext::scoped($member, (string) $context->workspaceId, (string) $row->role), $taskId) !== null) {
                $subs[] = $member;
            }
        }

        return array_values(array_unique($subs));
    }

    private function drop(InboundMessage $message, ?string $addressId, string $reason): null
    {
        Log::info('inbound_mail_dropped', ['event' => 'inbound_mail_dropped', 'reason' => $reason, 'delivery_id' => $message->deliveryId, 'inbound_address_id' => $addressId]);

        return null;
    }
}
