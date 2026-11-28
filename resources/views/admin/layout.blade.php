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
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap">
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}?v={{ filemtime(public_path('css/dmi.css')) }}">
    <script>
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
    $navCounts = $adminNavCounts ?? ['pending' => 0, 'inquiries' => 0];
@endphp

<div class="admin-shell">
    <div class="admin-backdrop" id="adminSidebarBackdrop"></div>

    <aside class="admin-side" id="adminSidebar" aria-label="Navigasi panel admin">
        <div class="admin-side__brand">
            <a href="{{ route('admin.dashboard') }}" class="admin-side__brand-left">
                <span class="admin-side__brand-mark">
                    <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="Logo {{ config('dmi.short') }}">
                </span>
                <span>
                    <b>Admin TUK</b>
                    <small>{{ config('dmi.tuk') }}</small>
                </span>
            </a>
            <button type="button" class="admin-side__close" id="adminSidebarClose" aria-label="Tutup menu admin">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                </svg>
            </button>
        </div>

        <nav class="admin-nav">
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
                    <span>Pendaftaran</span>
                </span>
                @if(($navCounts['pending'] ?? 0) > 0)
                    <span class="admin-nav__count">{{ $navCounts['pending'] }}</span>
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
        </nav>

        <div class="admin-side__foot">
            <div class="admin-side__user">
                <div class="admin-side__user-email" title="{{ auth()->user()?->email }}">{{ auth()->user()?->email }}</div>
                <div class="admin-side__live">
                    <span class="admin-side__dot"></span>
                    <span>DATABASE LIVE</span>
                </div>
            </div>

            <div class="admin-side__actions">
                <a href="{{ route('home') }}" class="admin-pill-btn admin-pill-btn--full">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>
                    </svg>
                    <span>Situs Publik</span>
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="admin-pill-btn" style="width: 36px; padding: 0;" title="Keluar" aria-label="Keluar dari akun admin">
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
                <button type="button" class="admin-topbar__menu-btn" id="adminSidebarOpen" aria-label="Buka menu navigasi admin">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/>
                    </svg>
                </button>
                <span class="admin-topbar__crumb">Panel Admin</span>
                <span class="admin-topbar__crumb">/</span>
                <span class="admin-topbar__title">@yield('tab_label', 'Ringkasan')</span>
            </div>

            <div class="admin-topbar__right">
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
                <a href="{{ route('home') }}" class="admin-pill-btn">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>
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

<script>
    (function () {
        document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var isDark = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('dmi_theme', isDark ? 'dark' : 'light'); } catch (e) {}
            });
        });

        var sidebar = document.getElementById('adminSidebar');
        var backdrop = document.getElementById('adminSidebarBackdrop');
        var openBtn = document.getElementById('adminSidebarOpen');
        var closeBtn = document.getElementById('adminSidebarClose');

        function setSidebar(open) {
            if (!sidebar || !backdrop) return;
            sidebar.classList.toggle('is-open', open);
            backdrop.classList.toggle('is-open', open);
        }

        if (openBtn) openBtn.addEventListener('click', function () { setSidebar(true); });
        if (closeBtn) closeBtn.addEventListener('click', function () { setSidebar(false); });
        if (backdrop) backdrop.addEventListener('click', function () { setSidebar(false); });
    })();
</script>
@stack('scripts')
</body>
</html>
