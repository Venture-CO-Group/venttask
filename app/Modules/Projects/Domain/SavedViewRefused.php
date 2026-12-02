<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 422 with a stable code for saved-view rules (M7.3) that are not field validation. */
final class SavedViewRefused extends HttpException implements HasErrorCode
{
    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct(422, $message);
    }

    public static function limit(int $max): self
    {
        return new self("At most {$max} saved views here.", 'saved_views_limit');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
