<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Projects\Application\Queries\Sidebar;
use Illuminate\Foundation\Http\FormRequest;

/** A person's own sidebar order and collapsed folders (M6.1 N3, N4): lists of ULIDs, bounded. */
final class SidebarRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $ids = fn (string $key): array => [
            $key => ['sometimes', 'array', 'max:'.Sidebar::MAX_PROJECTS],
            "{$key}.*" => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        ];

        return [...$ids('order'), ...$ids('project_order'), ...$ids('folder_order'), ...$ids('collapsed')];
    }
}
