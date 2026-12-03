<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

/**
 * M8.0: the address that starts a ventSSO sign-in, with an optional hint for ventSSO's form — the
 * address to fill in (`login_hint`) and whether to ask again or offer another account (`prompt`).
 * Only these two prompts; anything else is dropped. The hinted address is never logged.
 */
final class SignInUrl
{
    public const PATH = '/auth/redirect';

    public const PROMPTS = ['login', 'select_account'];

    /**
     * What may go on to ventSSO from untrusted input: a plain e-mail address and one of the prompts.
     *
     * @return array{login_hint?: string, prompt?: string}
     */
    public static function hints(mixed $loginHint, mixed $prompt): array
    {
        $out = [];
        if (is_string($loginHint) && mb_strlen($loginHint) <= 254 && filter_var($loginHint, FILTER_VALIDATE_EMAIL) !== false) {
            $out['login_hint'] = $loginHint;
        }
        if (is_string($prompt) && in_array($prompt, self::PROMPTS, true)) {
            $out['prompt'] = $prompt;
        }

        return $out;
    }

    /** The relative sign-in address, e.g. /auth/redirect?prompt=login&login_hint=… */
    public static function to(?string $loginHint = null, ?string $prompt = null): string
    {
        $hints = self::hints($loginHint, $prompt);
        $query = http_build_query(array_filter(['prompt' => $hints['prompt'] ?? null, 'login_hint' => $hints['login_hint'] ?? null]));

        return $query === '' ? self::PATH : self::PATH.'?'.$query;
    }
}
