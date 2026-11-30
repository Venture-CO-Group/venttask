<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** M6.6 E4: why a pin cannot go on this file or at this point (422). */
final class PinRefused extends HttpException implements HasErrorCode
{
    private function __construct(string $message, private readonly string $failure)
    {
        parent::__construct(422, $message);
    }

    /** Only a clean image with a preview takes pins (rule 9: nothing unscanned is shown). */
    public static function notClean(): self
    {
        return new self('Pins go on clean images only.', 'pin_not_clean');
    }

    public static function outside(): self
    {
        return new self('The point must be on the image.', 'pin_outside');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
