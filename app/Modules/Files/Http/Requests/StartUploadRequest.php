<?php

declare(strict_types=1);

namespace App\Modules\Files\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape is checked by the action after visibility (an unseen task is a 404 whatever the body);
 * here nothing is required, so a walker without a body still meets the 404 first.
 */
final class StartUploadRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [];
    }

    /** @return array{name: mixed, mime: mixed, bytes: mixed} */
    public function upload(): array
    {
        return ['name' => $this->input('name'), 'mime' => $this->input('mime'), 'bytes' => $this->input('bytes')];
    }
}
