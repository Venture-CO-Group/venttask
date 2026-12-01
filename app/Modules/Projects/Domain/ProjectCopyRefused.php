<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Closing review (security #3, rule 2): what a private project holds never leaves the people who may
 * see it through a copy — its comments are copied only by its admins (403), and a copy of it stays
 * private (422 on visibility=workspace).
 */
final class ProjectCopyRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, string $message, private readonly string $errorCode)
    {
        parent::__construct($status, $message);
    }

    public static function privateComments(): self
    {
        return new self(403, 'Only the project\'s admins copy the comments of a private project.', 'duplicate_comments_private');
    }

    public static function staysPrivate(): self
    {
        return new self(422, 'A copy of a private project stays private.', 'project_copy_private');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
