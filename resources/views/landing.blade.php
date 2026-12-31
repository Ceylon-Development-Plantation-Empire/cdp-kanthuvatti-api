<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#1A0B0D">
    <title>CREDIN</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}">
</head>
<body>
    <div class="ambient" aria-hidden="true"></div>

    <div class="scene" aria-hidden="true">
        {{-- Lattice after a stone jali screen: two squares turned over each other --}}
        <svg class="jali" width="100%" height="100%">
            <defs>
                <pattern id="jali" width="96" height="96" patternUnits="userSpaceOnUse">
                    <path d="M24 24H72V72H24ZM48 14L82 48L48 82L14 48ZM48 0V14M48 82V96M0 48H14M82 48H96"/>
                </pattern>
            </defs>
            <rect width="100%" height="100%" fill="url(#jali)"/>
        </svg>

        @foreach (['one', 'two'] as $corner)
            <svg class="rosette {{ $corner }}" viewBox="-100 -100 200 200">
                <circle r="96"/><circle r="70"/><circle r="30"/>
                @for ($a = 0; $a < 360; $a += 30)
                    <path transform="rotate({{ $a }})" d="M0 -96C16 -80 16 -62 0 -46C-16 -62 -16 -80 0 -96ZM0 -46L14 -28L0 -10L-14 -28Z"/>
                @endfor
            </svg>
        @endforeach

        <div class="floor"><div></div></div>

        @include('partials.india-map')

        <div class="rails">
            <i class="h" style="--p:14%;--d:17s;--w:-2s"></i>
            <i class="h red" style="--p:31%;--d:23s;--w:-11s"></i>
            <i class="h" style="--p:73%;--d:19s;--w:-7s"></i>
            <i class="h red" style="--p:88%;--d:27s;--w:-20s"></i>
            <i class="v red" style="--p:9%;--d:21s;--w:-5s"></i>
            <i class="v" style="--p:27%;--d:29s;--w:-16s"></i>
            <i class="v" style="--p:78%;--d:25s;--w:-9s"></i>
            <i class="v red" style="--p:92%;--d:18s;--w:-13s"></i>
        </div>

        <canvas id="dust"></canvas>
        <div class="halo"></div>
    </div>

    <main>
        <h1 class="sr-only">CREDIN</h1>

        {{-- The wordmark is drawn here, not set in a font. Without JavaScript it shows as it is. --}}
        <svg id="stage" viewBox="-90 -200 867 500" aria-hidden="true" focusable="false">
            <g id="wordmark" fill="#FFFFFF">
                <path data-letter="C" d="M40 0H132L112 26H42Q32 26 32 36V64Q32 74 42 74H132L112 100H40C14 100 0 84 0 60V40C0 16 14 0 40 0Z" transform="translate(0)"/>
                <g data-letter="R" transform="translate(141)">
                    <path d="M20 0H88C112 0 128 15 128 37C128 53 118 66 103 72L129 100H91L68 74H40L5 44H88Q96 44 96 35T88 26H0Z"/>
                </g>
                <path data-letter="E" d="M0 0H112L93 26H30V37H103L85 63H30V74H112L93 100H0Z" transform="translate(278)"/>
                <path data-letter="D" d="M0 0H86C114 0 132 20 132 50S114 100 86 100H0ZM32 26V74H84Q100 74 100 50T84 26Z" fill-rule="evenodd" transform="translate(399)"/>
                <path data-letter="I" d="M20 0H32V1.4L0 43V26ZM0 50L32 8.4V18.4L0 60ZM0 67L32 25.4V74L13 100H0Z" transform="translate(540)"/>
                <path data-letter="N" d="M0 100V0H36L88 56V0H120V100H86L32 42V100Z" transform="translate(581)"/>
                {{-- The play triangle that stands in for the R's stem --}}
                <path data-letter="play" d="M141 54L174 75.5L141 97Z"/>
            </g>
        </svg>
    </main>

    <div class="badge">
        <p class="status" id="status" role="status" data-state="checking" data-health="{{ request()->getBaseUrl() }}/health">
            <i aria-hidden="true"></i><span>CONNECTING</span>
        </p>
        @if (config('app.version'))
            <p class="version">CREDIN v{{ config('app.version') }}</p>
        @endif
    </div>

    <script src="{{ asset('js/gsap.min.js') }}" defer></script>
    <script src="{{ asset('js/landing.js') }}" defer></script>
</body>
</html>
