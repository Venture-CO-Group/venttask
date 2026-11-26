<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use App\Modules\Platform\Domain\Contracts\HasErrorContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 409 with the current state (CLAUDE.md rule 7): the client re-applies or shows the conflict. */
final class VersionConflict extends HttpException implements HasErrorCode, HasErrorContext
{
    /** @param  array<string, mixed>  $current */
    public function __construct(private readonly array $current, int $version)
    {
        parent::__construct(409, 'Someone else changed this in the meantime.', null, ['ETag' => '"'.$version.'"']);
    }

    public function errorCode(): string
    {
        return 'version_conflict';
    }

    public function errorContext(): array
    {
        return ['current' => $this->current];
    }
}
