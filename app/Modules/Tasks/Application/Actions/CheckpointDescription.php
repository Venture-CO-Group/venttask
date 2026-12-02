<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\RichText;
use App\Modules\Tasks\Domain\Contracts\TaskLinks;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.10 (ADR-0024): a shared-editing checkpoint becomes the task's description — the one state the
 * server validates and builds on (search, task links, /v1). The same allowlist and the same rights
 * as PATCH description; instead of If-Match the caller passes the fingerprint the CRDT epoch is
 * built on: a description changed any other way in the meantime is never overwritten.
 */
final class CheckpointDescription
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly TaskLinks $links,
    ) {}

    /**
     * @param  array<mixed>  $document
     * @return array{version: int, fingerprint: string}|null null: the description changed another way
     */
    public function handle(WorkspaceContext $context, string $taskId, array $document, string $expectedFingerprint, bool $activity): ?array
    {
        return $this->writes->db->transaction(function () use ($context, $taskId, $document, $expectedFingerprint, $activity): ?array {
            [$task, $role] = $this->writes->find($context, $taskId); // 404 (and the row lock)
            $this->writes->requireEdit($role); // 403
            if (self::fingerprintOf($this->writes->db, $taskId) !== $expectedFingerprint) {
                return null;
            }
            // Allowlisted Tiptap JSON (RichText): anything else is a 422 and nothing changes.
            $clean = RichText::clean($document, null, true, $context->workspaceId);
            $empty = $clean->text === '' && $clean->mentions === [] && $clean->taskRefs === [];
            $this->links->note($context, $task->id, $clean->taskRefs);
            $task->description = $empty ? null : $clean->document;
            $task->description_text = $empty ? null : $clean->text;
            $task->version++;
            $task->save();
            // The audit and the timeline say the description changed; never its content.
            $this->writes->record($context, 'updated', $task->id, ['description' => true], ['description' => true], $activity);

            return ['version' => $task->version, 'fingerprint' => (string) self::fingerprintOf($this->writes->db, $taskId)];
        });
    }

    /** md5 of the stored jsonb text ('' when there is none): any change, by any path, changes it. */
    public static function fingerprintOf(ConnectionInterface $db, string $taskId): ?string
    {
        $row = $db->selectOne("select md5(coalesce(description::text, '')) as h from tasks where id = ?", [$taskId]);

        return $row === null ? null : (string) $row->h;
    }
}
