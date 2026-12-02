<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Actions\ManageAutomations;
use App\Modules\Tasks\Application\Queries\AutomationRunLog;
use App\Modules\Tasks\Domain\Automation\RuleDefinition;
use App\Modules\Tasks\Http\Requests\AutomationRuleRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M7.8 (ADR-0022, Figma 167:26630): a project's automation rules and their run log. Thin — every rule
 * is in ManageAutomations (who sees the project reads; the project admin manages: 403; another
 * project / workspace: 404).
 */
final class AutomationsController
{
    public function index(string $slug, string $project, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        return new JsonResponse(['data' => [...$manage->view($context, $project), 'limits' => ['conditions' => RuleDefinition::MAX_CONDITIONS, 'actions' => RuleDefinition::MAX_ACTIONS]]]);
    }

    public function store(AutomationRuleRequest $request, string $slug, string $project, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        return new JsonResponse(['data' => $manage->create($context, $project, $request->rule())], 201);
    }

    public function update(AutomationRuleRequest $request, string $slug, string $rule, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));

        return new JsonResponse(['data' => $manage->update($context, $rule, $version, $request->rule())]);
    }

    public function enabled(Request $request, string $slug, string $rule, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        return new JsonResponse(['data' => $manage->setEnabled($context, $rule, $version, (bool) $enabled)]);
    }

    public function resume(string $slug, string $rule, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        return new JsonResponse(['data' => $manage->resume($context, $rule)]);
    }

    public function duplicate(Request $request, string $slug, string $rule, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        return new JsonResponse(['data' => $manage->duplicate($context, $rule, $request->input('name'))], 201);
    }

    public function destroy(string $slug, string $rule, WorkspaceContext $context, ManageAutomations $manage): JsonResponse
    {
        $undo = $manage->delete($context, $rule);

        return new JsonResponse(['data' => ['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]]);
    }

    public function runs(Request $request, string $slug, string $project, WorkspaceContext $context, ProjectAccess $access, AutomationRunLog $log): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound; // whoever sees the project reads its run log
        }
        $filter = in_array($request->query('filter'), AutomationRunLog::FILTERS, true) ? (string) $request->query('filter') : 'all';
        $rule = $request->query('rule');
        $cursor = $request->query('cursor');

        return new JsonResponse(['data' => $log->page(
            $context, $project, $filter,
            is_string($rule) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $rule) === 1 ? $rule : null,
            is_string($cursor) ? $cursor : null,
        )]);
    }
}
