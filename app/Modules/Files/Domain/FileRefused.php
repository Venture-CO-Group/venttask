<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A file this workspace may not add (spec 9): too large, over the storage quota (402: a plan
 * limit — nothing existing is touched), a blocked type (422), or one that is infected (403).
 */
final class FileRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    /** No file store is configured yet (FILE_STORAGE_DRIVER=off, H3): attachments wait for it. */
    public static function unavailable(): self
    {
        return new self(503, 'files_unavailable', 'Attachments are not available yet.');
    }

    public static function tooLarge(): self
    {
        return new self(402, 'file_too_large', 'This file is larger than your plan allows.');
    }

    public static function overQuota(): self
    {
        return new self(402, 'storage_quota_exceeded', 'This workspace has no storage left for this file.');
    }

    public static function blockedType(): self
    {
        return new self(422, 'file_type_blocked', 'Files of this type cannot be uploaded.');
    }

    public static function infected(): self
    {
        return new self(403, 'file_infected', 'This file was found infected and cannot be downloaded.');
    }

    public static function scanning(): self
    {
        return new self(409, 'file_scanning', 'This file is still being checked; try again in a moment.');
    }

    public static function notArrived(): self
    {
        return new self(409, 'file_not_uploaded', 'The file did not arrive as announced.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
