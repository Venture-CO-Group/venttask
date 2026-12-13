<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

/** What one seat sync came to (ventPay PATCH /v1/subscriptions/{id}); silence is not an outcome, it is thrown. */
enum SeatSyncOutcome: string
{
    /** ventPay took the new quantity. */
    case Applied = 'applied';

    /** ventPay already has this number (our mirror said so, or it answered 422 quantity-unchanged). */
    case InSync = 'in_sync';

    /** Nothing to do here: no live driver, no running subscription, or a plan that is not priced per seat. */
    case Skipped = 'skipped';

    /** ventPay will not take it (422 quantity-not-applicable / quantity-above-price-tiers, 4xx): retrying changes nothing. */
    case Refused = 'refused';

    /** 409: the subscription is closed, paused, or its period has not moved on — look again later. */
    case Deferred = 'deferred';
}
