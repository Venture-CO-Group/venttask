@php
    use App\Modules\Platform\Application\Support\Icons;
    $i = fn (string $name, int $size = 16) => new \Illuminate\Support\HtmlString(Icons::svg($name, $size));
    $err = fn (string $key) => $errors["answers.{$key}"][0] ?? null;
    $firstInvalid = collect($form['questions'] ?? [])->first(fn ($q) => isset($errors['answers.'.$q['key']]));
    $oldValue = fn (string $key) => $old[$key] ?? null;
    $scriptMessages = $state !== 'form' || $form === null ? [] : [
                'errors' => collect(['form_answer_required', 'form_answer_too_long', 'form_answer_email', 'form_answer_date', 'form_answer_option', 'form_page_expired', 'form_files_not_allowed', 'form_too_many_files', 'form_file_invalid', 'form_file_type', 'form_file_too_large', 'form_files_unavailable', 'form_rate_limited', 'form_paused', 'form_not_found', 'network'])->mapWithKeys(fn ($c) => [$c => $t('errors.'.$c)])->all(),
                'summary' => $t('errors.summary'),
                'sending' => $t('sending'),
                'uploading' => $t('files.uploading', ['name' => '{name}']),
                'remove' => $t('files.remove'),
                'uploadFailed' => $t('files.failed'),
                'doneTitle' => $t('done.title'),
                'doneBody' => $t('done.body'),
                'doneReference' => $t('done.reference', ['reference' => '{reference}']),
                'doneFilesFailed' => $t('done.filesFailed'),
                'labels' => collect($form['questions'])->mapWithKeys(fn ($q) => [$q['key'] => $q['label']])->all(),
            ];
    $title = match ($state) { 'form', 'paused', 'done', 'limited' => $form['name'] ?? $t('meta.title'), default => $t('meta.title') };
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" data-theme="{{ $theme }}" @if ($themeAuto) data-theme-auto @endif>
<head>
    <meta charset="utf-8">
    {{-- No ventCookie loader here (final M6 review, S4): the URL is the secret, and the page sets no cookies. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @vite(['resources/css/public-form.css', 'resources/js/public-form.ts'])
</head>
<body>
<a class="skip" href="#main">{{ $t('skip') }}</a>
<header class="pf-top">
    <span class="pf-brand">
        <span class="appicon" style="--app: var(--vt-app-task)" aria-hidden="true">{{ $i('check', 14) }}</span>
        @if ($form !== null)
            <span>{{ $t('header', ['workspace' => $form['workspace'], 'project' => $form['project']]) }}</span>
        @else
            <span>ventTask</span>
        @endif
    </span>
    <details class="lang">
        <summary aria-label="{{ $t('language') }}">{{ $i('globe', 14) }}<span>{{ collect($locales)->firstWhere('code', $locale)['name'] ?? strtoupper($locale) }}</span>{{ $i('chevron-down', 12) }}</summary>
        <ul>
            @foreach ($locales as $l)
                <li><a href="?lang={{ $l['code'] }}" hreflang="{{ $l['code'] }}" lang="{{ $l['code'] }}" @if ($l['code'] === $locale) aria-current="true" @endif>{{ $l['name'] }}</a></li>
            @endforeach
        </ul>
    </details>
</header>

<main id="main" class="pf-main">
    <div class="pf-card" data-state="{{ $state }}">
        {{-- M6.10 (Figma 159:26384): one state card per outcome — icon on its soft tone, title, one line. --}}
        @if ($state === 'missing')
            <div class="pf-state" data-tone="neutral">
                <span class="pf-state__icon" aria-hidden="true">{{ $i('ban', 20) }}</span>
                <h1 class="pf-state__title">{{ $t('missing.title') }}</h1>
                <p class="pf-state__body">{{ $t('missing.body') }}</p>
            </div>
        @elseif ($state === 'paused')
            <div class="pf-state" data-tone="warning" role="status">
                <span class="pf-state__icon" aria-hidden="true">{{ $i('pause', 20) }}</span>
                <h1 class="pf-state__title">{{ $t('paused.title') }}</h1>
                <p class="pf-state__body">{{ $t('paused.body') }}</p>
            </div>
        @elseif ($state === 'limited')
            <div class="pf-state" data-tone="warning" role="alert">
                <span class="pf-state__icon" aria-hidden="true">{{ $i('clock', 20) }}</span>
                <h1 class="pf-state__title">{{ $t('limited.title') }}</h1>
                <p class="pf-state__body">{{ $t('limited.body') }}</p>
            </div>
        @elseif ($state === 'done')
            <div class="pf-state pf-done" data-tone="success" role="status" tabindex="-1" data-done>
                <span class="pf-state__icon" aria-hidden="true">{{ $i('check', 20) }}</span>
                <h1 class="pf-state__title">{{ $t('done.title') }}</h1>
                <p class="pf-state__body">{{ $t('done.body') }}</p>
                <p class="pf-state__ref">{{ $t('done.reference', ['reference' => $reference]) }}</p>
            </div>
        @else
            <h1 class="pf-title">{{ $form['name'] }}</h1>
            @if ($form['intro'] !== '')
                <p class="pf-intro">{{ $form['intro'] }}</p>
            @endif

            {{-- Server error / no connection (Figma 159:26384): the answers stay in the form below. --}}
            <div class="pf-state" data-tone="danger" role="alert" tabindex="-1" data-failed hidden>
                <span class="pf-state__icon" aria-hidden="true">{{ $i('alert', 20) }}</span>
                <p class="pf-state__title">{{ $t('error.title') }}</p>
                <p class="pf-state__body">{{ $t('error.body') }}</p>
            </div>

            {{-- Error summary on top (dev note 2); the script fills it the same way after a JSON answer. --}}
            <div class="pf-summary" role="alert" tabindex="-1" data-summary @if ($errors === []) hidden @endif>
                <p class="pf-summary__title">{{ $t('errors.summary') }}</p>
                <ul data-summary-list>
                    @foreach ($errors as $path => $codes)
                        @php $key = str_starts_with($path, 'answers.') ? substr($path, 8) : null; @endphp
                        <li>@if ($key !== null)<a href="#q-{{ $key }}">{{ collect($form['questions'])->firstWhere('key', $key)['label'] ?? '' }}: {{ $t('errors.'.$codes[0]) }}</a>@else{{ $t('errors.'.$codes[0]) }}@endif</li>
                    @endforeach
                </ul>
            </div>

            <form class="pf-form" method="post" action="?lang={{ $locale }}" novalidate data-form data-max-files="{{ $limits['max_files'] }}" data-max-mb="{{ $limits['file_max_mb'] }}">
                <input type="hidden" name="client_key" value="{{ $clientKey }}">
                <input type="hidden" name="started" value="{{ $started }}">
                {{-- Honeypot: invisible to people and to assistive technology; a bot fills it in. --}}
                <div class="pf-hp" aria-hidden="true" inert>
                    <label for="pf-{{ $honeypot }}">{{ $t('honeypot') }}</label>
                    <input type="text" id="pf-{{ $honeypot }}" name="{{ $honeypot }}" tabindex="-1" autocomplete="off" value="">
                </div>

                @foreach ($form['questions'] as $q)
                    @php
                        $id = 'q-'.$q['key'];
                        $name = 'answers['.$q['key'].']';
                        $error = $err($q['key']);
                        $describedBy = trim(($q['help'] !== '' ? $id.'-help ' : '').$id.'-error');
                        $value = $oldValue($q['key']);
                    @endphp
                    <div class="pf-field @if (in_array($q['target'], ['name', 'email'], true)) pf-field--half @endif" data-question="{{ $q['key'] }}">
                        @if (in_array($q['kind'], ['select', 'multi_select'], true))
                            <fieldset class="pf-group" id="{{ $id }}" tabindex="-1" aria-describedby="{{ $describedBy }}" @if ($error) aria-invalid="true" @endif>
                                <legend class="pf-label">{{ $q['label'] }}@if ($q['required'])<span aria-hidden="true"> *</span><span class="pf-sr">{{ $t('required') }}</span>@endif</legend>
                                @if ($q['help'] !== '')<p class="pf-help" id="{{ $id }}-help">{{ $q['help'] }}</p>@endif
                                <div class="pf-chips">
                                    @foreach ($q['options'] as $o)
                                        <label class="pf-chip" data-kind="{{ $q['kind'] === 'select' ? 'one' : 'many' }}">
                                            <input type="{{ $q['kind'] === 'select' ? 'radio' : 'checkbox' }}" name="{{ $q['kind'] === 'select' ? $name : $name.'[]' }}" value="{{ $o['id'] }}" @checked(is_array($value) ? in_array($o['id'], $value, true) : $value === $o['id']) @if ($firstInvalid && $firstInvalid['key'] === $q['key'] && $loop->first) autofocus @endif>
                                            <span>{{ $o['name'] }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </fieldset>
                        @elseif ($q['kind'] === 'checkbox')
                            <label class="pf-check">
                                <input type="checkbox" id="{{ $id }}" name="{{ $name }}" value="1" aria-describedby="{{ $describedBy }}" @checked($value === '1') @if ($error) aria-invalid="true" @endif @if ($firstInvalid && $firstInvalid['key'] === $q['key']) autofocus @endif>
                                <span>{{ $q['label'] }}@if ($q['required'])<span aria-hidden="true"> *</span>@endif</span>
                            </label>
                            @if ($q['help'] !== '')<p class="pf-help" id="{{ $id }}-help">{{ $q['help'] }}</p>@endif
                        @else
                            <label class="pf-label" for="{{ $id }}">{{ $q['label'] }}@if ($q['required'])<span aria-hidden="true"> *</span>@endif</label>
                            @if ($q['help'] !== '')<p class="pf-help" id="{{ $id }}-help">{{ $q['help'] }}</p>@endif
                            @if ($q['kind'] === 'textarea')
                                <textarea class="pf-input pf-input--area" id="{{ $id }}" name="{{ $name }}" rows="4" maxlength="5000" aria-describedby="{{ $describedBy }}" @if ($q['required']) required @endif @if ($error) aria-invalid="true" @endif @if ($firstInvalid && $firstInvalid['key'] === $q['key']) autofocus @endif>{{ is_string($value) ? $value : '' }}</textarea>
                            @else
                                <span class="pf-input-wrap">
                                    @if ($q['kind'] === 'email'){{ $i('mail', 16) }}@endif
                                    <input class="pf-input" id="{{ $id }}" name="{{ $name }}"
                                        type="{{ match ($q['kind']) { 'email' => 'email', 'date' => 'date', 'number' => 'text', default => 'text' } }}"
                                        @if ($q['kind'] === 'number') inputmode="decimal" @endif
                                        @if ($q['target'] === 'name') autocomplete="name" @elseif ($q['kind'] === 'email') autocomplete="email" @else autocomplete="off" @endif
                                        maxlength="{{ match ($q['target']) { 'title' => 200, 'name' => 120, 'email' => 254, default => 5000 } }}"
                                        value="{{ is_string($value) ? $value : '' }}" aria-describedby="{{ $describedBy }}"
                                        @if ($q['required']) required @endif @if ($error) aria-invalid="true" @endif @if ($firstInvalid && $firstInvalid['key'] === $q['key']) autofocus @endif>
                                </span>
                            @endif
                        @endif
                        <p class="pf-error" id="{{ $id }}-error" data-error @if (! $error) hidden @endif>{{ $i('alert', 14) }}<span>{{ $error ? $t('errors.'.$error) : '' }}</span></p>
                    </div>
                @endforeach

                @if ($form['allow_files'])
                    <div class="pf-field" data-files-field>
                        <span class="pf-label" id="pf-files-label">{{ $t('files.label') }}</span>
                        <label class="pf-drop" data-drop>
                            <input type="file" class="pf-sr" multiple accept="{{ implode(',', $limits['types']) }}" aria-labelledby="pf-files-label pf-files-hint" data-files>
                            {{ $i('upload', 16) }}<span id="pf-files-hint">{{ $t('files.hint', ['count' => $limits['max_files'], 'size' => $limits['file_max_mb']]) }}</span>
                        </label>
                        <ul class="pf-files" data-file-list aria-live="polite"></ul>
                        <p class="pf-error" data-files-error hidden>{{ $i('alert', 14) }}<span></span></p>
                        <noscript><p class="pf-help">{{ $t('files.noScript') }}</p></noscript>
                    </div>
                @endif

                <div class="pf-actions">
                    <p class="pf-privacy">{{ $t('privacy.stored') }} <a href="/legal/privacy/{{ $locale }}" rel="noreferrer">{{ $t('privacy.link') }}</a></p>
                    <button type="submit" class="pf-button" data-submit>{{ $t('submit') }}</button>
                </div>
                <p class="pf-progress" data-progress aria-live="polite" hidden></p>
            </form>

            <template id="pf-done-icon">{{ $i('check', 20) }}</template>
            {{-- The page's texts for its script (data, never executed). --}}
            <script type="application/json" id="pf-messages">@json($scriptMessages)</script>
        @endif
    </div>
</main>

<footer class="pf-foot">
    <span>{{ $t('powered') }}</span>
    <a href="/legal/privacy/{{ $locale }}" rel="noreferrer">{{ $t('privacy.footer') }}</a>
</footer>
</body>
</html>
