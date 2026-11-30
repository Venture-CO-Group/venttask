<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Why a public form did not take a response (M6.6 E3). An unknown, rotated or deleted link is one
 * and the same 404 — nothing tells them apart; a paused form says so only to whoever holds its
 * current link (which already proves it exists).
 */
final class FormRefused extends HttpException implements HasErrorCode
{
    /** @param  array<string, string>  $headers */
    private function __construct(int $status, private readonly string $failure, string $message, array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
    }

    public static function notFound(): self
    {
        return new self(404, 'form_not_found', 'This form does not exist.');
    }

    public static function paused(): self
    {
        return new self(409, 'form_paused', 'This form is not accepting responses.');
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self(429, 'form_rate_limited', 'Too many responses; try again later.', ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public static function files(string $code): self
    {
        return new self(422, $code, 'This file cannot be sent with the form.');
    }

    public static function uploadsUnavailable(): self
    {
        return new self(503, 'form_files_unavailable', 'Files cannot be sent with this form right now.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
