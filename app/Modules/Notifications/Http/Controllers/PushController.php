<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Notifications\Application\Actions\ManagePushDevices;
use App\Modules\Notifications\Application\Actions\SendPushes;
use App\Modules\Notifications\Application\Queries\PushLines;
use App\Modules\Notifications\Domain\PushEndpoint;
use App\Modules\Notifications\Http\Requests\PushSubscriptionRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M6.7 E5: my browsers' push subscriptions, and the lines a woken service worker shows (spec 23.7). */
final class PushController
{
    public function status(WorkspaceContext $context, ManagePushDevices $devices): JsonResponse
    {
        $key = (string) config('venttask.web_push.public_key', '');

        return new JsonResponse(['data' => [
            'available' => $key !== '',
            'public_key' => $key === '' ? null : $key,
            'devices' => $devices->count($context->sub),
        ]]);
    }

    public function subscribe(PushSubscriptionRequest $request, WorkspaceContext $context, ManagePushDevices $devices, AccountSettings $accounts): JsonResponse
    {
        $id = $devices->subscribe($context->sub, $request->endpoint(), (string) $request->validated('keys.p256dh'), (string) $request->validated('keys.auth'), $accounts->locale($context->sub));
        $mine = (array) $request->session()->get(ManagePushDevices::SESSION_KEY, []);
        $request->session()->put(ManagePushDevices::SESSION_KEY, array_values(array_unique([...$mine, $id])));

        return new JsonResponse(['data' => ['device_id' => $id]]);
    }

    public function unsubscribe(PushSubscriptionRequest $request, WorkspaceContext $context, ManagePushDevices $devices): Response
    {
        $devices->unsubscribe($context->sub, PushEndpoint::hash($request->endpoint()));

        return response()->noContent();
    }

    public function test(PushSubscriptionRequest $request, WorkspaceContext $context, ManagePushDevices $devices, SendPushes $pushes): JsonResponse
    {
        $id = $devices->requestTest($context->sub, PushEndpoint::hash($request->endpoint()));
        abort_if($id === null, 404);

        return new JsonResponse(['data' => ['sent' => $pushes->test($context->sub, $id)]], 202);
    }

    /** The service worker's fetch after a wake-up: X-Push-Device = SHA-256 (hex) of its endpoint. */
    public function lines(Request $request, WorkspaceContext $context, PushLines $lines): JsonResponse
    {
        $device = (string) $request->header('X-Push-Device', '');
        abort_unless(preg_match('/^[0-9a-f]{64}$/', $device) === 1, 404);
        $items = $lines->forDevice($context->sub, $device, now()->toDateTimeImmutable());
        abort_if($items === null, 404);

        return (new JsonResponse(['data' => $items]))->header('Cache-Control', 'no-store');
    }
}
