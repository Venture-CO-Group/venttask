<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Requests;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Figma 167:26622 dev note 2: name 1–60 characters, access read / read & write, an expiry within
 * 365 days (the client sends the end of the chosen day; nothing = 90 days). No key never expires.
 */
final class CreateApiTokenRequest extends FormRequest
{
    /** A guest has no keys: 404 before validation, so a bad body never tells them the route exists (review N2). */
    public function authorize(): bool
    {
        $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext || ! in_array($context->role, ['owner', 'admin', 'member'], true)) {
            throw new ResourceNotFound;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Ten minutes of tolerance for a browser clock running ahead (the 365-day preset); the Action
        // then caps the expiry at exactly max_days from now (review S2).
        $max = now()->addDays((int) config('venttask.api.max_days'))->addMinutes(10)->utc();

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
