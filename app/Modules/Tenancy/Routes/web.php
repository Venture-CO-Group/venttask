<?php

declare(strict_types=1);

use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Http\Controllers\CreateWorkspaceController;
use App\Modules\Tenancy\Http\Controllers\HomeController;
use App\Modules\Tenancy\Http\Controllers\InvitationPageController;
use App\Modules\Tenancy\Http\Controllers\MembersController;
use App\Modules\Tenancy\Http\Controllers\MyWorkspacesController;
use App\Modules\Tenancy\Http\Controllers\PublicBoardSettingsController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceDeletionController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceHomeController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceIntegrationsController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceMembersController;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspaces;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspacesWhenSignedIn;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use Illuminate\Support\Facades\Route;

/*
 * spec 5.4: the invitee's side (not a member yet) — only what is addressed to them. M8.0: open to a
 * signed-out invitee as well (who invited them where; sign in with the invited address); signed in,
 * the personal scope as before. Every try from an address or account counts, whatever the token.
 */
Route::middleware(['web', 'throttle:30,1,invitee-page', ScopeToMyWorkspacesWhenSignedIn::class])->group(function (): void {
    Route::get('/invite/{token}', [InvitationPageController::class, 'byToken'])->where('token', '[A-Za-z0-9]{48}')->name('invitations.token');
    Route::get('/join/{token}', [InvitationPageController::class, 'joinPage'])->where('token', '[A-Za-z0-9]{32}')->name('invite-link.page');
    Route::get('/invite/{token}/sign-in', [InvitationPageController::class, 'signIn'])->where('token', '[A-Za-z0-9]{48}')->name('invitations.sign-in');
});

// M8.0: an unconfirmed address or another account — sign out here and sign in again, back to the link.
Route::middleware(['web', 'auth', 'throttle:10,1,sign-in-again'])->group(function (): void {
    Route::post('/invite/{token}/sign-in-again', [InvitationPageController::class, 'signInAgain'])->where('token', '[A-Za-z0-9]{48}')->name('invitations.sign-in-again');
    Route::post('/join/{token}/sign-in-again', [InvitationPageController::class, 'joinSignInAgain'])->where('token', '[A-Za-z0-9]{32}')->name('invite-link.sign-in-again');
});

Route::middleware(['web', 'auth'])->group(function (): void {
    // Personal, cross-workspace context.
    Route::middleware(ScopeToMyWorkspaces::class)->group(function (): void {
        Route::get('/app', HomeController::class)->name('home');
        Route::get('/me/workspaces', MyWorkspacesController::class)->name('me.workspaces');
        // spec 12 step 1; someone with a pending invitation sees it first ("I was invited" is the default).
        Route::get('/workspaces/new', [InvitationPageController::class, 'createPage'])->name('workspaces.create');
        Route::get('/invitations/{invitation}', [InvitationPageController::class, 'byId'])->where('invitation', '[0-9A-HJKMNP-TV-Z]{26}')->name('invitations.page');
        // M6.12: the owner's deleted workspaces — reachable without them (export and restore for 30 days).
        Route::get('/me/deleted-workspaces', [WorkspaceDeletionController::class, 'deletedPage'])->name('deleted-workspaces.page');
        Route::get('/api/v1/me/deleted-workspaces', [WorkspaceDeletionController::class, 'deleted'])->middleware('throttle:120,1,api')->name('deleted-workspaces.index');
        Route::post('/api/v1/me/deleted-workspaces/{workspace}/restore', [WorkspaceDeletionController::class, 'restore'])
            ->where('workspace', '[0-9A-HJKMNP-TV-Z]{26}')->middleware(['idempotent', 'throttle:10,1,workspace-restore'])->name('deleted-workspaces.restore');
        Route::middleware('throttle:30,1,invitations')->group(function (): void {
            Route::post('/api/v1/me/invitations/{invitation}/accept', [InvitationPageController::class, 'accept'])->where('invitation', '[0-9A-HJKMNP-TV-Z]{26}')->name('invitations.accept');
            Route::post('/api/v1/me/invitations/{invitation}/decline', [InvitationPageController::class, 'decline'])->where('invitation', '[0-9A-HJKMNP-TV-Z]{26}')->name('invitations.decline');
            Route::post('/api/v1/join/{token}', [InvitationPageController::class, 'join'])->where('token', '[A-Za-z0-9]{32}')->name('invite-link.join');
        });
    });

    Route::post('/workspaces', CreateWorkspaceController::class)
        ->middleware(['throttle:10,1,create-workspace', 'idempotent'])
        ->name('workspaces.store');

    // Workspace-scoped context. Every route here is walked by the 404 test (TenantIsolationTest).
    Route::prefix('/w/{slug}')
        ->where(['slug' => '[a-z0-9-]{1,64}'])
        ->middleware(ScopeToWorkspace::class)
        ->group(function (): void {
            Route::get('/', WorkspaceHomeController::class)->name('workspace.home');
            Route::get('/welcome', [WorkspaceHomeController::class, 'welcome'])->name('workspace.welcome');
            Route::get('/settings/members', [InvitationPageController::class, 'members'])->name('members.page');
            // M6.8 G1 / M6.9: the workspace's own integrations (/settings/integrations is my personal tab).
            Route::get('/settings/workspace-integrations', [WorkspaceIntegrationsController::class, 'page'])->name('workspace-integrations.page');
            // M6.12 (Figma 116:8766): Settings · General with the owner's Danger zone.
            Route::get('/settings/general', [WorkspaceDeletionController::class, 'page'])->name('workspace-general.page');
        });

    Route::prefix('/api/v1/w/{slug}')
        ->where(['slug' => '[a-z0-9-]{1,64}'])
        ->middleware(['throttle:120,1,api', ScopeToWorkspace::class])
        ->group(function (): void {
            Route::get('/workspace-integrations', [WorkspaceIntegrationsController::class, 'show'])->name('workspace-integrations.show');
            // M7.9 (ADR-0023): "Allow public board links" — members read it, owners and admins change it.
            Route::get('/public-board-settings', [PublicBoardSettingsController::class, 'show'])->name('public-board-settings.show');
            Route::patch('/public-board-settings', [PublicBoardSettingsController::class, 'update'])->name('public-board-settings.update');
            // M6.12 (spec 5.1): the owner deletes the workspace (typed name; 30-day export / restore window).
            Route::post('/deletion', [WorkspaceDeletionController::class, 'destroy'])->middleware(['idempotent', 'throttle:10,1,workspace-delete'])->name('workspace.delete');
            Route::post('/workspace-integrations/google_drive/check', [WorkspaceIntegrationsController::class, 'check'])->middleware('throttle:12,1,google-check')->name('workspace-integrations.google-check');
            Route::patch('/workspace-integrations/{kind}', [WorkspaceIntegrationsController::class, 'update'])
                ->whereIn('kind', WorkspaceIntegrations::KINDS)->name('workspace-integrations.update');
        });

    Route::get('/api/v1/w/{slug}/members', WorkspaceMembersController::class)
        ->where(['slug' => '[a-z0-9-]{1,64}'])
        ->middleware(['throttle:600,1,api', ScopeToWorkspace::class])
        ->middleware('api.token')->name('workspace.members');

    // Settings · Members (spec 5.3–5.4), walked by the 404 test like every workspace route.
    Route::prefix('/api/v1/w/{slug}')
        ->where(['slug' => '[a-z0-9-]{1,64}', 'invitation' => '[0-9A-HJKMNP-TV-Z]{26}', 'sub' => '[A-Za-z0-9:._@|-]{1,255}'])
        ->middleware(['throttle:120,1,members', ScopeToWorkspace::class])
        ->group(function (): void {
            Route::get('/members/overview', [MembersController::class, 'index'])->name('members.index');
            Route::post('/invitations', [MembersController::class, 'invite'])->middleware('idempotent')->name('invitations.store');
            Route::post('/invitations/{invitation}/resend', [MembersController::class, 'resend'])->name('invitations.resend');
            Route::delete('/invitations/{invitation}', [MembersController::class, 'revoke'])->name('invitations.revoke');
            Route::post('/invite-link', [MembersController::class, 'renewLink'])->middleware('idempotent:secret')->name('invite-link.renew');
            Route::delete('/invite-link', [MembersController::class, 'revokeLink'])->name('invite-link.revoke');
            Route::post('/members/me/leave', [MembersController::class, 'leave'])->name('members.leave');
            Route::post('/ownership', [MembersController::class, 'transfer'])->name('members.transfer');
            Route::get('/members/{sub}/workload', [MembersController::class, 'workload'])->name('members.workload');
            Route::patch('/members/{sub}', [MembersController::class, 'role'])->name('members.role');
            Route::delete('/members/{sub}', [MembersController::class, 'remove'])->name('members.remove');
        });
});
