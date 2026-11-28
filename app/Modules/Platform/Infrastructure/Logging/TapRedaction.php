<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Logging;

use Illuminate\Log\Logger;

/** config/logging.php `tap` for every channel: see RedactQueryBindings. */
final class TapRedaction
{
    public function __invoke(Logger $logger): void
    {
        (new RedactQueryBindings)->tap($logger);
    }
}
