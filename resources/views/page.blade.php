@php
    $say = \Illuminate\Support\Facades\File::json(resource_path('theme/messages.json'))[$language];
    $isOriginal = request()->boolean('original');
@endphp
<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $language === 'fa-IR' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $text['title'] }} - {{ $site }}</title>
    <style>
        :root { color-scheme: light dark; --text: #1f2328; --quiet: #5f6873; --line: #d9dee4; --page: #fff; --link: #0b5cad; }
        @media (prefers-color-scheme: dark) { :root { --text: #e6e8eb; --quiet: #a0a8b1; --line: #363c43; --page: #16181b; --link: #7cb8f5; } }
        body { margin: 0; padding: 0 1.25rem 4rem; color: var(--text); background: var(--page); font: 1.0625rem/1.7 system-ui, sans-serif; overflow-wrap: anywhere; }
        header, main { max-width: 42rem; margin: 0 auto; }
        header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem 1.5rem; padding: 1rem 0; border-bottom: 1px solid var(--line); font-size: .9375rem; }
        header a { color: inherit; text-decoration: none; }
        header a:hover { text-decoration: underline; }
        header > a { display: flex; align-items: center; gap: .6rem; font-weight: 600; }
        header img { height: 1.75rem; }
        nav { display: flex; flex-wrap: wrap; gap: .25rem 1.25rem; color: var(--quiet); }
        nav [aria-current] { color: var(--text); font-weight: 600; }
        h1 { margin: 2.5rem 0 .25rem; font-size: 2rem; line-height: 1.25; }
        h2 { margin: 2.25rem 0 .5rem; font-size: 1.3rem; line-height: 1.35; }
        h3 { margin: 1.75rem 0 .5rem; font-size: 1.1rem; }
        a { color: var(--link); }
        .about { margin: 0 0 2rem; color: var(--quiet); font-size: .9375rem; }
        img { max-width: 100%; }
        table { display: block; overflow-x: auto; border-collapse: collapse; }
        th, td { padding: .4rem .75rem; border: 1px solid var(--line); text-align: start; }
        pre { overflow-x: auto; }
        @media print { header { display: none; } }
    </style>
</head>
<body>
    <header>
        <a href="/">@if($logo)<img src="{{ $logo }}" alt="">@endif{{ $site }}</a>
        @if(count($links) > 1)
            <nav>
                @foreach($links as $slug => $title)
                    <a href="/{{ $slug }}?lang={{ $language }}" @if($slug === $page->slug) aria-current="page" @endif>{{ $title }}</a>
                @endforeach
            </nav>
        @endif
    </header>
    <main>
        <h1 lang="{{ $text['language'] }}">{{ $text['title'] }}</h1>
        <p class="about">
            {{ str_replace('{date}', date('Y-m-d', $page->updated_at), $say['updated']) }}
            @if(isset($text['edited']))
                <br>{{ $text['edited'] ? '' : $say['machine'] }} <a href="?lang={{ $language }}&amp;original=1">{{ $say['showOriginal'] }}</a>
            @elseif($isOriginal && $page->language !== $language)
                <br><a href="?lang={{ $language }}">{{ $say['showTranslation'] }}</a>
            @endif
        </p>
        <div lang="{{ $text['language'] }}" dir="auto">{!! $html !!}</div>
    </main>
</body>
</html>
