<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\ManageAutomations;
use App\Modules\Tasks\Domain\Automation\RuleDefinition;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create (POST: name, trigger and actions required) or change (PATCH: any of them) an automation rule.
 * The outer shape only — the schema of the trigger, conditions and actions and every reference is
 * RuleDefinition's and ManageAutomations' (422 with the offending path).
 */
final class AutomationRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        // ManageAutomations decides — before the body, so who may not manage gets 404 / 403, never a 422.
        $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext) {
            throw new ResourceNotFound;
        }
        $project = $this->route('project');
        $rule = $this->route('rule');
        app(ManageAutomations::class)->authorize($context, is_string($project) ? $project : null, is_string($rule) ? $rule : null);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:'.RuleDefinition::NAME_MAX],
            'enabled' => ['sometimes', 'boolean'],
            'trigger' => [$required, 'array'],
            'conditions' => ['sometimes', 'array', 'max:'.RuleDefinition::MAX_CONDITIONS],
            'actions' => [$required, 'array', 'min:1', 'max:'.RuleDefinition::MAX_ACTIONS],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'automations.errors.name',
            'name.max' => 'automations.errors.name',
            'trigger.required' => 'automations.errors.trigger',
            'actions.required' => 'automations.errors.no_actions',
            'actions.min' => 'automations.errors.no_actions',
            'actions.max' => 'automations.errors.too_many',
            'conditions.max' => 'automations.errors.too_many',
        ];
    }

    /** @return array<string, mixed> */
    public function rule(): array
    {
        return $this->only(['name', 'enabled', 'trigger', 'conditions', 'actions']);
    }
}
