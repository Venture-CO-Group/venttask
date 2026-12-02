<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0021: an endpoint speaks for its creator, so it stops when they can no longer —
 *  - MemberLeft: their endpoints in that workspace switch off (`creator_lost_access`), the other admins hear it;
 *  - AccountErased (spec 18): in every workspace the endpoint loses its creator and switches off
 *    (`creator_erased`); deleted_by is emptied too. A lost admin role (no event) is caught at the next
 *    event, delivery or nightly sweep (webhooks:prune).
 */
final class EndWebhooksOfCreator
{
    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly WebhookEndpointGuard $guard,
    ) {}

    public function left(MemberLeft $event): void
    {
        $this->in($event->workspaceId, function () use ($event): void {
            foreach (DB::table('webhook_endpoints')->where('workspace_id', $event->workspaceId)->where('created_by', $event->sub)->whereNull('deleted_at')->get() as $endpoint) {
                $this->guard->disable($endpoint, 'creator_lost_access');
            }
        });
    }

    public function erased(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('webhook_endpoints')->where('deleted_by', $event->sub)->update(['deleted_by' => null]);
        // Whose rights built a body: gone with the person (such a body is never sent again — no owner matches null).
        $owner->table('webhook_deliveries')->where('built_for', $event->sub)->update(['built_for' => null, 'payload' => null, 'next_attempt_at' => null, 'status' => DB::raw("case when status in ('pending', 'retrying') then 'failed' else status end")]);
        $workspaces = $owner->table('webhook_endpoints')->where('created_by', $event->sub)->distinct()->pluck('workspace_id')->map(fn ($id): string => trim((string) $id))->all();
        foreach ($workspaces as $workspaceId) {
            $this->in($workspaceId, function () use ($workspaceId, $event): void {
                foreach (DB::table('webhook_endpoints')->where('workspace_id', $workspaceId)->where('created_by', $event->sub)->get() as $endpoint) {
                    $this->guard->disable($endpoint, 'creator_erased', forgetCreator: true);
                }
            });
        }
    }

    /** @param \Closure(): mixed $work */
    private function in(string $workspaceId, \Closure $work): void
    {
        $this->scope->run(WorkspaceContext::scoped(WebhookEndpointGuard::ACTOR, $workspaceId, 'owner'), $work);
    }
}
