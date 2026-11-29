@php
    use App\Modules\Platform\Application\Support\Icons;
    $i = fn (string $name, int $size = 16) => new \Illuminate\Support\HtmlString(Icons::svg($name, $size));
    $app = fn (string $app, string $glyph, int $size = 17) => new \Illuminate\Support\HtmlString('<span class="appicon" style="--app: var(--vt-app-'.e($app).')" aria-hidden="true">'.Icons::svg($glyph, $size).'</span>');
    $signIn = '/auth/redirect';
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    {{-- M5.7: ventCookie's loader, the FIRST script of a public page (never async / defer, SRI-pinned). --}}
    @if (\App\Modules\Platform\Application\Support\VentCookie::on(request()))
        <script src="{{ config('venttask.ventcookie.loader_src') }}" data-vc-token="{{ config('venttask.ventcookie.domain_token') }}" integrity="{{ config('venttask.ventcookie.loader_sri') }}" crossorigin="anonymous"></script>
    @endif
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if (filled($siteVerification = config('venttask.ventcookie.site_verification')))
    <meta name="ventcookie-site-verification" content="{{ $siteVerification }}">
    @endif
    <meta name="robots" content="{{ app()->environment('production') ? 'index,follow' : 'noindex,nofollow' }}">
    <title>{{ $t('meta.title') }}</title>
    <meta name="description" content="{{ $t('meta.description') }}">
    <link rel="canonical" href="{{ url('/'.$locale) }}">
    @foreach ($locales as $l)
        <link rel="alternate" hreflang="{{ $l['code'] }}" href="{{ url('/'.$l['code']) }}">
    @endforeach
    <link rel="alternate" hreflang="x-default" href="{{ url('/') }}">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    @vite(['resources/css/landing.css'])
</head>
<body>
<a class="skip" href="#main">{{ $t('footer.skip') }}</a>
<div class="glow" aria-hidden="true"></div>

{{-- Nav (sticky). The entry zone: Sign in never hides behind a menu, on phones neither. --}}
<header class="nav">
    <div class="wrap nav__in">
        <a class="brand" href="{{ url('/'.$locale) }}">{!! $app('task', 'check') !!}<span>ventTask</span></a>
        <nav aria-label="{{ $t('nav.main') }}">
            <ul class="nav__links">
                <li><a href="#features">{{ $t('nav.features') }}</a></li>
                <li><a href="#asana">{{ $t('nav.asana') }}</a></li>
                <li><a href="#pricing">{{ $t('nav.pricing') }}</a></li>
                <li><a href="#security">{{ $t('nav.security') }}</a></li>
            </ul>
        </nav>
        <span class="nav__spacer"></span>
        <details class="lang">
            <summary aria-label="{{ $t('nav.language') }}">{{ $i('globe', 14) }}{{ strtoupper($locale) }}{{ $i('chevron-down', 14) }}</summary>
            <ul>
                @foreach ($locales as $l)
                    <li><a href="{{ url('/'.$l['code']) }}" hreflang="{{ $l['code'] }}" lang="{{ $l['code'] }}" @if ($l['code'] === $locale) aria-current="true" @endif>{{ $l['name'] }}</a></li>
                @endforeach
            </ul>
        </details>
        <div class="zone">
            @if ($name !== null)
                <span class="zone__hint">{{ $t('nav.signedInAs', ['name' => $name]) }}</span>
                <a class="btn btn--sm btn--primary" href="/app">{{ $t('nav.open') }}</a>
            @else
                <span class="zone__hint">{{ $t('nav.haveAccount') }}</span>
                <a class="btn btn--sm btn--secondary" href="{{ $signIn }}">{{ $t('nav.signIn') }}</a>
                <a class="btn btn--sm btn--primary" href="{{ $signIn }}">{{ $invited ? $t('nav.acceptInvite') : $t('nav.startFree') }}</a>
            @endif
        </div>
    </div>
</header>

<main id="main">
    {{-- Hero, with the "Welcome back" card on the right. --}}
    <section class="wrap hero" aria-labelledby="hero-title">
        <div class="hero__main">
            <p class="pill"><span class="badge">{{ $t('hero.badge') }}</span>{{ $t('hero.family') }}</p>
            <h1 id="hero-title" class="h1"><span>{{ $t('hero.title1') }}</span><span>{{ $t('hero.title2') }}</span></h1>
            <p class="hero__lead">{{ $t('hero.lead') }}</p>
            <div class="row">
                @if ($name === null)
                    <a class="btn btn--primary" href="{{ $signIn }}">{{ $t('hero.start') }}</a>
                @endif
                <a class="btn btn--secondary" href="#asana">{{ $i('download', 18) }}{{ $t('hero.asana') }}</a>
            </div>
            <ul class="points">
                <li>{{ $i('check', 14) }}{{ $t('hero.point1') }}</li>
                <li>{{ $i('check', 14) }}{{ $t('hero.point2') }}</li>
                <li>{{ $i('check', 14) }}{{ $t('hero.point3') }}</li>
            </ul>
        </div>

        <section id="entry" class="entry" aria-labelledby="entry-title">
            @if ($name !== null)
                <p class="overline">{{ $t('entry.overline') }}</p>
                <h2 id="entry-title" class="entry__title">{{ $t('entry.welcome', ['name' => $name]) }}</h2>
                <p class="lead">{{ $t('entry.openBody') }}</p>
                <a class="btn btn--primary btn--block" href="/app">{{ $t('nav.open') }}</a>
            @else
                <p class="overline">{{ $invited ? $t('entry.invited') : $t('entry.overline') }}</p>
                <h2 id="entry-title" class="entry__title">{{ $t('entry.title') }}</h2>
                <p class="lead">{{ $invited ? $t('entry.invitedBody') : $t('entry.body') }}</p>
                <a class="btn btn--primary btn--block" href="{{ $signIn }}">{{ $i('key', 18) }}{{ $invited ? $t('nav.acceptInvite') : $t('entry.sso') }}</a>
                <p class="or">{{ $t('entry.or') }}</p>
                <a class="btn btn--secondary btn--block" href="{{ $signIn }}">{{ $i('plus', 18) }}{{ $t('entry.create') }}</a>
                <form class="paste" action="/join-link" method="get">
                    {{ $i('link', 14) }}
                    <input name="link" type="url" inputmode="url" autocomplete="off" required placeholder="{{ $t('entry.invitePlaceholder') }}" aria-label="{{ $t('entry.invitePlaceholder') }}" @if ($inviteInvalid) aria-invalid="true" aria-describedby="invite-error" @endif>
                    <button class="btn btn--sm btn--ghost" type="submit">{{ $t('entry.inviteJoin') }}</button>
                </form>
                @if ($inviteInvalid)
                    <p id="invite-error" class="error" role="alert">{{ $t('entry.inviteInvalid') }}</p>
                @endif
                <p class="secured">{{ $i('lock', 12) }}{{ $t('entry.secured') }}</p>
            @endif
        </section>
    </section>

    {{-- Product preview: a board, drawn in HTML (no screenshot to load). --}}
    <div class="wrap">
        <figure class="card preview" aria-label="{{ $t('preview.label') }}" style="margin: 0">
            <div class="preview__bar" aria-hidden="true"><span class="dot"></span><span class="dot"></span><span class="dot"></span><span class="preview__url">{{ $t('preview.address') }}</span></div>
            <div class="board">
                @foreach ([['todo', [['t1', 'docs', 'flag'], ['t2', 'pay', 'calendar']]], ['doing', [['t3', 'mail', 'message'], ['t4', 'sso', 'branch']]], ['review', [['t5', 'sign', 'message']]], ['done', [['t6', 'support', 'check']]]] as [$col, $tasks])
                    <section class="col">
                        <h3>{{ $t('preview.'.$col) }} <span class="count">{{ count($tasks) }}</span></h3>
                        @foreach ($tasks as [$task, $hue, $glyph])
                            <article class="task">
                                <span class="chip" style="--hue: var(--vt-app-{{ $hue }})">{{ $t('preview.'.$col) }}</span>
                                <span>{{ $t('preview.'.$task) }}</span>
                                <span class="task__meta">{{ $i($glyph, 12) }}</span>
                            </article>
                        @endforeach
                    </section>
                @endforeach
            </div>
        </figure>
    </div>

    <div class="wrap" id="security">
        <ul class="proof">
            <li>{{ $i('server') }}{{ $t('proof.eu') }}</li>
            <li>{{ $i('shield') }}{{ $t('proof.gdpr') }}</li>
            <li>{{ $i('globe') }}{{ $t('proof.languages') }}</li>
            <li>{{ $i('key') }}{{ $t('proof.account') }}</li>
            <li>{{ $i('download') }}{{ $t('proof.export') }}</li>
        </ul>
    </div>

    <section id="features" class="section wrap" aria-labelledby="features-title">
        <div class="head">
            <p class="overline">{{ $t('features.overline') }}</p>
            <h2 id="features-title" class="h2">{{ $t('features.title') }}</h2>
            <p class="lead">{{ $t('features.lead') }}</p>
        </div>
        <div class="grid3">
            @foreach ([['target', 'myDay'], ['columns', 'views'], ['zap', 'capture'], ['building', 'workspaces'], ['users', 'roles'], ['paperclip', 'files']] as [$glyph, $key])
                <article class="card feature">
                    <span class="feature__icon">{{ $i($glyph, 18) }}</span>
                    <h3>{{ $t('features.'.$key) }}</h3>
                    <p>{{ $t('features.'.$key.'Body') }}</p>
                </article>
            @endforeach
        </div>
    </section>

    <section id="asana" class="section wrap split" aria-labelledby="asana-title">
        <div class="split__main">
            <p class="overline">{{ $t('asana.overline') }}</p>
            <h2 id="asana-title" class="h2">{{ $t('asana.title') }}</h2>
            <p class="lead">{{ $t('asana.lead') }}</p>
            <div class="row">
                <a class="btn btn--primary" href="{{ $name === null ? $signIn : '/app' }}">{{ $t('asana.start') }}</a>
            </div>
        </div>
        <ol class="steps" aria-label="{{ $t('asana.how') }}">
            @foreach ([1, 2, 3] as $n)
                <li class="card step"><span class="step__n" aria-hidden="true">{{ $n }}</span><span><strong>{{ $t('asana.step'.$n) }}</strong><span>{{ $t('asana.step'.$n.'Body') }}</span></span></li>
            @endforeach
        </ol>
    </section>

    <section class="section wrap" aria-labelledby="languages-title">
        <div class="head">
            <p class="overline">{{ $t('languages.overline') }}</p>
            <h2 id="languages-title" class="h2">{{ $t('languages.title') }}</h2>
            <p class="lead">{{ $t('languages.lead') }}</p>
        </div>
        <div class="grid5">
            @foreach ($locales as $l)
                <a class="card lang-card" href="{{ url('/'.$l['code']) }}" hreflang="{{ $l['code'] }}" lang="{{ $l['code'] }}">
                    <span class="kbd">{{ strtoupper($l['code']) }}</span>
                    <strong>{{ $l['name'] }}</strong>
                    <span>{{ $l['myDay'] }}</span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- Billing is on the backlog (owner's decision, 2026-11-28): every feature free, no invented prices. --}}
    <section id="pricing" class="section wrap" aria-labelledby="pricing-title">
        <div class="head">
            <p class="overline">{{ $t('pricing.overline') }}</p>
            <h2 id="pricing-title" class="h2">{{ $t('pricing.title') }}</h2>
            <p class="lead">{{ $t('pricing.lead') }}</p>
        </div>
        <article class="card plan">
            <h3 class="entry__title">{{ $t('pricing.plan') }}</h3>
            <p class="plan__price"><strong>{{ $t('pricing.price') }}</strong><span>{{ $t('pricing.per') }}</span></p>
            <a class="btn btn--primary btn--block" href="{{ $name === null ? $signIn : '/app' }}">{{ $name === null ? $t('pricing.cta') : $t('nav.open') }}</a>
            <ul class="ticks">
                @foreach (['f1', 'f2', 'f3', 'f4'] as $f)
                    <li>{{ $i('check', 14) }}{{ $t('pricing.'.$f) }}</li>
                @endforeach
            </ul>
        </article>
        <p class="note">{{ $t('pricing.note') }}</p>
    </section>

    <section class="section wrap" aria-labelledby="family-title">
        <div class="head">
            <p class="overline">{{ $t('family.overline') }}</p>
            <h2 id="family-title" class="h2">{{ $t('family.title') }}</h2>
            <p class="lead">{{ $t('family.lead') }}</p>
        </div>
        <ul class="apps">
            @foreach ([['sso', 'key', 'ventSSO'], ['pay', 'wallet', 'ventPay'], ['mail', 'mail', 'ventMail'], ['cookie', 'cookie', 'ventCookie'], ['sec', 'shield', 'ventSec'], ['hub', 'grid', 'ventHub']] as [$appKey, $glyph, $label])
                <li>{!! $app($appKey, $glyph) !!}{{ $label }}</li>
            @endforeach
        </ul>
    </section>

    <section class="wrap" aria-labelledby="cta-title">
        <div class="card final">
            <div>
                <h2 id="cta-title">{{ $t('cta.title') }}</h2>
                <p class="lead">{{ $t('cta.lead') }}</p>
            </div>
            <div class="row">
                @if ($name !== null)
                    <a class="btn btn--primary" href="/app">{{ $t('nav.open') }}</a>
                @else
                    <a class="btn btn--secondary" href="{{ $signIn }}">{{ $t('nav.signIn') }}</a>
                    <a class="btn btn--primary" href="{{ $signIn }}">{{ $invited ? $t('nav.acceptInvite') : $t('nav.startFree') }}</a>
                @endif
            </div>
        </div>
    </section>
</main>

<footer class="footer">
    <div class="wrap footer__grid">
        <div>
            <a class="brand" href="{{ url('/'.$locale) }}">{!! $app('task', 'check') !!}<span>ventTask</span></a>
            <p>{{ $t('footer.rights') }}</p>
        </div>
        <div>
            <h2>{{ $t('footer.product') }}</h2>
            <ul>
                <li><a href="#features">{{ $t('nav.features') }}</a></li>
                <li><a href="#pricing">{{ $t('nav.pricing') }}</a></li>
                <li><a href="#asana">{{ $t('nav.asana') }}</a></li>
            </ul>
        </div>
        <div>
            <h2>{{ $t('footer.company') }}</h2>
            <ul>
                <li><a href="https://ventureco.group" rel="noopener">Venture Co Group</a></li>
                <li><a href="mailto:support@ventureco.app">{{ $t('footer.contact') }}</a></li>
                <li><a href="mailto:support@ventureco.app">{{ $t('footer.support') }}</a></li>
            </ul>
        </div>
        <div>
            <h2>{{ $t('footer.legal') }}</h2>
            <ul>
                <li><a href="{{ url('/legal/terms/'.$locale) }}">{{ $t('footer.terms') }}</a></li>
                <li><a href="{{ url('/legal/privacy/'.$locale) }}">{{ $t('footer.privacy') }}</a></li>
                <li><a href="{{ url('/legal/dpa/'.$locale) }}">{{ $t('footer.dpa') }}</a></li>
                @if (\App\Modules\Platform\Application\Support\VentCookie::configured())
                    <li><a href="#" data-vc-open>{{ $t('footer.cookies') }}</a></li>
                @endif
            </ul>
        </div>
        <div>
            <h2>{{ $t('footer.language') }}</h2>
            <ul>
                @foreach ($locales as $l)
                    <li><a href="{{ url('/'.$l['code']) }}" hreflang="{{ $l['code'] }}" lang="{{ $l['code'] }}">{{ $l['name'] }}</a></li>
                @endforeach
            </ul>
        </div>
    </div>
</footer>

{{-- Phones: the entry zone stays at hand in a sticky bar (Figma 125:12347). --}}
<div class="mbar">
    @if ($name !== null)
        <a class="btn btn--primary" href="/app">{{ $t('nav.open') }}</a>
    @else
        <a class="btn btn--secondary" href="{{ $signIn }}">{{ $t('mobile.signIn') }}</a>
        <a class="btn btn--primary" href="{{ $signIn }}">{{ $invited ? $t('nav.acceptInvite') : $t('mobile.start') }}</a>
    @endif
</div>
</body>
</html>
