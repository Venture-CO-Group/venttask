<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only its shape here: the action checks visibility first (an unseen task is a 404, whatever the
 * body), then the body in depth against the allowlist (RichText → 422).
 */
final class CommentRequest extends FormRequest
{
    /** @return array<mixed> */
    public function body(): array
    {
        $body = $this->validated('body');

        return is_array($body) ? $body : [];
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['body' => ['sometimes', 'array']];
    }
}
