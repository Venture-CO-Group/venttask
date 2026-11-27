<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Pending invitations that will share a project once accepted (project settings · Members). */
final class ProjectInvitations
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<array{id: string, email: string, role: string, project_role: string, expires_at: string}> */
    public function forProject(string $projectId): array
    {
        return $this->db->table('invitations')->where('status', 'pending')->where('expires_at', '>', now())
            ->whereRaw('project_grants @> ?::jsonb', [json_encode([['id' => $projectId]], JSON_THROW_ON_ERROR)])
            ->orderByDesc('created_at')->limit(200)->get(['id', 'email', 'role', 'project_grants', 'expires_at'])
            ->map(function (object $r) use ($projectId): array {
                /** @var list<array{id: string, role: string}> $grants */
                $grants = json_decode((string) $r->project_grants, true) ?: [];
                $grant = array_values(array_filter($grants, fn (array $g): bool => $g['id'] === $projectId))[0] ?? null;

                return ['id' => (string) $r->id, 'email' => (string) $r->email, 'role' => (string) $r->role, 'project_role' => (string) ($grant['role'] ?? 'commenter'), 'expires_at' => (string) $r->expires_at];
            })->all();
    }
}
