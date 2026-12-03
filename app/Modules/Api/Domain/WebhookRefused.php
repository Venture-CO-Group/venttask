<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A webhook action this workspace may not take right now. */
final class WebhookRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    /** Rule 10: over the plan nothing is deleted — existing endpoints stay as they are, read-only. */
    public static function notInPlan(): self
    {
        return new self(402, 'webhooks_not_in_plan', 'Webhooks are not part of this workspace\'s plan.');
    }

    public static function tooMany(int $max): self
    {
        return new self(422, 'webhook_limit', "A workspace has at most {$max} webhook endpoints.");
    }

    /** The payload of a delivery is kept for 7 days; after that it cannot be sent again. */
    public static function payloadGone(): self
    {
        return new self(422, 'webhook_payload_expired', 'This delivery is older than 7 days and cannot be sent again.');
    }

    /** A body built with the rights of the endpoint's previous owner is never sent again (security review B1). */
    public static function ownerChanged(): self
    {
        return new self(422, 'webhook_owner_changed', 'This delivery was prepared for the endpoint\'s previous owner and cannot be sent again.');
    }

    /** A delivery that is already on its way (queued, or retrying on its schedule) is not resent. */
    public static function notResendable(): self
    {
        return new self(422, 'webhook_delivery_pending', 'This delivery is still being delivered.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
