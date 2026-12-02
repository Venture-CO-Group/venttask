<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use App\Modules\Platform\Domain\Contracts\HasErrorContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A CRDT write the server will not take (ADR-0024), with a stable code and, where useful, the current epoch. */
final class CrdtRefused extends HttpException implements HasErrorCode, HasErrorContext
{
    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, string>  $headers
     */
    private function __construct(int $status, private readonly string $errorCode, string $message, private readonly array $context = [], array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
    }

    /** The subject restarted from its canonical JSON: start again from GET …/crdt/{subject}/{id}. */
    public static function epochChanged(int $epoch): self
    {
        return new self(409, 'crdt_epoch_changed', 'The text was replaced in the meantime; reload it.', ['epoch' => $epoch]);
    }

    public static function staleCheckpoint(int $checkpointSeq): self
    {
        return new self(409, 'crdt_stale_checkpoint', 'A newer version is already saved.', ['checkpoint_seq' => $checkpointSeq]);
    }

    public static function unknownSeq(int $seq): self
    {
        return new self(422, 'crdt_unknown_seq', 'That point of the history does not exist yet.', ['seq' => $seq]);
    }

    public static function updateTooLarge(int $max): self
    {
        return new self(413, 'crdt_update_too_large', 'The change is too large.', ['max_bytes' => $max]);
    }

    public static function snapshotTooLarge(int $max): self
    {
        return new self(413, 'crdt_snapshot_too_large', 'The saved state is too large.', ['max_bytes' => $max]);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self(429, 'crdt_rate_limited', 'Too many changes; try again shortly.', [], ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public static function unsupported(): self
    {
        return new self(422, 'crdt_checkpoint_unsupported', 'This kind of text is not saved from shared editing yet.');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function errorContext(): array
    {
        return $this->context;
    }
}
