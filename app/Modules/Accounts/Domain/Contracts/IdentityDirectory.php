<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain\Contracts;

use App\Modules\Accounts\Domain\IdentityUnavailable;
use App\Modules\Accounts\Domain\ProfileFieldReadOnly;

interface IdentityDirectory
{
    /** The profile fields ventSSO owns (spec 23, M6.1). */
    public const PROFILE_FIELDS = ['name', 'display_name', 'photo', 'locale', 'timezone', 'job_title', 'department'];

    /**
     * @return list<array{org_id: string, name: string, role: string}>
     */
    public function membershipsFor(string $sub): array;

    /**
     * @param  string|null  $idempotencyKey  the same key returns the same organisation (a retry
     *                                       after a failure further on must not create a second)
     */
    public function createOrganization(string $ownerSub, string $name, string $locale, ?string $idempotencyKey = null): string;

    public function invite(string $orgId, string $email, string $role, string $locale, string $invitedBySub): string;

    public function revokeInvitation(string $orgId, string $invitationId): void;

    /**
     * The invited account takes the invitation (spec 5.4): ventSSO creates the membership — ventTask
     * only mirrors it afterwards. An existing account gets one more organisation, no new account.
     */
    public function acceptInvitation(string $orgId, string $invitationId, string $sub): void;

    public function changeRole(string $orgId, string $sub, string $role): void;

    public function removeMember(string $orgId, string $sub): void;

    /**
     * The profile fields this directory can write (M6.1). The rest are shown read-only in ventTask,
     * with a link to the ventSSO account page (HUMAN-QUEUE H42).
     *
     * @return list<string> a subset of PROFILE_FIELDS
     */
    public function writableProfileFields(): array;

    /**
     * Writes profile fields to ventSSO, the owner of the profile (rule 3). Only fields of
     * writableProfileFields(); the caller mirrors them into user_profiles after success.
     *
     * @param  array<string, string|null>  $fields
     * @param  string  $idempotencyKey  the same key never writes twice (a retry after a timeout)
     *
     * @throws IdentityUnavailable when ventSSO does not take it
     * @throws ProfileFieldReadOnly for a field it cannot write
     */
    public function updateProfile(string $sub, array $fields, string $idempotencyKey): void;

    /**
     * M6.13 (H42): the person as ventSSO has them now (Admin API GET /users/{id} with the narrow
     * profile key, scope admin:users:profile:write — owner decision 2026-12-02) — for refreshing the
     * mirror on a `user.updated` webhook. Null: not a user of ventTask's app in ventSSO (404), or this
     * directory cannot ask (Null / Fake without a stored user).
     *
     * @return array<string, mixed>|null the user object as ventSSO v1.12 names it: name, display_name, locale, zoneinfo, job_title, department, version (no photo)
     *
     * @throws IdentityUnavailable when ventSSO does not answer
     */
    public function userProfile(string $sub): ?array;
}
