<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * 422 `webhook_url_rejected` — the endpoint URL breaks the egress rule (ADR-0021). The `url` error is
 * a translation key (webhooks.errors.url_{reason}); the reason is one of REASONS.
 */
final class WebhookUrlRejected extends ValidationException implements HasErrorCode
{
    public const REASONS = ['invalid', 'https', 'port', 'ip_literal', 'private', 'unresolvable'];

    public string $reason = 'invalid';

    public static function because(string $reason): self
    {
        $reason = in_array($reason, self::REASONS, true) ? $reason : 'invalid';
        $validator = validator([], []);
        assert($validator instanceof Validator);
        $validator->errors()->add('url', "webhooks.errors.url_{$reason}");
        $e = new self($validator);
        $e->reason = $reason;

        return $e;
    }

    public function errorCode(): string
    {
        return 'webhook_url_rejected';
    }
}
