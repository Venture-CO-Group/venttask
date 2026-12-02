<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only the shape here: CrdtLog checks the subject's visibility first (an unseen subject is a 404,
 * whatever the body), then its rights, then each field in depth (base64, sizes, seq, allowlist).
 */
final class CrdtWriteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'epoch' => ['sometimes'],
            'seq' => ['sometimes'],
            'upto_seq' => ['sometimes'],
            'client_update_id' => ['sometimes'],
            'update' => ['sometimes'],
            'state' => ['sometimes'],
            'description' => ['sometimes'],
        ];
    }
}
