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
    /** @param  array<string, string>  $headers */
    private function __construct(int $status, private readonly string $failure, string $message, array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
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

    /** M6.10: a post takes files of at most 50 MB (Figma 157:26515 dev note 2), whatever the plan. */
    public static function postTooLarge(int $mb): self
    {
        return new self(422, 'post_file_too_large', "A post takes files of at most {$mb} MB.");
    }

    /** M6.10: at most ten files on one post. */
    public static function tooMany(int $max): self
    {
        return new self(422, 'post_files_limit', "A post takes at most {$max} files.");
    }

    /** M7.2 (c): a doc page takes files of at most 50 MB (Figma 167:26654 dev note 4), whatever the plan. */
    public static function docTooLarge(int $mb): self
    {
        return new self(422, 'doc_file_too_large', "A page takes files of at most {$mb} MB.");
    }

    /** M7.2 (c): at most twenty files on one page. */
    public static function docTooMany(int $max): self
    {
        return new self(422, 'doc_files_limit', "A page takes at most {$max} files.");
    }

    public static function overQuota(): self
    {
        return new self(402, 'storage_quota_exceeded', 'This workspace has no storage left for this file.');
    }

    /**
     * A public form announced more bytes today than it may (final M6 review, S1). The page's own
     * code: "files cannot be sent right now — send the form without them".
     */
    public static function formDailyLimit(int $retryAfter): self
    {
        return new self(429, 'form_files_unavailable', 'This form cannot take more files today.', ['Retry-After' => (string) max(1, $retryAfter)]);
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
