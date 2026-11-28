<?php

declare(strict_types=1);

namespace App\Modules\Export\Http\Controllers;

use App\Modules\Export\Application\Actions\ExportFiles;
use App\Modules\Export\Application\Actions\WorkspaceExports;
use App\Modules\Export\Application\Queries\ProjectExport;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class ExportController
{
    /** spec 11.6: one project as CSV or JSON — whoever sees the project; always a download (rule 9). */
    public function project(Request $request, WorkspaceContext $context, ProjectExport $export, AuditLog $audit, string $slug, string $project): Response
    {
        $data = $export->read($context, $project, withComments: $request->query('format') === 'json');
        $format = $request->query('format') === 'json' ? 'json' : 'csv';
        $audit->record('export.project', $context->workspaceId, 'project', $project, null, ['format' => $format, 'tasks' => count($data['tasks'])], $context->sub);
        $name = ExportFiles::filename($data['project']['name'], $format);

        return new Response($format === 'json' ? ExportFiles::json($data) : ExportFiles::csv($data), 200, [
            'Content-Type' => $format === 'json' ? 'application/json; charset=UTF-8' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.addcslashes(preg_replace('/[^\x20-\x7e]/', '_', $name) ?? 'project', '"\\').'"; filename*=UTF-8\'\''.rawurlencode($name),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index(WorkspaceContext $context, ConnectionInterface $db): JsonResponse
    {
        WorkspaceExports::requireExporter($context);
        // Each requester's own archives (they hold what that person sees).
        $rows = $db->table('export_runs')->where('created_by', $context->sub)->orderByDesc('created_at')->limit(20)->get()->map(fn (object $r): array => [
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

    /** Settings · Import & export (Figma 118:9968): owners and admins. */
    public function page(WorkspaceContext $context, WorkspaceSummary $summary): InertiaResponse
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new ResourceNotFound;
        }

        return Inertia::render('Settings/ImportExport', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }
}
