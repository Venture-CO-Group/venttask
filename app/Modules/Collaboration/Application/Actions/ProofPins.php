<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Collaboration\Domain\Events\CommentChanged;
use App\Modules\Collaboration\Domain\PinRefused;
use App\Modules\Files\Application\Queries\TaskFiles;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Contracts\SubtaskWriter;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * M6.6 E4 proofing (Figma 145:24140 + dev notes): a numbered pin on a point of a clean image
 * attachment (x, y as a share of its width and height), with a comment thread. The thread is made
 * of comments (pin_id): mentions, followers, notifications and the activity line work as for any
 * comment on the task. Commenters and up pin and reply; the pin's author or an editor resolves it;
 * an editor turns it into a subtask; its author or a project admin deletes it (Undo).
 * H66 (1), M6.11: a pin is a note, changes needed or a question (Figma 159:26541) — set when it is
 * dropped or later by whoever may resolve it; resolved stays a state of its own.
 */
final class ProofPins
{
    /** The kinds a pin may be (file_pins_kind); a new pin is a note. */
    public const KINDS = ['note', 'changes', 'question'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly TaskFiles $files,
        private readonly WorkspaceMembers $members,
        private readonly Followers $followers,
        private readonly SubtaskWriter $subtasks,
        private readonly ActivityLog $activities,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  array<mixed>  $body
     * @return array{id: string, number: int, comment_id: string}
     */
    public function pin(WorkspaceContext $context, string $fileId, float $x, float $y, array $body, string $kind = 'note'): array
    {
        return $this->db->transaction(function () use ($context, $fileId, $x, $y, $body, $kind): array {
            [$file, $role] = $this->file($context, $fileId);
            if (! $role->canComment()) {
                throw new Forbidden;
            }
            if (! $file['proofable']) {
                throw PinRefused::notClean();
            }
            if ($x < 0 || $x > 1 || $y < 0 || $y > 1) {
                throw PinRefused::outside();
            }
            // Numbers count up per image and are never reused (a deleted pin keeps its number).
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:pins:'.$fileId]);
            $number = (int) $this->db->table('file_pins')->where('file_id', $fileId)->max('number') + 1;
            $id = (string) Str::ulid();
            $kind = in_array($kind, self::KINDS, true) ? $kind : 'note';
            $this->db->table('file_pins')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'file_id' => $fileId, 'number' => $number,
                'x' => round($x, 6), 'y' => round($y, 6), 'kind' => $kind, 'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $comment = $this->comment($context, $id, $file, $number, $body);
            $this->audit->record('pin.created', $context->workspaceId, 'file_pin', $id, null, ['file_id' => $fileId, 'number' => $number, 'kind' => $kind], $context->sub);

            return ['id' => $id, 'number' => $number, 'comment_id' => $comment];
        });
    }

    /** @param  array<mixed>  $body */
    public function reply(WorkspaceContext $context, string $pinId, array $body): string
    {
        return $this->db->transaction(function () use ($context, $pinId, $body): string {
            [$pin, $file, $role] = $this->find($context, $pinId);
            if (! $role->canComment()) {
                throw new Forbidden;
            }

            return $this->comment($context, $pinId, $file, (int) $pin->number, $body);
        });
    }

    public function resolve(WorkspaceContext $context, string $pinId, bool $on): void
    {
        $this->db->transaction(function () use ($context, $pinId, $on): void {
            [$pin, $file] = $this->markable($context, $pinId);
            if (($pin->resolved_at !== null) === $on) {
                return;
            }
            $this->db->table('file_pins')->where('id', $pinId)->update($on ? ['resolved_at' => now(), 'resolved_by' => $context->sub, 'updated_at' => now()] : ['resolved_at' => null, 'resolved_by' => null, 'updated_at' => now()]);
            if ($on) {
                $this->activities->record($context, $file['task_id'], 'pin_resolved', null, ['file' => $file['name'], 'number' => (int) $pin->number]);
            }
            $this->audit->record($on ? 'pin.resolved' : 'pin.reopened', $context->workspaceId, 'file_pin', $pinId, null, null, $context->sub);
            $this->outbox->record(new CommentChanged($on ? 'pin_resolved' : 'pin_reopened', (string) $context->workspaceId, $file['task_id'], $pinId, $context->sub));
        });
    }

    /** H66 (1): marks the pin as a note, changes needed or a question — its author or an editor, as resolving. */
    public function mark(WorkspaceContext $context, string $pinId, string $kind): void
    {
        $this->db->transaction(function () use ($context, $pinId, $kind): void {
            [$pin, $file] = $this->markable($context, $pinId);
            if (! in_array($kind, self::KINDS, true)) {
                throw new \InvalidArgumentException('Unknown pin kind.');
            }
            if ($pin->kind === $kind) {
                return;
            }
            $this->db->table('file_pins')->where('id', $pinId)->update(['kind' => $kind, 'updated_at' => now()]);
            $this->audit->record('pin.marked', $context->workspaceId, 'file_pin', $pinId, ['kind' => (string) $pin->kind], ['kind' => $kind], $context->sub);
            $this->outbox->record(new CommentChanged('pin_marked', (string) $context->workspaceId, $file['task_id'], $pinId, $context->sub));
        });
    }

    /**
     * Resolving and marking: an editor, or the pin's author while they may still comment — not after
     * a downgrade to viewer, nor in an archived project (everyone a viewer there; review, security minor 1).
     */
    public static function mayResolve(ProjectRole $role, bool $author): bool
    {
        return $role->canEditTasks() || ($author && $role->canComment());
    }

    /**
     * Deleting: a project admin, or the pin's author while they may still comment — not after a
     * downgrade to viewer, nor in an archived project (M6.11 review, aligned with resolving).
     */
    public static function mayDelete(ProjectRole $role, bool $author): bool
    {
        return $role->canManage() || ($author && $role->canComment());
    }

    /** H66 (1): 404 for a pin out of sight, 403 for one this person may not mark — before its input is judged. */
    public function mayMark(WorkspaceContext $context, string $pinId): void
    {
        $this->db->transaction(fn () => $this->markable($context, $pinId));
    }

    /** @return array{0: object, 1: array{task_id: string, name: string, proofable: bool}} */
    private function markable(WorkspaceContext $context, string $pinId): array
    {
        [$pin, $file, $role] = $this->find($context, $pinId);
        if (! self::mayResolve($role, $pin->created_by === $context->sub)) {
            throw new Forbidden;
        }

        return [$pin, $file];
    }

    /** @return array{id: string, title: string} the new subtask (or the one made before) */
    public function subtask(WorkspaceContext $context, string $pinId): array
    {
        return $this->db->transaction(function () use ($context, $pinId): array {
            [$pin, $file, $role] = $this->find($context, $pinId);
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if ($pin->subtask_id !== null) {
                $title = $this->db->table('tasks')->where('id', $pin->subtask_id)->whereNull('deleted_at')->value('title');
                if (is_string($title)) {
                    return ['id' => trim((string) $pin->subtask_id), 'title' => $title];
                }
            }
            $first = $this->db->table('comments')->where('pin_id', $pinId)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->first(['body', 'body_text']);
            $text = trim(preg_replace('/\s+/u', ' ', (string) ($first->body_text ?? '')) ?? '');
            $title = $text !== '' ? mb_strimwidth($text, 0, 200, '…') : $file['name'].' #'.$pin->number;
            $made = $this->subtasks->create($context, $file['task_id'], $title, $first === null ? null : json_decode((string) $first->body, true));
            $this->db->table('file_pins')->where('id', $pinId)->update(['subtask_id' => $made['id'], 'updated_at' => now()]);
            $this->activities->record($context, $file['task_id'], 'pin_subtask', null, ['file' => $file['name'], 'number' => (int) $pin->number]);
            $this->audit->record('pin.subtask', $context->workspaceId, 'file_pin', $pinId, null, ['subtask_id' => $made['id']], $context->sub);

            return $made;
        });
    }

    public function delete(WorkspaceContext $context, string $pinId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $pinId): IssuedUndo {
            [$pin, $file, $role] = $this->find($context, $pinId);
            if (! self::mayDelete($role, $pin->created_by === $context->sub)) {
                throw new Forbidden;
            }
            $this->db->table('file_pins')->where('id', $pinId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('pin.deleted', $context->workspaceId, 'file_pin', $pinId, null, null, $context->sub);
            $this->outbox->record(new CommentChanged('pin_deleted', (string) $context->workspaceId, $file['task_id'], $pinId, $context->sub));

            return $this->undo->issue(RestorePin::class, ['pin_id' => $pinId]);
        });
    }

    public function restore(WorkspaceContext $context, string $pinId): void
    {
        $this->db->transaction(function () use ($context, $pinId): void {
            $pin = $this->db->table('file_pins')->where('id', $pinId)->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($pin === null) {
                return;
            }
            [$file] = $this->file($context, trim((string) $pin->file_id));
            $this->db->table('file_pins')->where('id', $pinId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            $this->audit->record('pin.restored', $context->workspaceId, 'file_pin', $pinId, null, null, $context->sub);
            $this->outbox->record(new CommentChanged('pin_restored', (string) $context->workspaceId, $file['task_id'], $pinId, $context->sub));
        });
    }

    /**
     * One comment of a pin's thread, as a comment on the task (mentions, followers, notification).
     *
     * @param  array{task_id: string, name: string}  $file
     * @param  array<mixed>  $body
     */
    private function comment(WorkspaceContext $context, string $pinId, array $file, int $number, array $body): string
    {
        $clean = RichText::clean($body, array_column($this->members->handle($context), 'sub'), false, $context->workspaceId);
        $id = (string) Str::ulid();
        $this->db->table('comments')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'pin_id' => $pinId, 'author_sub' => $context->sub,
            'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($clean->mentions as $sub) {
            $this->db->table('mentions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'comment_id' => $id, 'task_id' => $file['task_id'], 'sub' => $sub, 'created_at' => now()]);
        }
        $this->followers->add($context, $file['task_id'], [$context->sub, ...$clean->mentions]);
        // Dev note 2: the task's activity says "Comment on hero-v3.png #2".
        $this->activities->record($context, $file['task_id'], 'pin_comment', null, ['file' => $file['name'], 'number' => $number]);
        $this->audit->record('comment.posted', $context->workspaceId, 'comment', $id, null, ['pin_id' => $pinId], $context->sub);
        $this->outbox->record(new CommentChanged('posted', (string) $context->workspaceId, $file['task_id'], $id, $context->sub, $clean->mentions));

        return $id;
    }

    /** @return array{0: object, 1: array{task_id: string, name: string, proofable: bool}, 2: ProjectRole} a live pin on a visible file, locked */
    private function find(WorkspaceContext $context, string $pinId): array
    {
        $pin = $this->db->table('file_pins')->where('id', $pinId)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($pin === null) {
            throw new ResourceNotFound;
        }
        [$file, $role] = $this->file($context, trim((string) $pin->file_id));

        return [$pin, $file, $role];
    }

    /** @return array{0: array{task_id: string, name: string, proofable: bool}, 1: ProjectRole} */
    private function file(WorkspaceContext $context, string $fileId): array
    {
        $file = $this->files->image($fileId);
        $role = $file === null ? null : $this->tasks->roleForId($context, $file['task_id']);
        if ($file === null || $role === null) {
            throw new ResourceNotFound;
        }

        return [$file, $role];
    }
}
