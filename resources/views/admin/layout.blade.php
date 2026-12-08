<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Panel Admin') — {{ config('dmi.short') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/dmi-brand-mark.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" >
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap"></noscript>
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}?v={{ filemtime(public_path('css/dmi.css')) }}">
    {{-- Gaya panel admin dipisah dari bundel publik agar struktur UI admin
         tidak terbaca tanpa login. --}}
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}?v={{ filemtime(public_path('css/admin.css')) }}">
    <script nonce="@cspNonce">
    // Aksi generik pengganti atribut inline (CSP tanpa 'unsafe-inline').
    document.addEventListener('change', function (ev) {
        var el = ev.target;
        if (el && el.hasAttribute && el.hasAttribute('data-auto-submit') && el.form) {
            el.form.submit();
        }
    }, true);
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        var msg = form && form.getAttribute ? form.getAttribute('data-confirm') : null;
        if (msg && !window.confirm(msg)) {
            ev.preventDefault();
        }
    }, true);
    document.addEventListener('error', function (ev) {
        var img = ev.target;
        if (!img || img.tagName !== 'IMG') return;
        if (img.hasAttribute('data-monogram-fallback')) {
            var box = img.parentNode;
            if (box) box.textContent = box.getAttribute('data-monogram') || '';
        } else if (img.hasAttribute('data-remove-on-error')) {
            img.remove();
        }
    }, true);
        (function () {
            try {
                var saved = localStorage.getItem('dmi_theme');
                var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (saved === 'dark' || (!saved && prefersDark)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
</head>
<body>
@php
    $navCounts = $adminNavCounts ?? ['pending' => 0, 'intake' => 0, 'enrolled' => 0, 'partners' => 0, 'inquiries' => 0];
@endphp

<div class="admin-shell" data-testid="admin-panel-root">
    <aside class="admin-side" aria-label="Navigasi Panel Admin">
        <div class="admin-side__brand">
            <a href="{{ route('admin.dashboard') }}" class="admin-side__brand-left">
                <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="Dharma Masagi" class="admin-side__brand-logo">
                <div style="min-width: 0;">
                    <b>Admin TUK</b>
                    <small>{{ config('dmi.tuk') }}</small>
                </div>
            </a>
            <a href="{{ route('home') }}" class="admin-side__mobile-exit">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>
                </svg>
                <span>Situs</span>
            </a>
        </div>

        <nav class="admin-nav" aria-label="Navigasi Panel Admin">
            <a href="{{ route('admin.dashboard') }}"
               class="admin-nav__link {{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/>
                        <rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>
                    </svg>
                    <span>Ringkasan</span>
                </span>
            </a>

            <a href="{{ route('admin.registrations') }}"
               class="admin-nav__link {{ request()->routeIs('admin.registrations*') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                        <path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                    </svg>
                    <span>Antrean Pendaftaran</span>
                </span>
                @if(($navCounts['intake'] ?? $navCounts['pending'] ?? 0) > 0)
                    <span class="admin-nav__count">{{ $navCounts['intake'] ?? $navCounts['pending'] }}</span>
                @endif
            </a>

            <a href="{{ route('admin.enrolled') }}"
               class="admin-nav__link {{ request()->routeIs('admin.enrolled*') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/>
                        <path d="M3 10h18"/><path d="m9 16 2 2 4-4"/>
                    </svg>
                    <span>Peserta Enrolled</span>
                </span>
                @if(($navCounts['enrolled'] ?? 0) > 0)
                    <span class="admin-nav__count">{{ $navCounts['enrolled'] }}</span>
                @endif
            </a>

            <a href="{{ route('admin.programs') }}"
               class="admin-nav__link {{ request()->routeIs('admin.programs*') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/>
                        <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>
                    </svg>
                    <span>Katalog &amp; Batch</span>
                </span>
            </a>

            <a href="{{ route('admin.certificates') }}"
               class="admin-nav__link {{ request()->routeIs('admin.certificates*') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>
                    </svg>
                    <span>Sertifikat BNSP</span>
                </span>
            </a>

            <a href="{{ route('admin.partners') }}"
               class="admin-nav__link {{ request()->routeIs('admin.partners*') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18Z"/>
                        <path d="M6 12H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"/>
                        <path d="M18 9h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-2"/>
                        <path d="M10 6h4"/><path d="M10 10h4"/><path d="M10 14h4"/><path d="M10 18h4"/>
                    </svg>
                    <span>Mitra Institusi</span>
                </span>
                @if(($navCounts['partners'] ?? 0) > 0)
                    <span class="admin-nav__count">{{ $navCounts['partners'] }}</span>
                @endif
            </a>

            <a href="{{ route('admin.inquiries') }}"
               class="admin-nav__link {{ request()->routeIs('admin.inquiries*') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/>
                        <path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>
                    </svg>
                    <span>Pesan &amp; Akses</span>
                </span>
                @if(($navCounts['inquiries'] ?? 0) > 0)
                    <span class="admin-nav__count">{{ $navCounts['inquiries'] }}</span>
                @endif
            </a>
            <a href="{{ route('admin.audit') }}"
               class="admin-nav__link {{ request()->routeIs('admin.audit') ? 'is-active' : '' }}">
                <span class="admin-nav__label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>
                    </svg>
                    <span>Jejak Audit</span>
                </span>
            </a>
        </nav>

        <div class="admin-side__foot">
            <div class="admin-side__user-email" title="{{ auth()->user()?->email }}">{{ auth()->user()?->email }}</div>
            <div class="admin-side__live">Database Live</div>

            <div class="admin-side__actions">
                <a href="{{ route('home') }}" class="admin-pill-btn admin-pill-btn--full">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>
                    </svg>
                    <span>Situs Publik</span>
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="admin-pill-btn admin-pill-btn--logout" title="Keluar" aria-label="Keluar dari akun admin">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/>
                        </svg>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <div class="admin-workspace">
        <header class="admin-topbar">
            <div class="admin-topbar__left">
                <span class="admin-topbar__crumb">Panel Admin</span>
                <span class="admin-topbar__sep">/</span>
                <h1 class="admin-topbar__title">@yield('tab_label', 'Ringkasan')</h1>
            </div>

            <div class="admin-topbar__right">
                <span class="admin-topbar__status">Sesi Aktif (Database Live)</span>
                <button type="button" class="admin-icon-btn" data-theme-toggle title="Ubah Mode Gelap/Terang" aria-label="Ubah Mode Gelap/Terang">
                    <svg class="admin-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>
                    </svg>
                    <svg class="admin-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/>
                        <path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/>
                        <path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>
                    </svg>
                </button>
                <a href="{{ route('home') }}" class="admin-pill-btn admin-topbar__back">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>
                    </svg>
                    <span>Kembali ke Situs</span>
                </a>
            </div>
        </header>

        <main class="admin-main">
            @include('partials.flash')
            @yield('admin_content')
        </main>
    </div>
</div>

@stack('modals')

<script nonce="@cspNonce">
    (function () {
        var timer = null;
        document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                var root = document.documentElement;
                var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                var rect = btn.getBoundingClientRect();
                var x = (e && e.clientX) ? e.clientX : (rect.left + rect.width / 2);
                var y = (e && e.clientY) ? e.clientY : (rect.top + rect.height / 2);
                var maxR = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
                root.style.setProperty('--theme-x', x + 'px');
                root.style.setProperty('--theme-y', y + 'px');
                root.style.setProperty('--theme-r', maxR + 'px');

                var apply = function () {
                    var isDark = root.classList.toggle('dark');
                    try { localStorage.setItem('dmi_theme', isDark ? 'dark' : 'light'); } catch (err) {}
                };

                if (!reduced && typeof document.startViewTransition === 'function') {
                    document.startViewTransition(apply);
                    return;
                }

                root.classList.add('theme-transitioning');
                clearTimeout(timer);
                timer = setTimeout(function () {
                    root.classList.remove('theme-transitioning');
                }, 360);
                apply();
            });
        });
    })();
</script>
@stack('scripts')
</body>
</html>
