<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A billing action this workspace cannot take right now ({ message, errors, code }). */
final class BillingRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    /** VENTPAY_LIVE is off (or ventPay is not configured): nothing to pay yet. */
    public static function notConnected(): self
    {
        return new self(409, 'billing_not_connected', 'Billing is not connected yet.');
    }

    public static function unreachable(): self
    {
        return new self(503, 'billing_unreachable', 'The billing service did not answer. Try again in a minute.');
    }

    public static function planUnavailable(): self
    {
        return new self(422, 'plan_unavailable', 'This plan cannot be chosen right now.');
    }

    public static function subscriptionExists(): self
    {
        return new self(409, 'subscription_exists', 'This workspace already has a subscription.');
    }

    public static function noAccount(): self
    {
        return new self(409, 'no_billing_account', 'This workspace has no billing account yet.');
    }

    public static function refused(): self
    {
        return new self(422, 'billing_refused', 'The billing service refused the change.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
