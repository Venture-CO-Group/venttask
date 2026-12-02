<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Domain\ClaudeProjectUrl;
use Closure;

/**
 * M7.14: the link's two fields. The controller validates with these rules only after the subject is
 * known to be visible (an invisible project or task answers 404, never 422). The messages are the
 * client's translation keys (errors.*).
 */
final class ClaudeProjectLinkRequest
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if (! ClaudeProjectUrl::valid($value)) {
                    $fail('errors.claude_project_url');
                }
            }],
            // Plain text shown on the chip: no control characters and no bidi overrides / isolates
            // (they could make the chip read as something else).
            'label' => ['nullable', 'string', 'max:'.ClaudeProjectUrl::LABEL_MAX, 'regex:/\A[^\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]*\z/u'],
        ];
    }
}
