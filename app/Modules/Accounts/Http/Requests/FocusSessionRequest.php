<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Application\Queries\FocusSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M6.4 U7: the Pomodoro's state; a phase is at most 90 minutes (the longest focus). */
final class FocusSessionRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phase' => ['present', 'nullable', Rule::in(FocusSession::PHASES)],
            'round' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'running' => ['sometimes', 'boolean'],
            'left_seconds' => ['sometimes', 'integer', 'min:0', 'max:5400'],
            'task_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            'pinned' => ['sometimes', 'nullable', 'array', 'max:3'],
            'pinned.*' => ['string', 'distinct', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        ];
    }

    /** @return array{phase: string|null, round?: int, running?: bool, left_seconds?: int, task_id?: string|null, pinned?: list<string>|null} */
    public function state(): array
    {
        $v = $this->validated();

        return [
            'phase' => isset($v['phase']) ? (string) $v['phase'] : null,
            'round' => (int) ($v['round'] ?? 1),
            'running' => (bool) ($v['running'] ?? false),
            'left_seconds' => (int) ($v['left_seconds'] ?? 0),
            'task_id' => isset($v['task_id']) ? (string) $v['task_id'] : null,
            'pinned' => is_array($v['pinned'] ?? null) ? array_values(array_map('strval', $v['pinned'])) : null,
        ];
    }
}
