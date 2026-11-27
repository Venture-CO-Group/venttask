<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A labels / custom fields change the rules or the plan do not allow; the code says which. */
final class FieldsRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    public function errorCode(): string
    {
        return $this->failure;
    }

    /** Rule 10: over the plan nothing is deleted or hidden — the fields are read-only. */
    public static function notInPlan(): self
    {
        return new self(402, 'custom_fields_not_in_plan', 'Custom fields are not part of this plan; existing values stay readable.');
    }

    public static function tooMany(): self
    {
        return new self(422, 'custom_fields_limit', 'A project can have at most 20 custom fields.');
    }

    public static function nameTaken(): self
    {
        return new self(422, 'label_name_taken', 'A label with this name already exists.');
    }
}
