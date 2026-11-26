<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Projects\Application\Actions\ManageSections;
use App\Modules\Projects\Http\Requests\SectionRequest;
use App\Modules\Projects\Http\Resources\SectionResource;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class SectionController
{
    public function store(SectionRequest $request, string $slug, string $project, WorkspaceContext $context, ManageSections $sections): JsonResponse
    {
        /** @var array{name: string, is_done_column?: bool, after_id?: string|null, before_id?: string|null} $data */
        $data = $request->validated();

        return (new SectionResource($sections->create($context, $project, $data)))->response()->setStatusCode(201);
    }

    public function update(SectionRequest $request, string $slug, string $section, WorkspaceContext $context, ManageSections $sections): JsonResponse
    {
        /** @var array{name?: string, is_done_column?: bool, after_id?: string|null, before_id?: string|null} $data */
        $data = $request->validated();

        return (new SectionResource($sections->update($context, $section, $data)))->response();
    }

    public function destroy(string $slug, string $section, WorkspaceContext $context, ManageSections $sections): JsonResponse
    {
        $undo = $sections->delete($context, $section);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}
