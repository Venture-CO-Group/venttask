<!DOCTYPE html>
<html lang="{{ $locale }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    @if (\App\Modules\Platform\Application\Support\VentCookie::on(request()))
        <script src="{{ config('venttask.ventcookie.loader_src') }}" data-vc-token="{{ config('venttask.ventcookie.domain_token') }}" integrity="{{ config('venttask.ventcookie.loader_sri') }}" crossorigin="anonymous"></script>
    @endif
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="{{ app()->environment('production') ? 'index,follow' : 'noindex,nofollow' }}">
    <title>{{ $title }}</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    @vite(['resources/css/landing.css'])
</head>
<body>
<div class="glow" aria-hidden="true"></div>
<main id="main" class="wrap legal">
    <p><a class="brand" href="{{ url('/'.$locale) }}"><span>ventTask</span></a></p>
    {{-- Markdown from resources/legal (this repository), raw HTML stripped. --}}
    <article class="legal__body">{!! $body !!}</article>
</main>
</body>
</html>
