<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Fields\Domain\Events\TaskFieldsChanged;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tasks\Domain\Contracts\TaskVersions;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * M6.13 (H19): a person-type custom field that named an erased account becomes empty. The value
 * row goes (a person field's row holds nothing else; a null value_sub would read as an unnamed
 * person — H71 (3)), so every reader sees "no value".
 *
 * Review B2: per workspace inside its scope; each emptied field audited (`task.field_cleared`,
 * actor system:erasure, reason account_erased); each task's version moves on (rule 7) and one
 * TaskFieldsChanged per task goes through the outbox (realtime; the value never on the wire).
 */
final class ForgetErasedFieldValues
{
    public const ACTOR = 'system:erasure';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly TaskVersions $versions,
    ) {}

    public function handle(AccountErased $event): void
    {
        $sub = $event->sub;
        $workspaces = DB::connection('pgsql_owner')->table('task_field_values')->where('value_sub', $sub)
            ->distinct()->pluck('workspace_id')->map(fn ($id): string => trim((string) $id))->all();
        foreach ($workspaces as $workspaceId) {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($workspaceId, $sub): void {
                $rows = $this->db->table('task_field_values')->where('value_sub', $sub)
                    ->orderBy('task_id')->orderBy('field_id')->lockForUpdate()->get(['id', 'task_id', 'field_id']);
                $tasks = [];
                foreach ($rows as $row) {
                    $taskId = trim((string) $row->task_id);
                    $fieldId = trim((string) $row->field_id);
                    $this->db->table('task_field_values')->where('id', $row->id)->delete();
                    $this->audit->record('task.field_cleared', $workspaceId, 'task', $taskId,
                        ['field_id' => $fieldId, 'value_sub' => $sub], ['field_id' => $fieldId, 'reason' => 'account_erased'], self::ACTOR);
                    $tasks[$taskId] = true;
                }
                foreach (array_keys($tasks) as $taskId) {
                    $this->versions->bump((string) $taskId);
                    $this->outbox->record(new TaskFieldsChanged('field', $workspaceId, (string) $taskId, self::ACTOR));
                }
            });
        }
    }
}
