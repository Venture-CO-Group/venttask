<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Actions;

use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\CustomerRef;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/** The one writer of subscriptions_mirror and entitlements — in the workspace's own scope (RLS). */
final class WriteBillingMirror
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
    ) {}

    /**
     * Creates the workspace's row if needed and sets the given columns.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, int|null>|null  $features  the snapshot's features (replace all), or null to keep them
     * @param  (Closure(): void)|null  $also  more writes in the same scope and transaction (the audit row)
     */
    public function write(string $workspaceId, array $columns, ?array $features = null, ?Closure $also = null): void
    {
        $this->scope->run(BillingMirror::context($workspaceId), function () use ($workspaceId, $columns, $features, $also): void {
            $now = now();
            $this->db->table('subscriptions_mirror')->insertOrIgnore([
                'id' => (string) Str::ulid(), 'workspace_id' => $workspaceId,
                'customer_ref' => CustomerRef::forWorkspace($workspaceId), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db->table('subscriptions_mirror')->where('workspace_id', $workspaceId)->update([...$columns, 'updated_at' => $now]);
            if ($also !== null) {
                $also();
            }
            if ($features === null) {
                return;
            }
            $this->db->table('entitlements')->where('workspace_id', $workspaceId)->delete();
            $rows = [];
            foreach ($features as $key => $value) {
                $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $workspaceId, 'key' => mb_substr($key, 0, 100), 'value' => $value === null ? null : max(0, $value), 'created_at' => $now, 'updated_at' => $now];
            }
            if ($rows !== []) {
                $this->db->table('entitlements')->insert($rows);
            }
        });
    }

    /** Whether the workspace exists and is not deleted (an event may name one that is gone). */
    public function workspaceLive(string $workspaceId): bool
    {
        return $this->scope->run(BillingMirror::context($workspaceId), fn (): bool => $this->db->table('workspaces')
            ->where('id', $workspaceId)->whereNull('deleted_at')->exists());
    }
}
