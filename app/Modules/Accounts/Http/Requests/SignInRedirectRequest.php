<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Application\Queries\SignInUrl;
use Illuminate\Foundation\Http\FormRequest;

/**
 * M8.0: /auth/redirect's optional hint for ventSSO. A link from an e-mail or another page may carry
 * anything, and a sign-in must never fail over it: what is not a valid address or an allowed prompt
 * is dropped, field by field, instead of refusing the sign-in.
 */
final class SignInRedirectRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /** @return array{login_hint?: string, prompt?: string} */
    public function hints(): array
    {
        return SignInUrl::hints($this->query('login_hint'), $this->query('prompt'));
    }
}
