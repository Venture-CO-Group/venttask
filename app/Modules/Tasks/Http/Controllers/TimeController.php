<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Actions\TakeOverTimer;
use App\Modules\Tasks\Application\Actions\TrackTime;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskTime;
use App\Modules\Tasks\Application\Queries\TimeExport;
use App\Modules\Tasks\Http\Requests\TimeEntryRequest;
use App\Modules\Tasks\Http\Requests\TimeExportRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M6.4 T5 (spec 23.4): time on a task, the stopwatch, the CSV. Thin: TrackTime decides. */
final class TimeController
{
    /** GET …/tasks/{task}/time — the estimate, the totals (subtasks included) and the entries I may read. */
    public function show(string $slug, string $task, WorkspaceContext $context, TaskTime $time): JsonResponse
    {
        return new JsonResponse(['data' => $time->summary($context, $task)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function store(TimeEntryRequest $request, string $slug, string $task, WorkspaceContext $context, TrackTime $track): JsonResponse
    {
        return new JsonResponse(['data' => $track->log($context, $task, $request->entry())], 201);
    }

    public function update(TimeEntryRequest $request, string $slug, string $task, string $entry, WorkspaceContext $context, TrackTime $track): JsonResponse
    {
        return new JsonResponse(['data' => $track->update($context, $task, $entry, $request->entry())]);
    }

    public function destroy(string $slug, string $task, string $entry, WorkspaceContext $context, TrackTime $track): JsonResponse
    {
        $undo = $track->delete($context, $task, $entry);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }

    /** POST …/tasks/{task}/timer — starts my stopwatch on it (one running at a time, everywhere). */
    public function start(string $slug, string $task, WorkspaceContext $context, TaskAccess $access, TrackTime $track): JsonResponse
    {
        if ($access->roleForId($context, $task) === null) {
            throw new ResourceNotFound;
        }

        return new JsonResponse(['data' => $track->start($context, $task)], 201);
    }

    /** GET …/timer — my running timer as a page of this workspace shows it (title only when it runs here). */
    public function running(Request $request, WorkspaceContext $context, TaskTime $time): JsonResponse
    {
        return new JsonResponse(['data' => $time->running($context->sub, $context)], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** POST …/tasks/{task}/timer/take-over — "Stop it & start here" (M6.10, Figma 155:26137): with an Undo when one stopped elsewhere. */
    public function takeOver(string $slug, string $task, WorkspaceContext $context, TaskAccess $access, TakeOverTimer $takeOver): JsonResponse
    {
        if ($access->roleForId($context, $task) === null) {
            throw new ResourceNotFound;
        }
        $result = $takeOver->handle($context, $task);

        return new JsonResponse([
            'data' => $result['entry'],
            'stopped' => $result['stopped'],
            'undo_token' => $result['undo']?->token,
            'undo_expires_at' => $result['undo']?->expiresAt->format(DATE_ATOM),
        ], 201);
    }

    /** GET /api/v1/me/timer — where my own timer runs (M6.10, Figma 155:26137): only what I may know. */
    public function mine(Request $request, TaskTime $time): JsonResponse
    {
        return new JsonResponse(['data' => $time->mine((string) $request->user()?->getAuthIdentifier())], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** POST /api/v1/me/timer/stop — stops my timer wherever it runs; says nothing of where. */
    public function stop(Request $request, TrackTime $track): JsonResponse
    {
        $result = $track->stopMine((string) $request->user()?->getAuthIdentifier());

        return new JsonResponse(['data' => ['stopped' => $result['stopped']]]);
    }

    /** GET …/time-entries/export?project= — CSV: a project's (its admin) or my own. */
    public function export(TimeExportRequest $request, string $slug, WorkspaceContext $context, TimeExport $export): Response
    {
        $file = $export->handle($context, $request->validated('scope'), $request->validated('task'), $request->validated('project'), $request->validated('from'), $request->validated('to'), app()->getLocale());
        $name = trim((string) preg_replace('/[^\pL\pN._-]+/u', '-', $file['name']), '-');

        return new Response($file['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="time.csv"; filename*=UTF-8\'\''.rawurlencode(($name !== '' ? mb_substr($name, 0, 80) : 'time').'-time.csv'),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
