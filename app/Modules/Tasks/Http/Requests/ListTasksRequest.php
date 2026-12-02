<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** GET /api/v1/w/{slug}/tasks — the filters (M7.6, owner decision 2026-12-02). */
final class ListTasksRequest extends FormRequest
{
    private const ULID = 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'assignee' => ['sometimes', 'string', 'max:255'],
            'project' => ['sometimes', 'string', self::ULID],
            'section' => ['sometimes', 'string', self::ULID],
            'completed' => ['sometimes', 'in:true,false,1,0'],
            'due_before' => ['sometimes', 'date_format:Y-m-d'],
            'due_after' => ['sometimes', 'date_format:Y-m-d'],
            // ISO 8601 only (no "tomorrow", "+1 week": re-review M3).
            'updated_since' => ['sometimes', 'date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:sP,Y-m-d\TH:i:s.u\Z,Y-m-d\TH:i:s.uP'],
            'labels' => ['sometimes', 'array', 'max:20'],
            'labels.*' => ['string', self::ULID],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            // Only a cursor this list gave out: { id, _pointsToNextItems } (re-review M2 — a forged one is 422, not 500).
            'cursor' => ['sometimes', 'string', 'max:1024', function (string $attribute, mixed $value, \Closure $fail): void {
                $decoded = is_string($value) ? json_decode((string) base64_decode(strtr($value, '-_', '+/'), true), true) : null;
                if (! is_array($decoded) || array_keys($decoded) !== ['id', '_pointsToNextItems']
                    || ! is_string($decoded['id']) || ! is_bool($decoded['_pointsToNextItems'])) {
                    $fail('The cursor is not valid.');
                }
            }],
        ];
    }

    /**
     * @return array{assignee?: string, project?: string, section?: string, completed?: bool, due_before?: string, due_after?: string, updated_since?: string, labels?: list<string>}
     */
    public function filters(): array
    {
        $v = $this->validated();
        $out = [];
        foreach (['assignee', 'project', 'section', 'due_before', 'due_after', 'updated_since'] as $key) {
            if (isset($v[$key]) && is_string($v[$key])) {
                $out[$key] = $v[$key];
            }
        }
        if (isset($v['completed'])) {
            $out['completed'] = in_array($v['completed'], ['true', '1'], true);
        }
        if (isset($v['labels']) && is_array($v['labels'])) {
            $out['labels'] = array_values(array_map('strval', $v['labels']));
        }

        return $out;
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? 50);
    }
}
