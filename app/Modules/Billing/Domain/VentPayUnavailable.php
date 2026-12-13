<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

use RuntimeException;

/**
 * ventPay could not be asked: not configured (no credentials, no https), no token, the network, or a
 * 5xx. Never a decision about anyone's plan — the last known entitlements stay (ADR-0013).
 */
final class VentPayUnavailable extends RuntimeException {}
