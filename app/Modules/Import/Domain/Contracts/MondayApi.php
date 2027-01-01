<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

use App\Modules\Import\Domain\SecretToken;

/**
 * The monday.com GraphQL API, read-only (ADR-0028). Pages are followed, a used-up budget waits as
 * told, downloads come only from monday's file hosts (SSRF). The token is passed in, never kept.
 */
interface MondayApi extends DownloadsAttachments
{
    /** Switched on by the owner (MONDAY_API_LIVE)? */
    public function available(): bool;

    /** @return array{name: string, account: string} */
    public function me(SecretToken $token): array;

    /** @return list<array{id: string, name: string, workspace: string|null}> the active boards (not the ones of subitems) */
    public function boards(SecretToken $token): array;

    /** @return array{id: string, name: string, description: string, groups: list<string>, items: list<array<string, mixed>>} the items with their columns, files and subitems */
    public function board(SecretToken $token, string $boardId): array;

    /**
     * @param  list<string>  $itemIds  items and subitems
     * @return array<string, list<array<string, mixed>>> item id → its updates with their replies
     */
    public function updates(SecretToken $token, array $itemIds): array;

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string, email: string|null}>
     */
    public function users(SecretToken $token, array $ids): array;
}
