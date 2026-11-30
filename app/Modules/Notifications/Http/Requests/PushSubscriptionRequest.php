<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Requests;

use App\Modules\Notifications\Domain\PushEndpoint;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * M6.7 E5: a browser's PushSubscription (its JSON form). The endpoint must be a known push
 * service (the server POSTs to it — no SSRF); the keys are the browser's P-256 key and auth secret.
 */
final class PushSubscriptionRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $endpoint = ['required', 'string', 'max:1024', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! PushEndpoint::allowed($value, (array) config('venttask.web_push.hosts', []))) {
                $fail('errors.push_endpoint');
            }
        }];
        if (! $this->isMethod('PUT')) {
            return ['endpoint' => $endpoint];
        }

        return [
            'endpoint' => $endpoint,
            // base64url: a 65-byte uncompressed point (87 chars) and a 16-byte secret (22 chars), padding allowed.
            'keys.p256dh' => ['required', 'string', 'between:86,90', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
            'keys.auth' => ['required', 'string', 'between:21,26', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
        ];
    }

    public function endpoint(): string
    {
        return (string) $this->validated('endpoint');
    }
}
