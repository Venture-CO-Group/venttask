<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Collaboration\Domain\Events\ProjectPostChanged;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * M6.6 E1 (spec 23.6, Figma 144:23287 + dev notes): a project's messages. Commenters and up post,
 * reply (one level: a reply is a comment with post_id) and react; the author edits (If-Match, rule
 * 7); the author or a project admin deletes, with Undo (rule 4); project admins pin. The body is
 * allowlisted Tiptap JSON (RichText: @mentions of members, # task links of this workspace).
 * Everything about a project the person cannot see is 404 (rule 2).
 */
final class ProjectPosts
{
    /** M6.10 (Figma 157:26146, dev note 1): the eight quick reactions of a post. */
    public const EMOJI = ['👍', '❤️', '🎉', '😂', '👀', '🙏', '✅', '🔥'];

    /** Reactions given before M6.10 with the comment set: still shown, and still taken back. */
    public const LEGACY_EMOJI = Comments::EMOJI;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly WorkspaceMembers $members,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    /** @param  array<mixed>  $body */
    public function post(WorkspaceContext $context, string $projectId, array $body): string
    {
        $role = $this->role($context, $projectId);
        if (! $role->canComment()) {
            throw new Forbidden;
        }
        $clean = RichText::clean($body, $this->mentionable($context), false, $context->workspaceId);

        return $this->db->transaction(function () use ($context, $projectId, $clean): string {
            $id = (string) Str::ulid();
            $this->db->table('project_posts')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'author_sub' => $context->sub,
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('post.posted', $context->workspaceId, 'project_post', $id, null, ['project_id' => $projectId], $context->sub);
            $this->outbox->record(new ProjectPostChanged('posted', (string) $context->workspaceId, $projectId, $id, (string) $context->sub, $clean->mentions));

            return $id;
        });
    }

    /** @param  array<mixed>  $body */
    public function edit(WorkspaceContext $context, string $postId, array $body, int $version): void
    {
        $this->db->transaction(function () use ($context, $postId, $body, $version): void {
            $post = $this->find($context, $postId);
            if ($post->author_sub !== $context->sub || ! $this->role($context, (string) $post->project_id)->canComment()) {
                throw new Forbidden;
            }
            if ((int) $post->version !== $version) {
                throw new VersionConflict(['id' => (string) $post->id, 'version' => (int) $post->version, 'body' => json_decode((string) $post->body, true)], (int) $post->version);
            }
            $before = RichText::clean((array) json_decode((string) $post->body, true), null, true)->mentions;
            $clean = RichText::clean($body, $this->mentionable($context), false, $context->workspaceId);
            $this->db->table('project_posts')->where('id', $postId)->update([
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
                'edited_at' => now(), 'updated_at' => now(), 'version' => $version + 1,
            ]);
            $this->audit->record('post.edited', $context->workspaceId, 'project_post', $postId, null, null, $context->sub);
            // Only someone newly mentioned is told.
            $this->outbox->record(new ProjectPostChanged('edited', (string) $context->workspaceId, (string) $post->project_id, $postId, (string) $context->sub, array_values(array_diff($clean->mentions, $before))));
        });
    }

    public function delete(WorkspaceContext $context, string $postId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $postId): IssuedUndo {
            $post = $this->find($context, $postId);
            $role = $this->role($context, (string) $post->project_id);
            if (! ($post->author_sub === $context->sub && $role->canComment()) && ! $role->canManage()) {
                throw new Forbidden;
            }
            $this->db->table('project_posts')->where('id', $postId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('post.deleted', $context->workspaceId, 'project_post', $postId, null, null, $context->sub);
            $this->outbox->record(new ProjectPostChanged('deleted', (string) $context->workspaceId, (string) $post->project_id, $postId, (string) $context->sub));

            return $this->undo->issue(RestoreProjectPost::class, ['post_id' => $postId, 'reply_id' => null]);
        });
    }

    /** The Undo of a delete (a post, or a reply when $replyId is set): back where it was. */
    public function restore(WorkspaceContext $context, string $postId, ?string $replyId = null): void
    {
        $this->db->transaction(function () use ($context, $postId, $replyId): void {
            $post = $this->db->table('project_posts')->where('id', $postId)->lockForUpdate()->first();
            if ($post === null) {
                return;
            }
            $this->role($context, (string) $post->project_id); // still visible
            if ($replyId === null) {
                $this->db->table('project_posts')->where('id', $postId)->whereNotNull('deleted_at')->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            } else {
                $this->db->table('comments')->where('id', $replyId)->where('post_id', $postId)->whereNotNull('deleted_at')->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            }
            $this->audit->record($replyId === null ? 'post.restored' : 'post.reply_restored', $context->workspaceId, 'project_post', $postId, null, $replyId === null ? null : ['reply_id' => $replyId], $context->sub);
            $this->outbox->record(new ProjectPostChanged('restored', (string) $context->workspaceId, (string) $post->project_id, $postId, (string) $context->sub, [], $replyId));
        });
    }

    public function pin(WorkspaceContext $context, string $postId, bool $on): void
    {
        $this->db->transaction(function () use ($context, $postId, $on): void {
            $post = $this->find($context, $postId);
            if (! $this->role($context, (string) $post->project_id)->canManage()) {
                throw new Forbidden;
            }
            $this->db->table('project_posts')->where('id', $postId)->update($on ? ['pinned_at' => now(), 'pinned_by' => $context->sub] : ['pinned_at' => null, 'pinned_by' => null]);
            $this->audit->record($on ? 'post.pinned' : 'post.unpinned', $context->workspaceId, 'project_post', $postId, null, null, $context->sub);
            $this->outbox->record(new ProjectPostChanged($on ? 'pinned' : 'unpinned', (string) $context->workspaceId, (string) $post->project_id, $postId, (string) $context->sub));
        });
    }

    public function react(WorkspaceContext $context, string $postId, string $emoji, bool $on): void
    {
        $this->db->transaction(function () use ($context, $postId, $emoji, $on): void {
            $post = $this->find($context, $postId);
            if (! in_array($emoji, $on ? self::EMOJI : [...self::EMOJI, ...self::LEGACY_EMOJI], true)) {
                throw new ResourceNotFound;
            }
            if (! $this->role($context, (string) $post->project_id)->canComment()) {
                throw new Forbidden;
            }
            if ($on) {
                $this->db->statement(
                    'insert into post_reactions (id, workspace_id, post_id, sub, emoji, created_at) values (?, ?, ?, ?, ?, now()) on conflict do nothing',
                    [(string) Str::ulid(), $context->workspaceId, $postId, $context->sub, $emoji],
                );
            } else {
                $this->db->table('post_reactions')->where('post_id', $postId)->where('sub', $context->sub)->where('emoji', $emoji)->delete();
            }
            $this->outbox->record(new ProjectPostChanged('reacted', (string) $context->workspaceId, (string) $post->project_id, $postId, (string) $context->sub));
        });
    }

    /** @param  array<mixed>  $body */
    public function reply(WorkspaceContext $context, string $postId, array $body): string
    {
        return $this->db->transaction(function () use ($context, $postId, $body): string {
            $post = $this->find($context, $postId);
            if (! $this->role($context, (string) $post->project_id)->canComment()) {
                throw new Forbidden;
            }
            $clean = RichText::clean($body, $this->mentionable($context), false, $context->workspaceId);
            $id = (string) Str::ulid();
            $this->db->table('comments')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => null, 'post_id' => $postId, 'author_sub' => $context->sub,
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('post.replied', $context->workspaceId, 'project_post', $postId, null, ['reply_id' => $id], $context->sub);
            $this->outbox->record(new ProjectPostChanged('replied', (string) $context->workspaceId, (string) $post->project_id, $postId, (string) $context->sub, $clean->mentions, $id));

            return $id;
        });
    }

    /** @param  array<mixed>  $body */
    public function editReply(WorkspaceContext $context, string $replyId, array $body, int $version): void
    {
        $this->db->transaction(function () use ($context, $replyId, $body, $version): void {
            [$reply, $post] = $this->findReply($context, $replyId);
            if ($reply->author_sub !== $context->sub || ! $this->role($context, (string) $post->project_id)->canComment()) {
                throw new Forbidden;
            }
            if ((int) $reply->version !== $version) {
                throw new VersionConflict(['id' => (string) $reply->id, 'version' => (int) $reply->version, 'body' => json_decode((string) $reply->body, true)], (int) $reply->version);
            }
            $before = RichText::clean((array) json_decode((string) $reply->body, true), null, true)->mentions;
            $clean = RichText::clean($body, $this->mentionable($context), false, $context->workspaceId);
            $this->db->table('comments')->where('id', $replyId)->update([
                'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
                'edited_at' => now(), 'updated_at' => now(), 'version' => $version + 1,
            ]);
            $this->audit->record('post.reply_edited', $context->workspaceId, 'project_post', (string) $post->id, null, ['reply_id' => $replyId], $context->sub);
            $this->outbox->record(new ProjectPostChanged('reply_edited', (string) $context->workspaceId, (string) $post->project_id, (string) $post->id, (string) $context->sub, array_values(array_diff($clean->mentions, $before)), $replyId));
        });
    }

    public function deleteReply(WorkspaceContext $context, string $replyId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $replyId): IssuedUndo {
            [$reply, $post] = $this->findReply($context, $replyId);
            $role = $this->role($context, (string) $post->project_id);
            if (! ($reply->author_sub === $context->sub && $role->canComment()) && ! $role->canManage()) {
                throw new Forbidden;
            }
            $this->db->table('comments')->where('id', $replyId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('post.reply_deleted', $context->workspaceId, 'project_post', (string) $post->id, null, ['reply_id' => $replyId], $context->sub);
            $this->outbox->record(new ProjectPostChanged('reply_deleted', (string) $context->workspaceId, (string) $post->project_id, (string) $post->id, (string) $context->sub, [], $replyId));

            return $this->undo->issue(RestoreProjectPost::class, ['post_id' => (string) $post->id, 'reply_id' => $replyId]);
        });
    }

    /** A live post of a project the person sees (404 otherwise), locked. */
    private function find(WorkspaceContext $context, string $postId): object
    {
        $post = $this->db->table('project_posts')->where('id', $postId)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($post === null) {
            throw new ResourceNotFound;
        }
        $this->role($context, (string) $post->project_id);

        return $post;
    }

    /** @return array{0: object, 1: object} a live reply and its live post, locked */
    private function findReply(WorkspaceContext $context, string $replyId): array
    {
        $reply = $this->db->table('comments')->where('id', $replyId)->whereNotNull('post_id')->whereNull('deleted_at')->lockForUpdate()->first();
        if ($reply === null) {
            throw new ResourceNotFound;
        }

        return [$reply, $this->find($context, (string) $reply->post_id)];
    }

    private function role(WorkspaceContext $context, string $projectId): ProjectRole
    {
        return $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
    }

    /** @return list<string> */
    private function mentionable(WorkspaceContext $context): array
    {
        return array_column($this->members->handle($context), 'sub');
    }
}
