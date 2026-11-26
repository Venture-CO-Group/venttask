<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use DateTimeInterface;

final readonly class IssuedUndo
{
    public function __construct(public string $token, public DateTimeInterface $expiresAt) {}
}
