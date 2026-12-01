<?php

declare(strict_types=1);

namespace App\Modules\Export\Http\Controllers;

use App\Modules\Export\Application\Actions\ExportFiles;
use App\Modules\Export\Application\Actions\ProjectExports;
use App\Modules\Export\Application\Actions\WorkspaceExports;
use App\Modules\Export\Application\Queries\ProjectExport;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class ExportController
{
    /** spec 11.6: one project as CSV or JSON — whoever sees the project; always a download (rule 9). */
    public function project(Request $request, WorkspaceContext $context, ProjectExport $export, AuditLog $audit, string $slug, string $project): Response
    {
        // M6.10 (Figma 156:26226): the dialog's options; without them, as before (JSON with comments).
        $flag = fn (string $key, bool $default): bool => $request->has($key) ? $request->boolean($key) : $default;
        $comments = $flag('comments', $request->query('format') === 'json');
        $data = $export->read($context, $project, $comments, $flag('completed', true), $flag('subtasks', true));
        $format = $request->query('format') === 'json' ? 'json' : 'csv';
        $audit->record('export.project', $context->workspaceId, 'project', $project, null, ['format' => $format, 'tasks' => count($data['tasks'])], $context->sub);
        $name = ExportFiles::filename($data['project']['name'], $format);

        return new Response($format === 'json' ? ExportFiles::json($data) : ExportFiles::csv($data, $comments && $request->has('comments')), 200, [
            'Content-Type' => $format === 'json' ? 'application/json; charset=UTF-8' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.addcslashes(preg_replace('/[^\x20-\x7e]/', '_', $name) ?? 'project', '"\\').'"; filename*=UTF-8\'\''.rawurlencode($name),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * M6.10 extra 4 — "Export…": a small project downloads now (the client follows the GET link);
     * a large one is queued and comes back as an Inbox line with a signed 24 h link.
     */
    public function requestProject(Request $request, WorkspaceContext $context, ProjectAccess $access, ProjectExports $exports, string $slug, string $project): JsonResponse
    {
        if ($access->roleFor($context, $project) === null) {
            throw new ResourceNotFound; // before any validation
        }
        $input = $request->validate([
            'format' => ['required', Rule::in(ProjectExports::FORMATS)],
            'completed' => ['sometimes', 'boolean'],
            'subtasks' => ['sometimes', 'boolean'],
            'comments' => ['sometimes', 'boolean'],
        ]);
        $result = $exports->request($context, $project, (string) $input['format'], [
            'completed' => (bool) ($input['completed'] ?? true), 'subtasks' => (bool) ($input['subtasks'] ?? true), 'comments' => (bool) ($input['comments'] ?? false),
        ]);

        return new JsonResponse(['data' => $result], $result['mode'] === 'queued' ? 202 : 200);
    }

    /** The Inbox line's signed link: only valid, unexpired, the requester's own — else 404 (rule 1, 9). */
    public function file(Request $request, WorkspaceContext $context, ProjectExports $exports, string $slug, string $export): RedirectResponse
    {
        if (! $request->hasValidSignature(false)) {
            throw new ResourceNotFound;
        }

        return new RedirectResponse($exports->download($context, $export), 302, ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }

    public function index(WorkspaceContext $context, ConnectionInterface $db): JsonResponse
    {
        WorkspaceExports::requireExporter($context);
        // Each requester's own archives (they hold what that person sees); project exports live in the Inbox.
        $rows = $db->table('export_runs')->where('created_by', $context->sub)->whereNull('project_id')->orderByDesc('created_at')->limit(20)->get()->map(fn (object $r): array => [
            'id' => (string) $r->id, 'status' => (string) $r->status, 'bytes' => $r->bytes === null ? null : (int) $r->bytes,
            'counts' => json_decode((string) ($r->counts ?? 'null'), true), 'created_at' => (string) $r->created_at, 'expires_at' => $r->expires_at,
        ])->all();

        return new JsonResponse(['data' => $rows], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function request(WorkspaceContext $context, WorkspaceExports $exports): JsonResponse
    {
        return new JsonResponse(['data' => ['id' => $exports->request($context)]], 202);
    }

    public function download(WorkspaceContext $context, WorkspaceExports $exports, string $slug, string $export): JsonResponse
    {
        return new JsonResponse(['data' => ['url' => $exports->download($context, $export)]], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * M6.10 extra 4: the printable project — what the person sees, with the dialog's options, as a
     * page the browser prints or saves as PDF (no PDF library: owner approval needed for one).
     */
    public function printable(Request $request, WorkspaceContext $context, ProjectExport $export, WorkspaceSummary $summary, AuditLog $audit, string $slug, string $project): InertiaResponse
    {
        $flag = fn (string $key, bool $default): bool => $request->has($key) ? $request->boolean($key) : $default;
        $data = $export->read($context, $project, $flag('comments', false), $flag('completed', true), $flag('subtasks', true));
        $audit->record('export.project', $context->workspaceId, 'project', $project, null, ['format' => 'print', 'tasks' => count($data['tasks'])], $context->sub);

        return Inertia::render('Project/Print', [
            'workspace' => $summary->handle($context) ?? abort(404),
            'project' => $data['project'],
            'tasks' => array_map(fn (array $t): array => [
                'id' => $t['id'], 'title' => $t['title'], 'section' => $t['section'], 'parent_id' => $t['parent_id'],
                'assignee' => $t['assignee']['name'] ?? null, 'due' => $t['due_on'] ?? ($t['due_at'] !== null ? substr((string) $t['due_at'], 0, 10) : null),
                'done' => $t['completed_at'] !== null, 'comments' => array_map(fn (array $c): array => ['author' => $c['author'], 'text' => $c['text']], $t['comments']),
            ], $data['tasks']),
        ]);
    }

    /** Settings · Import & export (Figma 118:9968): owners and admins. */
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): InertiaResponse
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/ImportExport', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }
}
