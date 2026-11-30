<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Tasks\Application\Actions\SubmitForm;
use App\Modules\Tasks\Application\Queries\PublicForm;
use App\Modules\Tasks\Domain\FormRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * M6.6 E3 (Figma 145:24047 + dev notes): the public form page, outside the app shell and every
 * session (no cookie of ours, no CSRF token to carry: anyone may submit — the limits, the honeypot
 * and the token guard it). Server-rendered in the browser's language (or the one picked in the
 * switcher, ?lang=), with its own small stylesheet and script — never the app bundle.
 *
 * The token is in the path only; the answer never echoes it, is never cached or indexed, and sends
 * no Referer onward (Referrer-Policy: no-referrer), so it cannot leak to a linked page or ventCookie.
 * Logs carry the form id, never the token, the address or any answer.
 */
final class PublicFormController
{
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function show(Request $request, string $token, PublicForm $forms, Messages $messages): Response
    {
        $locale = self::locale($request);
        try {
            $found = $forms->resolve($token);
        } catch (FormRefused) {
            return $this->page($messages, $locale, 'missing', null, [], [], null, 404);
        }
        $form = $forms->page($found);
        if (! $found['enabled'] || $form['archived']) {
            return $this->page($messages, $locale, 'paused', $form);
        }

        return $this->page($messages, $locale, 'form', $form);
    }

    public function submit(Request $request, string $token, SubmitForm $submit, PublicForm $forms, Messages $messages): BaseResponse
    {
        $locale = self::locale($request);
        $json = $request->expectsJson() || $request->isJson();
        $input = [
            'answers' => is_array($request->input('answers')) ? $request->input('answers') : [],
            'files' => $json && is_array($request->input('files')) ? $request->input('files') : [],
            'client_key' => $request->input('client_key'),
            'started' => $request->input('started'),
            SubmitForm::HONEYPOT => $request->input(SubmitForm::HONEYPOT),
            'locale' => $locale,
        ];
        try {
            $result = $submit->submit($token, $input, (string) $request->ip());
        } catch (FormRefused $e) {
            if ($json) {
                return new JsonResponse(['message' => $e->getMessage(), 'errors' => (object) [], 'code' => $e->errorCode()], $e->getStatusCode(), [...self::HEADERS, ...$e->getHeaders()]);
            }
            $state = match ($e->errorCode()) {
                'form_not_found' => 'missing', 'form_paused' => 'paused', 'form_rate_limited' => 'limited', default => 'form'
            };
            $form = $state === 'missing' ? null : $this->formOrNull($forms, $token);

            return $this->page($messages, $locale, $state, $form, $state === 'form' ? ['form' => [$e->errorCode()]] : [], $input['answers'], null, $e->getStatusCode());
        } catch (ValidationException $e) {
            if ($json) {
                return new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors(), 'code' => 'validation_failed'], 422, self::HEADERS);
            }

            return $this->page($messages, $locale, 'form', $this->formOrNull($forms, $token), $e->errors(), $input['answers'], null, 422);
        }
        if ($json) {
            return new JsonResponse(['data' => $result], 201, self::HEADERS);
        }

        return $this->page($messages, $locale, 'done', $this->formOrNull($forms, $token), [], [], $result['reference'], 201);
    }

    public function complete(Request $request, string $token, string $file, SubmitForm $submit): JsonResponse
    {
        try {
            $submit->completeUpload($token, $file, (string) $request->header('X-Upload-Ticket', ''), (string) $request->ip());
        } catch (FormRefused $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'errors' => (object) [], 'code' => $e->errorCode()], $e->getStatusCode(), [...self::HEADERS, ...$e->getHeaders()]);
        }

        return new JsonResponse(['data' => ['id' => $file]], 200, self::HEADERS);
    }

    /** @return array<string, mixed>|null */
    private function formOrNull(PublicForm $forms, string $token): ?array
    {
        try {
            return $forms->page($forms->resolve($token));
        } catch (FormRefused) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>|null  $form
     * @param  array<string, list<string>>  $errors
     * @param  array<mixed>  $old
     */
    private function page(Messages $messages, string $locale, string $state, ?array $form, array $errors = [], array $old = [], ?string $reference = null, int $status = 200): Response
    {
        app()->setLocale($locale);
        $t = fn (string $key, array $values = []): string => $values === []
            ? $messages->text($locale, "publicform.{$key}")
            : $messages->format($locale, "publicform.{$key}", $values);
        if ($state === 'form' && $form === null) {
            $state = 'missing';
        }
        // The colour-scheme hint paints the right theme first; without it the script follows the device.
        $hint = request()->header('Sec-CH-Prefers-Color-Scheme');
        $themes = (bool) config('venttask.features.light_theme');
        $light = $themes && $hint === 'light';

        return response()->view('public-form', [
            't' => $t,
            'locale' => $locale,
            'theme' => $light ? 'light' : 'dark',
            'themeAuto' => $themes && ! in_array($hint, ['light', 'dark'], true),
            'state' => $state,
            'form' => $form,
            'errors' => $errors,
            'old' => $old,
            'reference' => $reference,
            'clientKey' => Str::random(32),
            'started' => SubmitForm::stamp((string) ($form['id'] ?? '')),
            'honeypot' => SubmitForm::HONEYPOT,
            'limits' => ['max_files' => (int) config('venttask.forms.max_files'), 'file_max_mb' => (int) config('venttask.forms.file_max_mb'), 'types' => (array) config('venttask.forms.file_types')],
            'locales' => array_map(fn (SupportedLocale $l): array => ['code' => $l->value, 'name' => $l->nativeName()], SupportedLocale::cases()),
        ], $status, [...self::HEADERS, 'Content-Language' => $locale, 'Vary' => 'Accept-Language, Sec-CH-Prefers-Color-Scheme']);
    }

    private static function locale(Request $request): string
    {
        $picked = SupportedLocale::tryFrom((string) $request->query('lang', ''));

        return ($picked ?? SupportedLocale::fromBrowser($request->header('Accept-Language')))->value;
    }
}
