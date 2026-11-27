<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Rich text that is not on the allowlist, empty, or too large: a 422 on the field it came in. */
final class InvalidRichText extends RuntimeException
{
    public function toValidation(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => 'errors.rich_text_invalid']);
    }
}
