<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * The Undo of regenerating or revoking a personal calendar feed / e-mail address (rule 4): the
 * previous secret works again (same URL, same address) and the one made in its place stops at once.
 * Only for the person who did it (the token is theirs; the sub is checked again here).
 */
final class RestorePersonalIntegration implements Undoable
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $kind = (string) ($payload['kind'] ?? '');
        $table = ManagePersonalIntegrations::table($kind);
        if (($payload['sub'] ?? null) !== $context->sub) {
            throw new ResourceNotFound;
        }
        $this->db->transaction(function () use ($table, $kind, $payload, $context): void {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:integration:{$kind}:{$context->sub}"]);
            $restore = $this->db->table($table)->where('id', (string) $payload['restore'])->where('sub', $context->sub)->first();
            if ($restore === null) {
                throw new ResourceNotFound; // pruned since (more than ten minutes)
            }
            // Whatever is live now goes (the regenerated one, or one made since): one live row per person.
            $this->db->table($table)->where('sub', $context->sub)->whereNull('revoked_at')->where('id', '!=', $restore->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->db->table($table)->where('id', $restore->id)->update(['revoked_at' => null, 'updated_at' => now()]);
            $this->audit->record("integration.{$kind}_restored", null, 'integration', (string) $restore->id, null, ['kind' => $kind], $context->sub);
        });
    }
}
