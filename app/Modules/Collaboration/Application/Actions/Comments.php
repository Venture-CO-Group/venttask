<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Contracts\TaskLinks;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Comments on a task (spec 8.2): post, edit (the author), delete (the author or a project admin —
 * its place stays as "deleted", Undo brings it back), pin (editors), react (commenters and up).
 * The body is allowlisted Tiptap JSON (RichText); a mention names a member of the workspace.
 */
final class Comments
{
    /** The reactions on offer (Figma 114:4199): a fixed set, nothing else is stored. */
    public const EMOJI = ['👍', '❤️', '🎉', '😄', '👀', '✅', '🙏', '🚀'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly WorkspaceMembers $members,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
        private readonly Followers $followers,
        private readonly TaskLinks $links,
    ) {}

    /**
     * @param  array<mixed>  $body
     * @param  bool  $aiAssisted  M7.12: inserted from an AI summary — marked "AI-assisted", and it may
     *                            mention nobody (a mention would only stay as words, notifying no one)
     */
    public function post(WorkspaceContext $context, string $taskId, array $body, bool $aiAssisted = false): string
    {
        return $this->db->transaction(function () use ($context, $taskId, $body, $aiAssisted): string {
            $role = $this->roleOn($context, $taskId);
            if (! $role->canComment()) {
                throw new Forbidden;
            }
            $clean = RichText::clean($body, $aiAssisted ? [] : $this->mentionable($context), false, $context->workspaceId);
            $id = (string) Str::ulid();
            $this->db->table('comments')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'author_sub' => $context->sub,
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
                'created_at' => now(), 'updated_at' => now(),
                ...($aiAssisted ? ['ai_assisted' => true] : []),
            ]);
            $this->saveMentions($context, $id, $taskId, $clean->mentions);
            // Who comments or is mentioned follows the task from now on (spec 8.1).
            $this->followers->add($context, $taskId, [$context->sub, ...$clean->mentions]);
            $this->links->note($context, $taskId, $clean->taskRefs);
            $this->audit->record('comment.posted', $context->workspaceId, 'comment', $id, null, ['task_id' => $taskId, ...($aiAssisted ? ['ai_assisted' => true] : [])], $context->sub);
            $this->outbox->record(new CommentChanged('posted', (string) $context->workspaceId, $taskId, $id, $context->sub, $clean->mentions));

            return $id;
        });
    }

    /** @param  array<mixed>  $body */
    public function edit(WorkspaceContext $context, string $commentId, array $body, int $version): void
    {
        $this->db->transaction(function () use ($context, $commentId, $body, $version): void {
            $comment = $this->find($context, $commentId);
            if ($comment->author_sub !== $context->sub) {
                throw new Forbidden;
            }
            if ((int) $comment->version !== $version) {
                throw new VersionConflict(['id' => (string) $comment->id, 'version' => (int) $comment->version, 'body' => json_decode((string) $comment->body, true)], (int) $comment->version);
            }
            $clean = RichText::clean($body, $this->mentionable($context), false, $context->workspaceId);
            $before = $this->db->table('mentions')->where('comment_id', $commentId)->pluck('sub')->map(fn ($s): string => (string) $s)->all();
            $this->db->table('comments')->where('id', $commentId)->update([
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
                'edited_at' => now(), 'updated_at' => now(), 'version' => $version + 1,
            ]);
            $this->db->table('mentions')->where('comment_id', $commentId)->delete();
            $this->saveMentions($context, $commentId, (string) $comment->task_id, $clean->mentions);
            $this->followers->add($context, (string) $comment->task_id, $clean->mentions);
            $this->links->note($context, (string) $comment->task_id, $clean->taskRefs);
            $this->audit->record('comment.edited', $context->workspaceId, 'comment', $commentId, null, null, $context->sub);
            // Only someone newly mentioned is told (M2.3).
            $this->outbox->record(new CommentChanged('edited', (string) $context->workspaceId, (string) $comment->task_id, $commentId, $context->sub, array_values(array_diff($clean->mentions, $before))));
        });
    }

    /** @return IssuedUndo an Undo that brings the comment back as it was */
    public function delete(WorkspaceContext $context, string $commentId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $commentId): IssuedUndo {
            $comment = $this->find($context, $commentId);
            $role = $this->roleOn($context, (string) $comment->task_id);
            if ($comment->author_sub !== $context->sub && ! $role->canManage()) {
                throw new Forbidden;
            }
            $this->db->table('comments')->where('id', $commentId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'pinned_at' => null, 'pinned_by' => null, 'updated_at' => now()]);
            $this->audit->record('comment.deleted', $context->workspaceId, 'comment', $commentId, null, null, $context->sub);
            $this->outbox->record(new CommentChanged('deleted', (string) $context->workspaceId, (string) $comment->task_id, $commentId, $context->sub));

            return $this->undo->issue(RestoreComment::class, ['comment_id' => $commentId, 'pinned_at' => $comment->pinned_at, 'pinned_by' => $comment->pinned_by]);
        });
    }

    /** @param  array{comment_id: string, pinned_at: string|null, pinned_by: string|null}  $snapshot */
    public function restore(WorkspaceContext $context, array $snapshot): void
    {
        $this->db->transaction(function () use ($context, $snapshot): void {
            $comment = $this->db->table('comments')->where('id', $snapshot['comment_id'])->lockForUpdate()->first();
            if ($comment === null || $comment->deleted_at === null) {
                return;
            }
            $this->roleOn($context, (string) $comment->task_id); // still visible
            $this->db->table('comments')->where('id', $comment->id)->update(['deleted_at' => null, 'deleted_by' => null, 'pinned_at' => $snapshot['pinned_at'], 'pinned_by' => $snapshot['pinned_by'], 'updated_at' => now()]);
            $this->audit->record('comment.restored', $context->workspaceId, 'comment', (string) $comment->id, null, null, $context->sub);
            $this->outbox->record(new CommentChanged('restored', (string) $context->workspaceId, (string) $comment->task_id, (string) $comment->id, $context->sub));
        });
    }

    public function pin(WorkspaceContext $context, string $commentId, bool $on): void
    {
        $this->db->transaction(function () use ($context, $commentId, $on): void {
            $comment = $this->find($context, $commentId);
            if (! $this->roleOn($context, (string) $comment->task_id)->canEditTasks()) {
                throw new Forbidden;
            }
            $this->db->table('comments')->where('id', $commentId)->update($on ? ['pinned_at' => now(), 'pinned_by' => $context->sub] : ['pinned_at' => null, 'pinned_by' => null]);
            $this->audit->record($on ? 'comment.pinned' : 'comment.unpinned', $context->workspaceId, 'comment', $commentId, null, null, $context->sub);
            $this->outbox->record(new CommentChanged($on ? 'pinned' : 'unpinned', (string) $context->workspaceId, (string) $comment->task_id, $commentId, $context->sub));
        });
    }

    public function react(WorkspaceContext $context, string $commentId, string $emoji, bool $on): void
    {
        if (! in_array($emoji, self::EMOJI, true)) {
            throw new ResourceNotFound;
        }
        $this->db->transaction(function () use ($context, $commentId, $emoji, $on): void {
            $comment = $this->find($context, $commentId);
            if (! $this->roleOn($context, (string) $comment->task_id)->canComment()) {
                throw new Forbidden;
            }
            if ($on) {
                $this->db->statement(
                    'insert into comment_reactions (id, workspace_id, comment_id, sub, emoji, created_at) values (?, ?, ?, ?, ?, now()) on conflict do nothing',
                    [(string) Str::ulid(), $context->workspaceId, $commentId, $context->sub, $emoji],
                );
            } else {
                $this->db->table('comment_reactions')->where('comment_id', $commentId)->where('sub', $context->sub)->where('emoji', $emoji)->delete();
            }
            $this->audit->record($on ? 'comment.reacted' : 'comment.unreacted', $context->workspaceId, 'comment', $commentId, null, ['emoji' => $emoji], $context->sub);
            $this->outbox->record(new CommentChanged('reacted', (string) $context->workspaceId, (string) $comment->task_id, $commentId, $context->sub));
        });
    }

    /** A live comment of a task the person can see (404 otherwise), locked. */
    private function find(WorkspaceContext $context, string $commentId): object
    {
        $comment = $this->db->table('comments')->where('id', $commentId)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($comment === null) {
            throw new ResourceNotFound;
        }
        $this->roleOn($context, (string) $comment->task_id);

        return $comment;
    }

    private function roleOn(WorkspaceContext $context, string $taskId): ProjectRole
    {
        return $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
    }

    /** @return list<string> */
    private function mentionable(WorkspaceContext $context): array
    {
        return array_column($this->members->handle($context), 'sub');
    }

    /** @param  list<string>  $subs */
    private function saveMentions(WorkspaceContext $context, string $commentId, string $taskId, array $subs): void
    {
        foreach ($subs as $sub) {
            $this->db->table('mentions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'comment_id' => $commentId, 'task_id' => $taskId, 'sub' => $sub, 'created_at' => now()]);
        }
    }
}
