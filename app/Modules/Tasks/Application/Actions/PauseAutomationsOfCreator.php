<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0022: a rule speaks for its creator, so it stops when they can no longer —
 *  - MemberLeft: their rules in that workspace pause (`access`); the project's admins hear it;
 *  - AccountErased (spec 18): in every workspace their rules pause (`erased`) and lose their creator;
 *    deleted_by is emptied too. Rules are never deleted for it. A lost project role (no event) is
 *    caught at the rule's next run.
 */
final class PauseAutomationsOfCreator
{
    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly ManageAutomations $rules,
    ) {}

    public function left(MemberLeft $event): void
    {
        $this->in($event->workspaceId, function () use ($event): void {
            DB::transaction(function () use ($event): void {
                foreach (DB::table('automation_rules')->where('workspace_id', $event->workspaceId)->where('created_by', $event->sub)->whereNull('deleted_at')->lockForUpdate()->get() as $rule) {
                    $this->rules->pause($rule, 'access', $this->rules->projectAdmins($event->workspaceId, trim((string) $rule->project_id)));
                }
            });
        });
    }

    public function erased(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('automation_rules')->where('deleted_by', $event->sub)->update(['deleted_by' => null]);
        $workspaces = $owner->table('automation_rules')->where('created_by', $event->sub)->distinct()->pluck('workspace_id')->map(fn ($id): string => trim((string) $id))->all();
        foreach ($workspaces as $workspaceId) {
            $this->in($workspaceId, function () use ($workspaceId, $event): void {
                DB::transaction(function () use ($workspaceId, $event): void {
                    foreach (DB::table('automation_rules')->where('workspace_id', $workspaceId)->where('created_by', $event->sub)->lockForUpdate()->get() as $rule) {
                        $admins = $rule->deleted_at === null ? $this->rules->projectAdmins($workspaceId, trim((string) $rule->project_id)) : [];
                        $this->rules->pause($rule, 'erased', $admins, forgetCreator: true);
                    }
                });
            });
        }
    }

    /** @param \Closure(): mixed $work */
    private function in(string $workspaceId, \Closure $work): void
    {
        $this->scope->run(WorkspaceContext::scoped(QueueAutomations::ACTOR, $workspaceId, 'owner'), $work);
    }
}
