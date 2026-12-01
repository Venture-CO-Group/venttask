<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Application\Actions\InboxMarks;
use App\Modules\Notifications\Application\Actions\SendDigests;
use App\Modules\Notifications\Application\Queries\Inbox;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Notifications\Http\Requests\NotificationSettingsRequest;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** My Inbox across my workspaces (spec 10) and my notification settings. Thin. */
final class InboxController
{
    public function index(Request $request, WorkspaceContext $context, MyWorkspaces $workspaces, Inbox $inbox): JsonResponse
    {
        $memberships = $workspaces->handle($context->sub);
        $workspace = $request->query('workspace', 'all');
        if (! is_string($workspace) || ($workspace !== 'all' && ! in_array($workspace, array_column($memberships, 'id'), true))) {
            throw new ResourceNotFound;
        }
        $filter = $request->query('filter', 'all');
        $cursor = $request->query('cursor');

        return new JsonResponse([
            ...$inbox->handle($context->sub, $memberships, $workspace === 'all' ? null : $workspace, in_array($filter, Inbox::FILTERS, true) ? (string) $filter : 'all', is_string($cursor) ? $cursor : null),
            'workspaces' => array_map(fn (array $m): array => ['id' => $m['id'], 'slug' => $m['slug'], 'name' => $m['name']], $memberships),
        ]);
    }

    public function count(WorkspaceContext $context, Inbox $inbox): JsonResponse
    {
        return new JsonResponse(['unread' => $inbox->unread($context->sub)]);
    }

    public function mark(string $notification, string $mark, WorkspaceContext $context, InboxMarks $marks): JsonResponse
    {
        $marks->mark($context->sub, $notification, $mark);

        return new JsonResponse(['data' => ['id' => $notification, 'mark' => $mark]]);
    }

    public function readAll(Request $request, WorkspaceContext $context, InboxMarks $marks, MyWorkspaces $workspaces): JsonResponse
    {
        $workspace = $request->input('workspace');
        if (is_string($workspace) && $workspace !== 'all' && ! in_array($workspace, array_column($workspaces->handle($context->sub), 'id'), true)) {
            throw new ResourceNotFound;
        }

        return new JsonResponse(['data' => ['read' => $marks->readAll($context->sub, is_string($workspace) && $workspace !== 'all' ? $workspace : null)]]);
    }

    public function settings(WorkspaceContext $context, NotificationSettings $settings): JsonResponse
    {
        return new JsonResponse(['data' => $settings->of($context->sub)]);
    }

    public function saveSettings(NotificationSettingsRequest $request, WorkspaceContext $context, InboxMarks $marks, NotificationSettings $settings): JsonResponse
    {
        $marks->saveSettings($context->sub, NotificationSettings::merge($settings->of($context->sub), $request->settings()));

        return new JsonResponse(['data' => $settings->of($context->sub)]);
    }

    /** M6.10 extra 6 (Figma 160:26609): a preview of my summary e-mail, now, to my own address. */
    public function testDigest(WorkspaceContext $context, SendDigests $digests): JsonResponse
    {
        return new JsonResponse(['data' => ['sent' => $digests->preview($context->sub, now()->toDateTimeImmutable())]], 202);
    }

    /** M6.10 extra 6: the projects of this workspace I muted ("Mute a project…"). */
    public function mutes(WorkspaceContext $context, InboxMarks $marks): JsonResponse
    {
        return new JsonResponse(['data' => $marks->mutedProjects($context)]);
    }

    public function muted(string $slug, string $project, WorkspaceContext $context, InboxMarks $marks): JsonResponse
    {
        return new JsonResponse(['data' => ['muted' => $marks->muted($context, $project)]]);
    }

    public function mute(Request $request, string $slug, string $project, WorkspaceContext $context, InboxMarks $marks): JsonResponse
    {
        $marks->mute($context, $project, $request->isMethod('PUT'));

        return new JsonResponse(['data' => ['muted' => $request->isMethod('PUT')]]);
    }
}
