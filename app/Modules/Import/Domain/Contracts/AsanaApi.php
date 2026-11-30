<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

use App\Modules\Import\Domain\SecretToken;

/**
 * The Asana REST API, read-only (spec 11.1 B). Pages are followed, a 429 waits for Retry-After,
 * downloads come only from Asana's known hosts (SSRF). The token is passed in, never kept here.
 */
interface AsanaApi
{
    /** @return array{name: string, email: string|null, workspaces: list<array{gid: string, name: string}>} */
    public function me(SecretToken $token): array;

    /** @return list<array{gid: string, name: string, archived: bool, team: string|null}> */
    public function projects(SecretToken $token, string $workspaceGid): array;

    /** @return array{gid: string, name: string, team: string|null, notes: string} */
    public function project(SecretToken $token, string $projectGid): array;

    /** @return list<array<string, mixed>> the project's top-level tasks with their fields */
    public function tasks(SecretToken $token, string $projectGid): array;

    /** @return list<array<string, mixed>> */
    public function subtasks(SecretToken $token, string $taskGid): array;

    /** @return list<array<string, mixed>> the task's comments (stories of subtype comment_added) */
    public function comments(SecretToken $token, string $taskGid): array;

    /**
     * M6.4 T5: the task's time tracking entries (gid, duration_minutes, entered_on, created_by) — empty
     * where the Asana plan has no time tracking (the endpoint is refused there; the import goes on).
     *
     * @return list<array<string, mixed>>
     */
    public function timeEntries(SecretToken $token, string $taskGid): array;

    /** @return list<array<string, mixed>> name, host, download_url, view_url */
    public function attachments(SecretToken $token, string $taskGid): array;

    /** @return array{name: string, host: string, download_url: string|null, view_url: string|null} one attachment, with a fresh download link */
    public function attachment(SecretToken $token, string $attachmentGid): array;

    /** The bytes behind a download URL of Asana's — null if the host is not Asana's or it is too large. */
    public function download(SecretToken $token, string $url, int $maxBytes): ?string;
}
