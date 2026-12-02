<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Http\Controllers;

use App\Modules\Realtime\Application\Actions\CrdtLog;
use App\Modules\Realtime\Http\Requests\CrdtWriteRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M7.10 (ADR-0024): /api/v1/w/{slug}/crdt/{subject}/{id} — state, pull, append, snapshot,
 * checkpoint. Thin: every rule (404 → 403 → shape → limits) lives in CrdtLog. The subject comes from
 * the route (one literal path per subject), its id from the route parameter the subject names.
 */
final class CrdtController
{
    public function state(Request $request, WorkspaceContext $context, CrdtLog $log): JsonResponse
    {
        [$type, $id] = self::subject($request);

        return new JsonResponse(['data' => $log->state($context, $type, $id)]);
    }

    public function pull(Request $request, WorkspaceContext $context, CrdtLog $log): JsonResponse
    {
        [$type, $id] = self::subject($request);

        return new JsonResponse(['data' => $log->pull($context, $type, $id, $request->query('epoch'), $request->query('after'))]);
    }

    public function append(CrdtWriteRequest $request, WorkspaceContext $context, CrdtLog $log): JsonResponse
    {
        [$type, $id] = self::subject($request);
        $result = $log->append($context, $type, $id, $request->input());
        $created = $result['created'];
        unset($result['created']);

        return new JsonResponse(['data' => $result], $created ? 201 : 200);
    }

    public function snapshot(CrdtWriteRequest $request, WorkspaceContext $context, CrdtLog $log): JsonResponse
    {
        [$type, $id] = self::subject($request);

        return new JsonResponse(['data' => ['upto_seq' => $log->snapshot($context, $type, $id, $request->input())]], 201);
    }

    public function checkpoint(CrdtWriteRequest $request, WorkspaceContext $context, CrdtLog $log): JsonResponse
    {
        [$type, $id] = self::subject($request);

        return new JsonResponse(['data' => $log->checkpoint($context, $type, $id, $request->input())]);
    }

    /** @return array{0: string, 1: string} */
    private static function subject(Request $request): array
    {
        $type = (string) $request->route('subject');
        $id = $request->route((string) $request->route('subject_param'));

        return [$type, is_string($id) ? $id : ''];
    }
}
