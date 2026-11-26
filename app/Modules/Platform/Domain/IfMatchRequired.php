<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 428 — a change without If-Match would silently overwrite someone else's edit. */
final class IfMatchRequired extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(428, 'Send the version you edited in If-Match.');
    }

    public function errorCode(): string
    {
        return 'if_match_required';
    }

    /** The version in an If-Match header ("3", W/"3" or 3); throws when missing or malformed. */
    public static function versionFrom(?string $header): int
    {
        if ($header === null || preg_match('/^\s*(?:W\/)?"?(\d{1,9})"?\s*$/', $header, $m) !== 1) {
            throw new self;
        }

        return (int) $m[1];
    }
}
