<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 428 — a change without If-Match would silently overwrite someone else's edit. */
final class IfMatchRequired extends HttpException implements HasErrorCode
{
    public function __construct(string $message = 'Send the version you edited in If-Match.', private readonly string $errorCode = 'if_match_required')
    {
        parent::__construct(428, $message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** The version in an If-Match header ("3", W/"3" or 3); throws when missing or malformed. */
    public static function versionFrom(?string $header): int
    {
        return self::parse($header) ?? throw new self;
    }

    /**
     * M7.10 (ADR-0024): the description's own version, in If-Match-Description — required when a
     * PATCH changes the description (shared-editing checkpoints move it, not the task's version).
     */
    public static function descriptionVersionFrom(?string $header): int
    {
        return self::parse($header) ?? throw new self('Send the description version you edited in If-Match-Description.', 'if_match_description_required');
    }

    private static function parse(?string $header): ?int
    {
        if ($header === null || preg_match('/^\s*(?:W\/)?"?(\d{1,9})"?\s*$/', $header, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }
}
