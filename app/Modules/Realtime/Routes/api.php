<?php

declare(strict_types=1);

use App\Modules\Realtime\Http\Controllers\CrdtController;
use Illuminate\Support\Facades\Route;

/*
 * M7.10 (ADR-0024): the CRDT log of a subject. One literal path per subject that is switched on
 * (venttask.crdt.subjects), its id named like everywhere else ({task}, {doc}) so the 404 walkers
 * walk it with real ids. Workspace-scoped (TenantIsolationTest); the feature flag is checked per
 * request (off: 404). No Idempotency-Key: an update is idempotent on its client_update_id, a
 * snapshot on (epoch, upto_seq), a checkpoint on (epoch, seq), a reset on its epoch.
 */
$params = ['task_description' => 'task', 'doc' => 'doc'];

Route::prefix('/api/v1/w/{slug}/crdt')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'doc' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:1200,1,crdt', 'workspace.scoped'])
    ->group(function () use ($params): void {
        foreach ((array) config('venttask.crdt.subjects', []) as $subject) {
            $param = $params[$subject] ?? null;
            if ($param === null) {
                continue;
            }
            $path = "/{$subject}/{{$param}}";
            $defaults = fn ($route) => $route->defaults('subject', $subject)->defaults('subject_param', $param);
            $defaults(Route::get($path, [CrdtController::class, 'state'])->name("crdt.{$subject}.state"));
            $defaults(Route::get("{$path}/updates", [CrdtController::class, 'pull'])->name("crdt.{$subject}.pull"));
            $defaults(Route::post("{$path}/updates", [CrdtController::class, 'append'])->name("crdt.{$subject}.append"));
            $defaults(Route::post("{$path}/snapshots", [CrdtController::class, 'snapshot'])->name("crdt.{$subject}.snapshot"));
            $defaults(Route::post("{$path}/checkpoint", [CrdtController::class, 'checkpoint'])->name("crdt.{$subject}.checkpoint"));
            // A client that cannot load the shared state asks for a new epoch from the canonical text.
            $defaults(Route::post("{$path}/reset", [CrdtController::class, 'restart'])->name("crdt.{$subject}.reset"));
        }
    });
