<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * M7.9 (ADR-0023): why a public board link was not made, or why the public page does not open.
 * Every failure of the page is one and the same 404 (board_not_found) — nothing tells an unknown,
 * replaced, turned-off, private, archived or switched-off link apart.
 */
final class BoardLinkRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    public static function notFound(): self
    {
        return new self(404, 'board_not_found', 'This link is not available.');
    }

    public static function privateProject(): self
    {
        return new self(422, 'board_link_private_project', 'A private project cannot have a public link.');
    }

    public static function archived(): self
    {
        return new self(422, 'board_link_archived', 'An archived project cannot have a public link; restore it first.');
    }

    public static function disabled(): self
    {
        return new self(422, 'board_link_disabled', 'Public board links are turned off for this workspace.');
    }

    public static function notInPlan(): self
    {
        return new self(402, 'board_link_not_in_plan', 'Public board links are not part of this plan; an existing link stays.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
