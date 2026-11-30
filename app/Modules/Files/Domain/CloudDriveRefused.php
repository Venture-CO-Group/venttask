<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** M6.8 G1: why a Drive link or connection was refused. Never carries a token or an account detail. */
final class CloudDriveRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    /** Null driver or no credentials yet (HUMAN-QUEUE H38). */
    public static function unavailable(): self
    {
        return new self(503, 'drive_unavailable', 'Google Drive is not set up on this server yet.');
    }

    /** The workspace has Drive turned off: no new links (the existing ones stay plain links). */
    public static function disabled(): self
    {
        return new self(403, 'drive_disabled', 'Google Drive is turned off for this workspace.');
    }

    /** No live Google account for this person yet (or it was disconnected or no longer works). */
    public static function notConnected(): self
    {
        return new self(409, 'drive_not_connected', 'Connect your Google account first.');
    }

    /** The Google account is outside the workspace's allowed domains. */
    public static function domain(): self
    {
        return new self(403, 'drive_domain_not_allowed', 'This Google account is not allowed in this workspace.');
    }

    /** Google granted more (or other) than drive.file — refused and revoked, never stored. */
    public static function scope(): self
    {
        return new self(422, 'drive_scope_refused', 'Google granted a broader access than ventTask asks for.');
    }

    /** The sign-in came back without our state, too late, for someone else, or Google refused the code. */
    public static function handshake(): self
    {
        return new self(400, 'drive_handshake_failed', 'The Google sign-in could not be completed.');
    }

    /** A picked item Google does not show to this token, or one that is not a Drive file or folder. */
    public static function item(): self
    {
        return new self(422, 'drive_item_refused', 'This item cannot be linked.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
