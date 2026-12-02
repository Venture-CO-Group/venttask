<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Fields\Domain\Contracts\AutomationFieldWrites;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\AssignableMembers;
use App\Modules\Tasks\Application\Queries\AutomationRules;
use App\Modules\Tasks\Domain\Automation\RuleDefinition;
use App\Modules\Tasks\Domain\Events\AutomationPaused;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M7.8 (ADR-0022, Figma 167:26630): a project's automation rules. Whoever sees the project reads
 * them; the project admin (and the workspace owner / admin) creates, edits (If-Match), switches,
 * resumes, duplicates and deletes (Undo, rule 4). A rule runs as whoever last saved it — saving makes
 * the saver its creator, so nobody can make a rule act with someone else's rights. Every referenced
 * section, label, custom field and person must be the project's (422 otherwise).
 */
final class ManageAutomations
{
    /** Security review (storms): a project has at most this many live rules. */
    public const MAX_RULES = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
        private readonly AssignableMembers $assignable,
        private readonly AutomationFieldWrites $fields,
        private readonly AutomationRules $rules,
        private readonly MembershipRole $memberships,
        private readonly WorkspaceMembers $members,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * The list for whoever sees the project (404 otherwise).
     *
     * @return array{rules: list<array<string, mixed>>, can_manage: bool, catalogue: array<string, mixed>}
     */
    public function view(WorkspaceContext $context, string $projectId): array
    {
        $role = $this->projects->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        $rules = $this->rules->ofProject($projectId);
        $manage = $role->canManage();

        return [
            'rules' => $rules,
            'can_manage' => $manage,
            'catalogue' => $this->rules->catalogue($context, $projectId, $manage ? $this->assignable->of($context, $projectId) : [], $rules),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  name, trigger, conditions, actions (validated here)
     * @return array<string, mixed>
     */
    public function create(WorkspaceContext $context, string $projectId, array $input): array
    {
        $this->requireManager($context, $projectId);
        $name = RuleDefinition::name($input['name'] ?? null);
        $rule = $this->checked($context, $projectId, $input);
        if ($this->db->table('automation_rules')->where('project_id', $projectId)->whereNull('deleted_at')->count() >= self::MAX_RULES) {
            throw ValidationException::withMessages(['rule' => 'automations.errors.limit']);
        }

        return $this->db->transaction(function () use ($context, $projectId, $name, $rule, $input): array {
            $id = (string) Str::ulid();
            $this->db->table('automation_rules')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'name' => $name,
                'enabled' => (bool) ($input['enabled'] ?? true), 'created_by' => $context->sub,
                'trigger' => json_encode($rule['trigger'], JSON_THROW_ON_ERROR), 'conditions' => json_encode($rule['conditions'], JSON_THROW_ON_ERROR),
                'actions' => json_encode($rule['actions'], JSON_THROW_ON_ERROR), 'schema_version' => RuleDefinition::SCHEMA_VERSION,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('automation.created', $context->workspaceId, 'automation_rule', $id, null, ['project_id' => $projectId, 'trigger' => $rule['trigger']['type']], $context->sub);

            return $this->rules->one($id) ?? throw new ResourceNotFound;
        });
    }

    /**
     * Rule 7: a stale version is 409 with the rule as it is now. The saver becomes the rule's creator;
     * a rule paused because its creator lost access (or was erased) runs again — as the saver.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(WorkspaceContext $context, string $ruleId, int $version, array $input): array
    {
        return $this->db->transaction(function () use ($context, $ruleId, $version, $input): array {
            $row = $this->find($context, $ruleId);
            $this->expect($row, $version);
            $changes = ['created_by' => $context->sub];
            if (array_key_exists('name', $input)) {
                $changes['name'] = RuleDefinition::name($input['name']);
            }
            // Always checked again: the saver becomes the one it runs as, so its references must be theirs.
            $rule = $this->checked($context, trim((string) $row->project_id), [
                'trigger' => $input['trigger'] ?? json_decode((string) $row->trigger, true),
                'conditions' => array_key_exists('conditions', $input) ? $input['conditions'] : json_decode((string) $row->conditions, true),
                'actions' => $input['actions'] ?? json_decode((string) $row->actions, true),
            ]);
            $changes += [
                'trigger' => json_encode($rule['trigger'], JSON_THROW_ON_ERROR), 'conditions' => json_encode($rule['conditions'], JSON_THROW_ON_ERROR),
                'actions' => json_encode($rule['actions'], JSON_THROW_ON_ERROR), 'schema_version' => RuleDefinition::SCHEMA_VERSION,
            ];
            if (in_array($row->paused_reason, ['access', 'erased'], true)) {
                $changes += ['paused_reason' => null, 'paused_at' => null];
            }
            $this->db->table('automation_rules')->where('id', $ruleId)->update([...$changes, 'version' => $version + 1, 'updated_at' => now()]);
            $this->audit->record('automation.updated', $context->workspaceId, 'automation_rule', $ruleId, null, ['fields' => array_keys($changes)], $context->sub);

            return $this->rules->one($ruleId) ?? throw new ResourceNotFound;
        });
    }

    /** @return array<string, mixed> */
    public function setEnabled(WorkspaceContext $context, string $ruleId, int $version, bool $enabled): array
    {
        return $this->db->transaction(function () use ($context, $ruleId, $version, $enabled): array {
            $row = $this->find($context, $ruleId);
            $this->expect($row, $version);
            // Switching someone else's rule on makes it run as the one who did (security review S1).
            $this->db->table('automation_rules')->where('id', $ruleId)->update(['enabled' => $enabled, 'version' => $version + 1, 'updated_at' => now(), ...($enabled ? ['created_by' => $context->sub] : [])]);
            $this->audit->record($enabled ? 'automation.enabled' : 'automation.disabled', $context->workspaceId, 'automation_rule', $ruleId, null, null, $context->sub);

            return $this->rules->one($ruleId) ?? throw new ResourceNotFound;
        });
    }

    /**
     * Resume a paused rule (Figma 175:27609): it runs again, switched on, as the one who resumed it —
     * its references checked for them (one that names an erased person: 422).
     *
     * @return array<string, mixed>
     */
    public function resume(WorkspaceContext $context, string $ruleId): array
    {
        return $this->db->transaction(function () use ($context, $ruleId): array {
            $row = $this->find($context, $ruleId);
            // It runs as the one who resumes it (security review S1): its references are checked for them.
            $this->checked($context, trim((string) $row->project_id), [
                'trigger' => json_decode((string) $row->trigger, true), 'conditions' => json_decode((string) $row->conditions, true), 'actions' => json_decode((string) $row->actions, true),
            ]);
            $this->db->table('automation_rules')->where('id', $ruleId)->update([
                'paused_reason' => null, 'paused_at' => null, 'enabled' => true, 'created_by' => $context->sub, 'version' => (int) $row->version + 1, 'updated_at' => now(),
            ]);
            $this->audit->record('automation.resumed', $context->workspaceId, 'automation_rule', $ruleId, ['paused_reason' => $row->paused_reason], null, $context->sub);

            return $this->rules->one($ruleId) ?? throw new ResourceNotFound;
        });
    }

    /**
     * A copy of the rule under a new name, switched off (it would act twice on every event), running
     * as the person who copied it.
     *
     * @return array<string, mixed>
     */
    public function duplicate(WorkspaceContext $context, string $ruleId, mixed $name): array
    {
        $name = RuleDefinition::name($name);

        return $this->db->transaction(function () use ($context, $ruleId, $name): array {
            $row = $this->find($context, $ruleId);
            $id = (string) Str::ulid();
            $this->db->table('automation_rules')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => trim((string) $row->project_id), 'name' => $name,
                'enabled' => false, 'created_by' => $context->sub, 'trigger' => $row->trigger, 'conditions' => $row->conditions,
                'actions' => $row->actions, 'schema_version' => (int) $row->schema_version, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('automation.duplicated', $context->workspaceId, 'automation_rule', $id, null, ['from' => $ruleId], $context->sub);

            return $this->rules->one($id) ?? throw new ResourceNotFound;
        });
    }

    public function delete(WorkspaceContext $context, string $ruleId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $ruleId): IssuedUndo {
            $this->find($context, $ruleId);
            $this->db->table('automation_rules')->where('id', $ruleId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('automation.deleted', $context->workspaceId, 'automation_rule', $ruleId, null, null, $context->sub);

            return $this->undo->issue(RestoreAutomationRule::class, ['rule_id' => $ruleId]);
        });
    }

    public function restore(WorkspaceContext $context, string $ruleId): void
    {
        $this->db->transaction(function () use ($context, $ruleId): void {
            $row = $this->db->table('automation_rules')->where('id', $ruleId)->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $this->requireManager($context, trim((string) $row->project_id));
            $this->db->table('automation_rules')->where('id', $ruleId)->update(['deleted_at' => null, 'deleted_by' => null, 'created_by' => $context->sub, 'version' => (int) $row->version + 1, 'updated_at' => now()]);
            $this->audit->record('automation.restored', $context->workspaceId, 'automation_rule', $ruleId, null, null, $context->sub);
        });
    }

    /**
     * Before a body is read (the request's authorize): 404 when the person cannot see the project /
     * the rule's project, 403 when they only see it — never a 422 that would tell them more.
     */
    public function authorize(WorkspaceContext $context, ?string $projectId, ?string $ruleId): void
    {
        if ($ruleId !== null) {
            $projectId = $this->db->table('automation_rules')->where('id', $ruleId)->whereNull('deleted_at')->value('project_id');
            if ($projectId === null) {
                throw new ResourceNotFound;
            }
        }
        $this->requireManager($context, trim((string) $projectId));
    }

    /**
     * The rule pauses itself (loop protection, lost access, erasure) and says so in the Inbox. Called
     * inside the caller's transaction, in the rule's workspace scope. Nothing when it is paused already.
     *
     * @param  list<string>|null  $recipients  null: the creator
     */
    public function pause(object $rule, string $reason, ?array $recipients = null, bool $forgetCreator = false): void
    {
        $id = (string) $rule->id;
        $changed = $this->db->table('automation_rules')->where('id', $id)->whereNull('paused_reason')->update([
            'paused_reason' => $reason, 'paused_at' => now(), 'version' => $this->db->raw('version + 1'), 'updated_at' => now(),
            ...($forgetCreator ? ['created_by' => null] : []),
        ]);
        if ($forgetCreator && $changed === 0) {
            $this->db->table('automation_rules')->where('id', $id)->update(['created_by' => null, 'updated_at' => now()]);
        }
        if ($changed === 0) {
            return;
        }
        $workspaceId = trim((string) $rule->workspace_id);
        $projectId = trim((string) $rule->project_id);
        $recipients ??= array_values(array_filter([is_string($rule->created_by) ? $rule->created_by : null]));
        $this->audit->record('automation.paused', $workspaceId, 'automation_rule', $id, null, ['reason' => $reason], 'system:automations');
        $this->outbox->record(new AutomationPaused($workspaceId, $projectId, $id, (string) $rule->name, $reason, $recipients));
        Log::info('automation.paused', ['event' => 'automation.paused', 'workspace_id' => $workspaceId, 'rule_id' => $id, 'reason' => $reason]);
    }

    /**
     * The project admins of a rule's project (who hear that its creator left the workspace).
     *
     * @return list<string>
     */
    public function projectAdmins(string $workspaceId, string $projectId): array
    {
        $members = array_map(fn (array $m): array => ['sub' => $m['sub'], 'role' => $m['role']], $this->members->handle(WorkspaceContext::scoped('system:automations', $workspaceId, 'owner')));
        $roles = array_column($members, 'role', 'sub');

        return array_values(array_filter($this->projects->whoSees($workspaceId, $projectId, $members), fn (string $sub): bool => $this->projects->roleFor(WorkspaceContext::scoped($sub, $workspaceId, (string) $roles[$sub]), $projectId)?->canManage() ?? false));
    }

    /** Whether the rule's creator may still run it: a member who may edit tasks in its project. */
    public function creatorMayRun(object $rule): bool
    {
        $sub = is_string($rule->created_by) ? $rule->created_by : null;
        $workspaceId = trim((string) $rule->workspace_id);
        $role = $sub === null ? null : $this->memberships->of($sub, $workspaceId);
        if ($sub === null || $role === null) {
            return false;
        }

        return $this->projects->roleFor(WorkspaceContext::scoped($sub, $workspaceId, $role), trim((string) $rule->project_id))?->canEditTasks() ?? false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{trigger: array<string, mixed>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     */
    private function checked(WorkspaceContext $context, string $projectId, array $input): array
    {
        $rule = RuleDefinition::normalize($input['trigger'] ?? null, $input['conditions'] ?? [], $input['actions'] ?? null);
        $refs = $rule['refs'];
        $errors = [];
        foreach ($refs['sections'] as $id) {
            if (($this->sections->find($id)['project_id'] ?? null) !== $projectId) {
                $errors['refs.sections'] = 'automations.errors.section';
            }
        }
        if (array_diff($refs['labels'], $this->fields->existingLabels($refs['labels'])) !== []) {
            $errors['refs.labels'] = 'automations.errors.label';
        }
        if (array_diff($refs['fields'], $this->fields->fieldsOfProject($projectId, $refs['fields'])) !== []) {
            $errors['refs.fields'] = 'automations.errors.field';
        }
        if ($refs['people'] !== [] && array_diff($refs['people'], $this->assignable->of($context, $projectId)) !== []) {
            $errors['refs.people'] = 'automations.errors.person';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['trigger' => $rule['trigger'], 'conditions' => $rule['conditions'], 'actions' => $rule['actions']];
    }

    private function expect(object $row, int $version): void
    {
        if ((int) $row->version !== $version) {
            throw new VersionConflict($this->rules->one((string) $row->id) ?? [], (int) $row->version);
        }
    }

    /** A live rule of a project the person manages: 404 when they cannot see the project, 403 when they only see it. */
    private function find(WorkspaceContext $context, string $ruleId): object
    {
        $row = $this->db->table('automation_rules')->where('id', $ruleId)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($row === null) {
            throw new ResourceNotFound;
        }
        $this->requireManager($context, trim((string) $row->project_id));

        return $row;
    }

    private function requireManager(WorkspaceContext $context, string $projectId): ProjectRole
    {
        $role = $this->projects->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }

        return $role;
    }
}
