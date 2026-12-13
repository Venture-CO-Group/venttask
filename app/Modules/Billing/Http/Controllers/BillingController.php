<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Application\Actions\ManageSubscription;
use App\Modules\Billing\Application\Queries\BillingOverview;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings · Billing (spec 16, M5.1). Thin: the rules are in ManageSubscription (owners only — 404 for
 * everyone else). The hosted pages' addresses are capabilities: never cached.
 */
final class BillingController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function page(WorkspaceContext $context, WorkspaceSummary $summary, ManageSubscription $manage): Response
    {
        $manage->authorize($context);

        return Inertia::render('Settings/Billing', ['workspace' => $summary->handle($context) ?? abort(404)]);
    }

    public function show(WorkspaceContext $context, ManageSubscription $manage, BillingOverview $overview): JsonResponse
    {
        $manage->authorize($context);

        return new JsonResponse(['data' => $overview->for($context)], 200, self::NO_STORE);
    }

    public function checkout(Request $request, WorkspaceContext $context, ManageSubscription $manage): JsonResponse
    {
        $manage->authorize($context);
        $key = $this->key($request);
        $input = $request->validate([
            'plan' => ['required', 'string', Rule::in(array_keys((array) config('venttask.ventpay.plans', [])))],
            'currency' => ['required', 'string', Rule::in((array) config('venttask.ventpay.currencies', []))],
        ]);
        $email = $request->user()?->getAttribute('email');

        return new JsonResponse(['data' => $manage->checkout($context, (string) $input['plan'], (string) $input['currency'], is_string($email) ? $email : null, $key)], 201, self::NO_STORE);
    }

    public function portal(Request $request, WorkspaceContext $context, ManageSubscription $manage): JsonResponse
    {
        $manage->authorize($context);

        return new JsonResponse(['data' => $manage->portal($context, $this->key($request))], 201, self::NO_STORE);
    }

    /** These two reach ventPay with a key of their own: the client's key is required. */
    private function key(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key');
        if ($key === '') {
            abort(new JsonResponse(['message' => 'An Idempotency-Key header is required.', 'errors' => (object) [], 'code' => 'idempotency_key_required'], 400));
        }

        return $key;
    }
}
