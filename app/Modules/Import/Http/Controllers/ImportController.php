<?php

declare(strict_types=1);

namespace App\Modules\Import\Http\Controllers;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Import\Application\Actions\AsanaConnection;
use App\Modules\Import\Application\Actions\ControlImport;
use App\Modules\Import\Application\Actions\ImportDrafts;
use App\Modules\Import\Application\Actions\MondayConnection;
use App\Modules\Import\Application\Queries\ImportPlan;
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

    public function plan(WorkspaceContext $context, ImportPlan $plan, ControlImport $control, string $slug, string $run): JsonResponse
    {
        ImportDrafts::requireImporter($context);

        return new JsonResponse(['data' => [...$plan->handle($context, $run), 'changed_since' => $control->changedSince($run)]], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function map(Request $request, WorkspaceContext $context, ControlImport $control, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $input = $request->validate([
            'people' => ['present', 'array', 'max:2000'],
            'people.*.action' => ['required', 'in:member,invite,none'],
            'people.*.sub' => ['nullable', 'string', 'max:255'],
            'fields' => ['present', 'array', 'max:50'],
            'fields.*' => ['array', 'max:200'],
            'fields.*.*.action' => ['required', 'in:create,skip'],
            'fields.*.*.type' => ['nullable', 'in:text,number,select,multi_select,date,person,checkbox'],
        ]);
        $control->map($context, $run, ['people' => $input['people'], 'fields' => $input['fields']]);

        return new JsonResponse(['data' => $runs->one($run)]);
    }

    public function configure(Request $request, WorkspaceContext $context, ControlImport $control, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $input = $request->validate([
            'completed' => ['required', 'in:all,recent,open'],
            'visibility' => ['required', 'in:workspace,private'],
            'keep_dates' => ['required', 'boolean'],
            'milestones' => ['required', 'boolean'],
            'email_report' => ['required', 'boolean'],
            'targets' => ['present', 'array', 'max:50'],
            'targets.*.mode' => ['required', 'in:new,existing'],
            'targets.*.project_id' => ['nullable', 'string', 'size:26'],
            'targets.*.name' => ['nullable', 'string', 'max:120'],
        ]);
        $control->configure($context, $run, $input);

        return new JsonResponse(['data' => $runs->one($run)]);
    }

    public function start(WorkspaceContext $context, ControlImport $control, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $control->start($context, $run);

        return new JsonResponse(['data' => $runs->one($run)], 202);
    }

    public function cancel(WorkspaceContext $context, ControlImport $control, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $control->cancel($context, $run);

        return new JsonResponse(['data' => $runs->one($run)]);
    }

    public function undo(WorkspaceContext $context, ControlImport $control, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $removed = $control->undo($context, $run);

        return new JsonResponse(['data' => $runs->one($run), 'removed' => $removed]);
    }

    /** The run's log: a short-lived link that always downloads (rule 9). */
    public function log(WorkspaceContext $context, ImportRuns $runs, FileStorage $storage, string $slug, string $run): JsonResponse
    {
        ImportDrafts::requireImporter($context);
        $key = $runs->logKey($run) ?? throw new ResourceNotFound;

        return new JsonResponse(['data' => ['url' => $storage->presignDownload($key, "import-{$run}.csv", 300)]], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** spec 11.1 B: the token is checked with Asana and sealed for this run; it never comes back. */
    public function asanaConnect(Request $request, WorkspaceContext $context, AsanaConnection $asana, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $token = $request->validate(['token' => ['required', 'string', 'min:10', 'max:200', 'regex:/\A\s*[\x21-\x7E]+\s*\z/']])['token'];
        $request->request->remove('token'); // nothing further down the request sees it

        return new JsonResponse(['data' => $asana->connect($context, $run, (string) $token)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function asanaProjects(Request $request, WorkspaceContext $context, AsanaConnection $asana, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $workspace = (string) $request->validate(['workspace' => ['required', 'string', 'regex:/^\d{1,32}$/']])['workspace'];

        return new JsonResponse(['data' => $asana->projects($context, $run, $workspace)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function asanaChoose(Request $request, WorkspaceContext $context, AsanaConnection $asana, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $input = $request->validate([
            'workspace' => ['required', 'string', 'regex:/^\d{1,32}$/'],
            'projects' => ['required', 'array', 'min:1', 'max:'.ImportDrafts::MAX_FILES],
            'projects.*.gid' => ['required', 'string', 'regex:/^\d{1,32}$/'],
            'projects.*.name' => ['required', 'string', 'max:255'],
        ]);
        $asana->choose($context, $run, (string) $input['workspace'], array_values($input['projects']));

        return new JsonResponse(['data' => $runs->one($run)], 202);
    }

    /** ADR-0028: as Asana's, for monday.com. The token goes into a header: one line of visible ASCII, nothing else. */
    public function mondayConnect(Request $request, WorkspaceContext $context, MondayConnection $monday, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $token = $request->validate(['token' => ['required', 'string', 'min:10', 'max:2000', 'regex:/\A\s*[\x21-\x7E]+\s*\z/']])['token'];
        $request->request->remove('token');

        return new JsonResponse(['data' => $monday->connect($context, $run, (string) $token)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function mondayBoards(WorkspaceContext $context, MondayConnection $monday, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);

        return new JsonResponse(['data' => $monday->boards($context, $run)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function mondayChoose(Request $request, WorkspaceContext $context, MondayConnection $monday, ImportRuns $runs, string $slug, string $run): JsonResponse
    {
        $this->visible($context, $runs, $run);
        $input = $request->validate([
            'boards' => ['required', 'array', 'min:1', 'max:'.ImportDrafts::MAX_FILES],
            'boards.*.id' => ['required', 'string', 'regex:/^\d{1,32}$/'],
            'boards.*.name' => ['required', 'string', 'max:255'],
        ]);
        $monday->choose($context, $run, array_values($input['boards']));

        return new JsonResponse(['data' => $runs->one($run)], 202);
    }

    /** The wizard, inside the workspace shell; only owners and admins see it. */
    public function page(WorkspaceContext $context, WorkspaceSummary $summary, string $slug, ?string $run = null): Response
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new ResourceNotFound;
        }

        return Inertia::render('Import/Wizard', ['workspace' => $summary->handle($context) ?? abort(404), 'runId' => $run, 'asanaAvailable' => app(AsanaConnection::class)->available(), 'mondayAvailable' => app(MondayConnection::class)->available()]);
    }

    /** Visibility before validation: another workspace's import is 404, never 422. */
    private function visible(WorkspaceContext $context, ImportRuns $runs, string $run): void
    {
        ImportDrafts::requireImporter($context);
        $runs->one($run);
    }
}
