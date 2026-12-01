<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Domain\MailIn;
use Illuminate\Foundation\Http\FormRequest;

/** M6.8 I2: where e-mailed tasks land — one of my workspaces, and a project there or my private tasks (null). */
final class InboundTargetRequest extends FormRequest
{
    /** E-mail to task switched off (backlog M7): 404 before any validation. */
    public function authorize(): bool
    {
        if (! MailIn::enabled()) {
            throw new ResourceNotFound;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'workspace_id' => ['required', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            'project_id' => ['present', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        ];
    }
}
