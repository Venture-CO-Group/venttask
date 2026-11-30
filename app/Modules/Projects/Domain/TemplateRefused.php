<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 422 with a stable code for template rules (M6.5 T6) that are not field validation. */
final class TemplateRefused extends HttpException implements HasErrorCode
{
    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct(422, $message);
    }

    public static function tooLarge(): self
    {
        return new self('A template holds at most '.TemplatePayload::MAX_TASKS.' tasks.', 'template_too_large');
    }

    public static function invalid(): self
    {
        return new self('This template cannot be used.', 'template_invalid');
    }

    /** A private project's (or task's) content is never shared with people who could not see it. */
    public static function privateSource(): self
    {
        return new self('Something private can only be saved as your own template.', 'template_private_source');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
