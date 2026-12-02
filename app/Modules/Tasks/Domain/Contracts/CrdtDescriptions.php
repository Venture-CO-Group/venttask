<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.10 (ADR-0024): the task description as the canonical state of shared editing. The CRDT store
 * (Realtime) never trusts the Yjs state: it reads and writes the description only through here.
 * Call inside the workspace's scope.
 */
interface CrdtDescriptions
{
    /**
     * A fingerprint of the stored description (md5 of its jsonb text; '' hashed when empty). It
     * changes whenever the description changes, by whatever path. Null: no such task.
     */
    public function fingerprint(string $taskId): ?string;

    /** @return array{description: array<mixed>|null, version: int, description_version: int}|null the description as stored, null: no such task */
    public function canonical(string $taskId): ?array;

    /**
     * Writes a checkpoint (allowlisted Tiptap JSON) as the description, moving description_version
     * only (never the task's version) — only when the stored one
     * still has $expectedFingerprint (else null: it changed another way, nothing is written).
     * 404 when the task is not visible, 403 without edit rights, InvalidRichText when off the allowlist.
     *
     * @param  array<mixed>  $document
     * @param  bool  $activity  add a line to the task's activity (the first checkpoint of a sitting)
     * @return array{version: int, description_version: int, fingerprint: string, written: bool}|null written: false when the same text was already stored
     */
    public function checkpoint(WorkspaceContext $context, string $taskId, array $document, string $expectedFingerprint, bool $activity): ?array;
}
