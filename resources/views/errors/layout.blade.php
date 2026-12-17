<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Terjadi Gangguan') — {{ config('dmi.short', 'Dharma Masagi') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/dmi-brand-mark.png') }}">
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}?v={{ filemtime(public_path('css/dmi.css')) }}">
    {{-- Gaya halaman galat berdiri sendiri: tidak bergantung pada database,
         sesi, auth, maupun layout situs. Inline style diizinkan CSP saat ini
         (style-src 'self' 'unsafe-inline'); tidak ada font eksternal. --}}
    <style>
        :root {
            color-scheme: light;
            --error-paper: #f5f0e6;
            --error-card: #fdfbf7;
            --error-ink: #0e1f38;
            --error-soft: #3e4f69;
            --error-muted: #556173;
            --error-accent: #e05a1e;
            --error-line: #dfd5c3;
        }

        * { box-sizing: border-box; }

        body.error-page {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 32px 20px;
            background:
                radial-gradient(circle at 14% 12%, rgba(224, 90, 30, 0.14), transparent 42%),
                radial-gradient(circle at 86% 88%, rgba(14, 31, 56, 0.12), transparent 46%),
                var(--error-paper);
            color: var(--error-ink);
            font-family: "DM Sans", ui-sans-serif, system-ui, -apple-system, sans-serif;
            line-height: 1.6;
        }

        .error-shell {
            width: 100%;
            max-width: 620px;
            padding: 40px 36px 34px;
            background: var(--error-card);
            border: 1px solid var(--error-line);
            border-radius: 22px;
            box-shadow: 0 24px 64px rgba(10, 22, 40, 0.16);
            text-align: center;
        }

        .error-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 26px;
            font-family: "Plus Jakarta Sans", ui-sans-serif, system-ui, sans-serif;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: var(--error-soft);
        }

        .error-brand__mark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            border-radius: 11px;
            background: var(--error-ink);
            color: #f5f0e6;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.08em;
        }

        .error-code {
            margin: 0;
            font-family: "JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: clamp(64px, 16vw, 104px);
            font-weight: 700;
            line-height: 1;
            letter-spacing: -0.04em;
            color: var(--error-accent);
        }

        .error-shell h1 {
            margin: 14px 0 10px;
            font-family: "Plus Jakarta Sans", ui-sans-serif, system-ui, sans-serif;
            font-size: clamp(22px, 4vw, 30px);
            line-height: 1.25;
            color: var(--error-ink);
        }

        .error-message {
            margin: 0 auto 24px;
            max-width: 46ch;
            font-size: 14.5px;
            color: var(--error-soft);
        }

        .error-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 10px;
        }

        .error-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 0 20px;
            border-radius: 11px;
            border: 1px solid var(--error-line);
            background: transparent;
            color: var(--error-ink);
            font-family: inherit;
            font-size: 13.5px;
            font-weight: 600;
            text-decoration: none;
            transition: background 0.15s ease, border-color 0.15s ease;
        }

        .error-btn:hover { background: #eae2d3; border-color: #c9bda7; }

        .error-btn--primary {
            border-color: transparent;
            background: var(--error-ink);
            color: #fdfbf7;
        }

        .error-btn--primary:hover { background: #183157; border-color: transparent; }

        .error-btn:focus-visible {
            outline: 2px solid var(--error-accent);
            outline-offset: 2px;
        }

        .error-foot {
            margin: 24px 0 0;
            font-size: 12px;
            color: var(--error-muted);
        }

        .error-foot a { color: var(--error-accent); }

        @media (max-width: 520px) {
            .error-shell { padding: 30px 22px 26px; border-radius: 18px; }
            .error-btn { width: 100%; }
        }
    </style>
</head>
<body class="error-page">
    <main class="error-shell" id="konten">
        <div class="error-brand">
            <span class="error-brand__mark" aria-hidden="true">DMI</span>
            <span>{{ config('dmi.short', 'Dharma Masagi') }}</span>
        </div>

        <p class="error-code" aria-hidden="true">@yield('code', '500')</p>
        <h1>@yield('heading', 'Terjadi Gangguan')</h1>
        <p class="error-message">@yield('message', 'Coba beberapa saat lagi, lalu muat ulang halaman ini.')</p>

        <div class="error-actions">
            <a class="error-btn error-btn--primary" href="{{ url('/') }}">Kembali ke Beranda</a>
            @hasSection('secondary_action')
                @yield('secondary_action')
            @endif
        </div>

        <p class="error-foot">
            Butuh bantuan? Hubungi admin Dharma Masagi melalui halaman
            <a href="{{ url('/kontak') }}">Kontak</a>.
        </p>
    </main>
</body>
</html>
