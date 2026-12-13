<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Actions;

use App\Modules\Billing\Application\Queries\BillingMirror;
use App\Modules\Billing\Domain\BillingRefused;
use App\Modules\Billing\Domain\Contracts\VentPayClient;
use App\Modules\Billing\Domain\CustomerRef;
use App\Modules\Billing\Domain\VentPayRefused;
use App\Modules\Billing\Domain\VentPayUnavailable;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\Seats;
use App\Modules\Tenancy\Application\Queries\WorkspaceSummary;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\Log;

/**
 * Settings · Billing (spec 16): the workspace owner starts a subscription on ventPay's hosted checkout,
 * or opens ventPay's card page. Owners only — 404 for everyone else. No price and no card data here:
 * the plan is a ventPay plan version from config, the money and the card are ventPay's.
 */
final class ManageSubscription
{
    /** Subscription states that already hold the workspace (a new checkout would be refused). */
    private const HELD = ['trialing', 'active', 'past_due', 'unpaid', 'paused'];

    public function __construct(
        private readonly VentPayClient $client,
        private readonly BillingMirror $mirror,
        private readonly WriteBillingMirror $writer,
        private readonly WorkspaceSummary $summary,
        private readonly Seats $seats,
        private readonly AuditLog $audit,
    ) {}

    public static function canManage(WorkspaceContext $context): bool
    {
        return $context->role === 'owner';
    }

    public function authorize(WorkspaceContext $context): void
    {
        if (! self::canManage($context)) {
            throw new ResourceNotFound;
        }
    }

    public static function connected(): bool
    {
        return config('venttask.drivers.billing') === 'ventpay';
    }

    /**
     * @return array{url: string}
     */
    public function checkout(WorkspaceContext $context, string $plan, string $currency, ?string $email, string $idempotencyKey): array
    {
        $this->authorize($context);
        if (! self::connected()) {
            throw BillingRefused::notConnected();
        }
        $version = (string) (config('venttask.ventpay.plans', [])[$plan] ?? '');
        if ($version === '' || ! in_array($currency, (array) config('venttask.ventpay.currencies', []), true)) {
            throw BillingRefused::planUnavailable();
        }
        $workspaceId = (string) $context->workspaceId;
        $mirror = $this->mirror->find($workspaceId);
        if (in_array($mirror['subscription_state'] ?? null, self::HELD, true) || ($mirror !== null && BillingMirror::usable($mirror))) {
            throw BillingRefused::subscriptionExists();
        }
        $workspace = $this->summary->handle($context) ?? throw new ResourceNotFound;
        $back = url('/w/'.$workspace['slug'].'/settings/billing');
        $interval = (string) config('venttask.ventpay.interval', '');
        // ventPay 1.33.0: a per-seat plan starts at the workspace's billable seats (not at one), so the first invoice is right —
        // counted with the TARGET plan's guest allowance (the workspace is not on it yet, its entitlements are the old plan's).
        $quantity = in_array($plan, SyncSeatQuantity::perSeatPlans(), true) ? max(1, $this->seats->of($context, self::guestAllowance($plan))['used']) : null;
        $body = array_filter([
            'customer_ref' => CustomerRef::forWorkspace($workspaceId),
            'plan_version_id' => $version,
            'currency' => $currency,
            'interval' => $interval === '' ? null : $interval,
            'quantity' => $quantity,
            'success_url' => $back.'?checkout=done',
            'cancel_url' => $back.'?checkout=cancelled',
            'customer' => array_filter(['name' => mb_substr($workspace['name'], 0, 255), 'email' => $email], fn ($v) => $v !== null && $v !== ''),
        ], fn ($v) => $v !== null);

        try {
            $session = $this->client->checkout($body, self::key('checkout', $workspaceId, $idempotencyKey));
        } catch (VentPayRefused $e) {
            Log::warning('billing.checkout_refused', ['event' => 'billing.checkout_refused', 'workspace_id' => $workspaceId, 'status' => $e->status, 'problem' => $e->problem]);

            throw match ($e->problem) {
                'subscription-already-held' => BillingRefused::subscriptionExists(),
                'plan-price-not-found', 'plan-not-allowed' => BillingRefused::planUnavailable(),
                default => BillingRefused::refused(),
            };
        } catch (VentPayUnavailable) {
            throw BillingRefused::unreachable();
        }
        if ($session['url'] === null) {
            throw BillingRefused::unreachable();
        }
        // The read-back after the hosted page decides the plan; this only remembers which subscription to ask about.
        $this->writer->write($workspaceId, ['subscription_id' => $session['subscription_id'], 'plan_version_id' => $version, 'subscription_state' => mb_substr($session['subscription_state'], 0, 32), 'checked_at' => null],
            also: fn () => $this->audit->record('billing.checkout_started', $workspaceId, 'workspace', $workspaceId, null, ['plan' => $plan, 'currency' => $currency], $context->sub));

        return ['url' => $session['url']];
    }

    /** @return array{url: string} */
    public function portal(WorkspaceContext $context, string $idempotencyKey): array
    {
        $this->authorize($context);
        if (! self::connected()) {
            throw BillingRefused::notConnected();
        }
        $workspace = $this->summary->handle($context) ?? throw new ResourceNotFound;
        $workspaceId = (string) $context->workspaceId;

        try {
            $url = $this->client->portal(CustomerRef::forWorkspace($workspaceId), url('/w/'.$workspace['slug'].'/settings/billing'), self::key('portal', $workspaceId, $idempotencyKey));
        } catch (VentPayRefused $e) {
            throw $e->status === 404 ? BillingRefused::noAccount() : BillingRefused::refused();
        } catch (VentPayUnavailable) {
            throw BillingRefused::unreachable();
        }
        $this->audit->record('billing.portal_opened', $workspaceId, 'workspace', $workspaceId, null, null, $context->sub);

        return ['url' => $url];
    }

    /** The free guests of the plan being bought (config, spec 16); null: not configured, the current entitlements count. */
    private static function guestAllowance(string $plan): ?int
    {
        $allowance = config('venttask.ventpay.seats.guests.'.$plan);

        return is_int($allowance) ? $allowance : null;
    }

    /** ventPay's key: the client's own key, bound to the workspace and the action (never reused across them). */
    private static function key(string $action, string $workspaceId, string $clientKey): string
    {
        return 'venttask-'.$action.'-'.hash('sha256', $workspaceId.'|'.$clientKey);
    }
}
