<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Tasks\Application\Queries\Workload;
use Illuminate\Foundation\Http\FormRequest;

/** M6.3 N8: one project (or the workspace), from which week, how many weeks. */
final class WorkloadRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'project' => ['nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'weeks' => ['nullable', 'integer', 'min:1', 'max:'.Workload::MAX_WEEKS],
        ];
    }
}
