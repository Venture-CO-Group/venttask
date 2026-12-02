@php
    use App\Modules\Platform\Application\Support\Icons;
    $i = fn (string $name, int $size = 16) => new \Illuminate\Support\HtmlString(Icons::svg($name, $size));
    $brand = '<span class="pb-brand">ventTask</span>';
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" data-theme="{{ $theme }}" @if ($themeAuto) data-theme-auto @endif>
<head>
    <meta charset="utf-8">
    {{-- M7.9 (ADR-0023): no ventCookie loader, no app bundle, no Reverb — the URL is the secret and the page sets no cookies. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $board['project'] ?? $t('meta.title') }}</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @vite(['resources/css/public-board.css', 'resources/js/public-board.ts'])
</head>
<body>
@if ($board === null)
    {{-- Dev note 5 (Figma 177:28182): one page for every failure — nothing tells the reasons apart. --}}
    <main id="main" class="pb-missing">
        <span class="pb-missing__icon" aria-hidden="true">{{ $i('link', 24) }}</span>
        <h1 class="pb-missing__title">{{ $t('missing.title') }}</h1>
        <p class="pb-missing__body">{{ $t('missing.body') }}</p>
        <p class="pb-foot"><span>{{ $rich('madeWith', ['app' => $slot], $brand) }}</span></p>
    </main>
@else
    <a class="pb-skip" href="#main">{{ $t('skip') }}</a>
    <header class="pb-top">
        <span class="pb-appicon" aria-hidden="true">{{ $i('check', 17) }}</span>
        <div class="pb-heading">
            <h1 class="pb-title">{{ $board['project'] }}</h1>
            @php $when = '<time datetime="'.e($board['updated_at']).'" data-relative>'.e($stamp($board['updated_at'])).'</time>'; @endphp
            <p class="pb-meta pb-meta--wide">{{ $rich('updated', ['workspace' => $board['workspace'], 'when' => $slot], $when) }}</p>
            <p class="pb-meta pb-meta--narrow">{{ $rich('updatedReadOnly', ['when' => $slot], $when) }}</p>
        </div>
        <span class="pb-badge">{{ $t('readOnly') }}</span>
    </header>

    <main id="main" class="pb-board" data-board>
        @foreach ($board['sections'] as $section)
            <details class="pb-column" open @if ($section['done']) data-column-done @endif>
                <summary class="pb-column__head">
                    <span class="pb-column__chevron" aria-hidden="true">{{ $i('chevron-down', 12) }}</span>
                    <h2 class="pb-column__name">{{ $section['name'] ?? $t('noSection') }}</h2>
                    <span class="pb-column__count" aria-label="{{ $t('tasks', ['count' => $section['count']]) }}">{{ $section['count'] }}</span>
                </summary>
                @if ($section['tasks'] === [])
                    <p class="pb-empty">{{ $t('empty') }}</p>
                @else
                    <ul class="pb-cards">
                        @foreach ($section['tasks'] as $task)
                            <li class="pb-card" @if ($task['done']) data-done @endif>
                                <p class="pb-card__title">
                                    @if ($task['done'])<span class="pb-card__check">{{ $i('check', 14) }}<span class="pb-sr">{{ $t('done') }}</span></span>@endif
                                    <span>{{ $task['title'] }}</span>
                                </p>
                                @if ($task['due'] !== null || $task['labels'] !== [] || $task['assignees'] !== [])
                                    <div class="pb-card__meta">
                                        @if ($task['due'] !== null)
                                            <span class="pb-due">{{ $i('calendar', 12) }}<span class="pb-sr">{{ $t('due') }}</span><time datetime="{{ $task['due']['date'] }}" @if ($task['due']['timed']) data-timed @endif>{{ $day($task['due']['date']) }}</time></span>
                                        @endif
                                        @foreach ($task['labels'] as $label)
                                            <span class="pb-label" style="--tag: var(--vt-app-{{ $label['color'] }})">{{ $label['name'] }}</span>
                                        @endforeach
                                        @if ($task['assignees'] !== [])
                                            <span class="pb-people" role="group" aria-label="{{ $t('assignees') }}">
                                                @foreach ($task['assignees'] as $initials)
                                                    <span class="pb-avatar">{{ $initials }}</span>
                                                @endforeach
                                                @if ($task['more'] > 0)
                                                    <span class="pb-avatar pb-avatar--more">{{ $t('more', ['count' => $task['more']]) }}</span>
                                                @endif
                                            </span>
                                        @endif
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </details>
        @endforeach
    </main>

    <footer class="pb-foot">
        <span>{{ $rich('madeWith', ['app' => $slot], $brand) }}</span>
        <a class="pb-foot__own" href="/" rel="noreferrer">{{ $t('createOwn') }}</a>
    </footer>
@endif
</body>
</html>
