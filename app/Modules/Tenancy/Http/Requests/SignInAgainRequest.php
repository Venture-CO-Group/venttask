<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Accounts\Application\Queries\SignInUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M8.0: "Sign in again" (prompt=login) or "Sign in with another account" (prompt=select_account). */
final class SignInAgainRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['prompt' => ['required', 'string', Rule::in(SignInUrl::PROMPTS)]];
    }

    public function prompt(): string
    {
        return (string) $this->validated('prompt');
    }
}
