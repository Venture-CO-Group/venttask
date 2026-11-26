<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 422 — a section with tasks is not deleted (no silent loss of where tasks were). */
final class SectionNotEmpty extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(422, 'Move the tasks out of this section first.');
    }

    public function errorCode(): string
    {
        return 'section_not_empty';
    }
}
