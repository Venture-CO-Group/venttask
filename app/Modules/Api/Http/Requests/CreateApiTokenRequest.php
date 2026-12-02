<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Figma 167:26622 dev note 2: name 1–60 characters, access read / read & write, an expiry within
 * 365 days (the client sends the end of the chosen day; nothing = 90 days). No key never expires.
 */
final class CreateApiTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $max = now()->addDays((int) config('venttask.api.max_days'))->utc();

        return [
            'name' => ['required', 'string', 'min:1', 'max:60'],
            'scope' => ['required', 'string', 'in:read,write'],
            'expires_at' => ['nullable', 'date', 'after:now', 'before_or_equal:'.$max->format(DATE_ATOM)],
        ];
    }

    public function name(): string
    {
        return trim((string) $this->validated('name'));
    }

    /** @return 'read'|'write' */
    public function scope(): string
    {
        return $this->validated('scope') === 'write' ? 'write' : 'read';
    }

    public function expiresAt(): ?CarbonImmutable
    {
        $value = $this->validated('expires_at');

        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }
}
