<?php

declare(strict_types=1);

namespace App\Modules\Files\Http\Controllers;

use App\Modules\Files\Application\Actions\CloudDriveConnections;
use App\Modules\Files\Application\Queries\TaskDriveLinks;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * M6.8 G1: my Google account for the Drive picker (Figma 136:17085 dev note 3, 146:24601 dev note 1).
 * Always the signed-in person's own. The picker answer carries a short-lived access token: never cached.
 */
final class CloudDriveController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function show(string $slug, WorkspaceContext $context, CloudDriveConnections $connections, TaskDriveLinks $links): JsonResponse
    {
        return new JsonResponse(['data' => [...$connections->status($context->sub), ...$links->meta($context)]], 200, self::NO_STORE);
    }

    public function picker(string $slug, WorkspaceContext $context, CloudDriveConnections $connections): JsonResponse
    {
        return new JsonResponse(['data' => $connections->picker($context)], 200, self::NO_STORE);
    }

    public function disconnect(string $slug, WorkspaceContext $context, CloudDriveConnections $connections, TaskDriveLinks $links): JsonResponse
    {
        $undo = $connections->disconnect($context);

        return new JsonResponse([
            'data' => [...$connections->status($context->sub), ...$links->meta($context)],
            'undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM),
        ], 200, self::NO_STORE);
    }

    /** Off to Google (a top-level navigation): the page to come back to stays inside this workspace. */
    public function connect(Request $request, string $slug, WorkspaceContext $context, CloudDriveConnections $connections): RedirectResponse
    {
        $return = $request->query('return');
        try {
            return redirect()->away($connections->begin($context, $slug, is_string($return) ? $return : null));
        } catch (CloudDriveRefused $refused) {
            return redirect()->to(self::with(CloudDriveConnections::safeReturn($slug, is_string($return) ? $return : null), 'drive_error', $refused->errorCode()));
        }
    }

    /** Google's redirect (the one registered URI). Back to the page it started from, with the outcome. */
    public function callback(Request $request, CloudDriveConnections $connections): RedirectResponse
    {
        $state = $request->query('state');
        $code = $request->query('code');
        $error = $request->query('error');
        try {
            $done = $connections->finish((string) $request->user()?->getAuthIdentifier(), is_string($state) ? $state : '', is_string($code) ? $code : null, is_string($error) ? $error : null);
        } catch (CloudDriveRefused $refused) {
            return redirect()->to(self::with('/app', 'drive_error', $refused->errorCode()))->withHeaders(['Referrer-Policy' => 'no-referrer']);
        }

        $back = $done['error'] !== null ? self::with($done['return_to'], 'drive_error', $done['error']) : self::with($done['return_to'], 'drive', $done['outcome']);

        return redirect()->to($back)->withHeaders(['Referrer-Policy' => 'no-referrer']);
    }

    private static function with(string $path, string $key, string $value): string
    {
        return $path.(str_contains($path, '?') ? '&' : '?').$key.'='.rawurlencode($value);
    }
}
