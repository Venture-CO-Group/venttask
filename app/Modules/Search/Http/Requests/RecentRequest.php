<?php

declare(strict_types=1);

namespace App\Modules\Search\Http\Requests;

use App\Modules\Search\Application\Queries\RecentItems;
use Illuminate\Foundation\Http\FormRequest;

final class RecentRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['limit' => ['sometimes', 'integer', 'min:1', 'max:'.RecentItems::MAX]];
    }
}
