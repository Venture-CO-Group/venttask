<?php

declare(strict_types=1);

use App\Modules\Collaboration\Http\Controllers\CommentController;
use App\Modules\Collaboration\Http\Controllers\DocController;
use App\Modules\Collaboration\Http\Controllers\PinController;
use App\Modules\Collaboration\Http\Controllers\PostController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'comment' => '[0-9A-HJKMNP-TV-Z]{26}',
        'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'post' => '[0-9A-HJKMNP-TV-Z]{26}', 'reply' => '[0-9A-HJKMNP-TV-Z]{26}', 'doc' => '[0-9A-HJKMNP-TV-Z]{26}', 'version' => '[0-9A-HJKMNP-TV-Z]{26}', 'file' => '[0-9A-HJKMNP-TV-Z]{26}', 'pin' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/tasks/{task}/timeline', [CommentController::class, 'timeline'])->middleware('api.token')->name('tasks.timeline');
        Route::post('/tasks/{task}/comments', [CommentController::class, 'store'])->middleware('idempotent')->middleware('api.token')->name('comments.store');
        Route::patch('/comments/{comment}', [CommentController::class, 'update'])->middleware('api.token')->name('comments.update');
        Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->middleware('api.token')->name('comments.destroy');
        Route::put('/comments/{comment}/pin', [CommentController::class, 'pin'])->name('comments.pin');
        Route::delete('/comments/{comment}/pin', [CommentController::class, 'unpin'])->name('comments.unpin');
        Route::put('/comments/{comment}/reactions', [CommentController::class, 'react'])->name('comments.react');
        Route::delete('/comments/{comment}/reactions', [CommentController::class, 'react'])->name('comments.unreact');

        // M6.6 E1: project messages — posts, replies (one level), reactions, pins.
        Route::get('/projects/{project}/posts', [PostController::class, 'index'])->name('posts.index');
        Route::post('/projects/{project}/posts', [PostController::class, 'store'])->middleware('idempotent')->name('posts.store');
        Route::patch('/posts/{post}', [PostController::class, 'update'])->name('posts.update');
        Route::delete('/posts/{post}', [PostController::class, 'destroy'])->name('posts.destroy');
        Route::put('/posts/{post}/pin', [PostController::class, 'pin'])->name('posts.pin');
        Route::delete('/posts/{post}/pin', [PostController::class, 'pin'])->name('posts.unpin');
        Route::put('/posts/{post}/reactions', [PostController::class, 'react'])->name('posts.react');
        Route::delete('/posts/{post}/reactions', [PostController::class, 'react'])->name('posts.unreact');
        Route::post('/posts/{post}/replies', [PostController::class, 'reply'])->middleware('idempotent')->name('posts.reply');
        Route::patch('/replies/{reply}', [PostController::class, 'updateReply'])->name('replies.update');
        Route::delete('/replies/{reply}', [PostController::class, 'destroyReply'])->name('replies.destroy');

        // M6.6 E2: project docs (wiki) — the tree, pages, versions.
        Route::get('/projects/{project}/docs', [DocController::class, 'index'])->name('docs.index');
        Route::post('/projects/{project}/docs', [DocController::class, 'store'])->middleware('idempotent')->name('docs.store');
        // M6.13 (H57 7): the doc trash (30 days) and restoring a page from it.
        Route::get('/projects/{project}/docs/trash', [DocController::class, 'trash'])->name('docs.trash');
        Route::post('/docs/{doc}/restore', [DocController::class, 'untrash'])->name('docs.untrash');
        Route::get('/docs/{doc}', [DocController::class, 'show'])->name('docs.show');
        Route::patch('/docs/{doc}', [DocController::class, 'update'])->name('docs.update');
        Route::post('/docs/{doc}/duplicate', [DocController::class, 'duplicate'])->middleware('idempotent')->name('docs.duplicate');
        Route::post('/docs/{doc}/move', [DocController::class, 'move'])->name('docs.move');
        Route::delete('/docs/{doc}', [DocController::class, 'destroy'])->name('docs.destroy');
        Route::get('/docs/{doc}/versions', [DocController::class, 'versions'])->name('docs.versions');
        Route::get('/docs/{doc}/versions/{version}', [DocController::class, 'version'])->name('docs.version');
        Route::post('/docs/{doc}/versions/{version}/restore', [DocController::class, 'restore'])->name('docs.restore');

        // M6.6 E4: proofing — pins on a clean image, their threads, resolve, subtask.
        Route::get('/files/{file}/pins', [PinController::class, 'index'])->name('pins.index');
        Route::post('/files/{file}/pins', [PinController::class, 'store'])->middleware('idempotent')->name('pins.store');
        Route::post('/pins/{pin}/comments', [PinController::class, 'reply'])->middleware('idempotent')->name('pins.reply');
        Route::put('/pins/{pin}/resolve', [PinController::class, 'resolve'])->name('pins.resolve');
        Route::delete('/pins/{pin}/resolve', [PinController::class, 'resolve'])->name('pins.reopen');
        // H66 (1): a pin's kind (note / changes needed / question).
        Route::put('/pins/{pin}/kind', [PinController::class, 'kind'])->name('pins.kind');
        Route::post('/pins/{pin}/subtask', [PinController::class, 'subtask'])->name('pins.subtask');
        Route::delete('/pins/{pin}', [PinController::class, 'destroy'])->name('pins.destroy');
    });
