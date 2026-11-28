<?php

declare(strict_types=1);

namespace App\Modules\Import\Http\Controllers;

use App\Modules\Import\Application\Actions\ImportDrafts;
use App\Modules\Import\Application\Queries\ImportRuns;
use App\Modules\Import\Http\Requests\ColumnsRequest;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ImportController
{
    public function index(WorkspaceContext $context, ImportRuns $runs): JsonResponse
    {
        ImportDrafts::requireImporter($context);

        return new JsonResponse(['data' => $runs->recent()], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function show(WorkspaceContext $context, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        ImportDrafts::requireImporter($context);

        return new JsonResponse(['data' => $runs->one($run)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function create(WorkspaceContext $context, ImportDrafts $drafts, ImportRuns $runs): JsonResponse
    {
        return new JsonResponse(['data' => $runs->one($drafts->create($context))], 201);
    }

    public function addFile(Request $request, WorkspaceContext $context, ImportDrafts $drafts, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $input = $request->validate(['name' => ['required', 'string', 'min:1', 'max:255'], 'bytes' => ['required', 'integer', 'min:1']]);
        [$id, $upload] = $drafts->addFile($context, $run, (string) $input['name'], (int) $input['bytes']);

        return new JsonResponse(['data' => ['id' => $id, 'upload' => ['url' => $upload->url, 'method' => 'PUT', 'headers' => $upload->headers, 'expires_at' => $upload->expiresAt->format(DATE_ATOM)]]], 201);
    }

    public function uploaded(WorkspaceContext $context, ImportDrafts $drafts, ImportRuns $runs, string $slug, string $run, string $file): JsonResponse
    {
        $drafts->uploaded($context, $run, $file);

        return new JsonResponse(['data' => $runs->one($run)]);
    }

    public function columns(Request $request, WorkspaceContext $context, ImportDrafts $drafts, ImportRuns $runs, string $slug, string $run, string $file): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $input = $request->validate(ColumnsRequest::rulesFor());
        $drafts->columns($context, $run, $file, (array) $input['columns'], array_values((array) ($input['skip'] ?? [])));

        return new JsonResponse(['data' => $runs->one($run)]);
    }

    public function removeFile(WorkspaceContext $context, ImportDrafts $drafts, ImportRuns $runs, string $slug, string $run, string $file): JsonResponse
    {
        $drafts->removeFile($context, $run, $file);

        return new JsonResponse(['data' => $runs->one($run)]);
    }

    public function discard(WorkspaceContext $context, ImportDrafts $drafts, string $slug, string $run): JsonResponse
    {
        $drafts->discard($context, $run);

        return new JsonResponse(['data' => ['id' => $run]]);
    }

    /** The wizard, inside the workspace shell; only owners and admins see it. */
    public function page(WorkspaceContext $context, WorkspaceSummary $summary, string $slug, ?string $run = null): Response
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new ResourceNotFound;
        }

        return Inertia::render('Import/Wizard', ['workspace' => $summary->handle($context) ?? abort(404), 'runId' => $run]);
    }

    /** Visibility before validation: another workspace's import is 404, never 422. */
    private function visible(WorkspaceContext $context, ImportRuns $runs, string $run): void
    {
        ImportDrafts::requireImporter($context);
        $runs->one($run);
    }
}
