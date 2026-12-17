@php
    $dmi ??= config('dmi');
    $routeName = request()->route()?->getName();
    $isHome = $routeName === 'home';
    $homePrefix = $isHome ? '' : url('/');
    $user = auth()->user();
    // Satu sumber kebenaran otoritas: Admin::grantsAdmin() (role admin DAN
    // baris allowlist ber-uid sama). Sebelumnya layout ini menyusun ulang
    // syaratnya sendiri dengan `email OR uid`, sehingga tampilan "masuk sebagai
    // admin" bisa berbeda dari gerbang yang sebenarnya menolak.
    $isAdminUser = $user !== null && \App\Models\Admin::grantsAdmin($user);
    // SEO Wave 42: URL absolut dari config('app.url') (bukan host request —
    // host header palsu tak boleh mengotori canonical/og/sitemap). Halaman
    // noindex (auth/verifikasi) tidak kebagian blok publik ini.
    $seoBase = rtrim((string) config('app.url'), '/');
    $seoPath = '/'.ltrim((string) request()->decodedPath(), '/');
    $seoCanonical = $seoBase.($seoPath === '/' ? '/' : rtrim($seoPath, '/'));
    $seoNoindex = view()->hasSection('robots') && str_contains((string) view()->yieldContent('robots'), 'noindex');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="@yield('description', $dmi['intro'])">
    @hasSection('robots')
        <meta name="robots" content="@yield('robots')">
    @endif
    @unless($seoNoindex)
    <link rel="canonical" href="{{ $seoCanonical }}">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:site_name" content="{{ $dmi['short'] }}">
    <meta property="og:locale" content="id_ID">
    <meta property="og:title" content="@yield('title', $dmi['name'])">
    <meta property="og:description" content="@yield('description', $dmi['intro'])">
    <meta property="og:url" content="{{ $seoCanonical }}">
    <meta property="og:image" content="{{ $seoBase }}/images/dmi-brand-mark.png">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="@yield('title', $dmi['name'])">
    <meta name="twitter:description" content="@yield('description', $dmi['intro'])">
    @endunless
    <title>@yield('title', $dmi['name'])</title>
    <link rel="icon" href="{{ asset('images/dmi-brand-mark.png') }}" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..700;1,9..40,400..700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" >
    <script src="{{ asset('js/theme.js') }}?v={{ filemtime(public_path('js/theme.js')) }}"></script>
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}?v={{ filemtime(public_path('css/dmi.css')) }}">
    <script type="speculationrules" nonce="@cspNonce">
    {
        "prerender": [
            {
                "where": {
                    "and": [
                        { "href_matches": "/*" },
                        { "not": { "href_matches": "/admin*" } },
                        { "not": { "href_matches": "/keluar*" } },
                        { "not": { "href_matches": "/daftar*" } },
                        { "not": { "href_matches": "/daftar-akun*" } },
                        { "not": { "href_matches": "/masuk*" } },
                        { "not": { "href_matches": "/lupa-password*" } },
                        { "not": { "href_matches": "/reset-password*" } },
                        { "not": { "href_matches": "/akun*" } },
                        { "not": { "href_matches": "/email/*" } },
                        { "not": { "href_matches": "/verifikasi*" } },
                        { "not": { "selector_matches": "[data-no-prerender]" } }
                    ]
                },
                "eagerness": "moderate"
            }
        ],
        "prefetch": [
            {
                "where": {
                    "and": [
                        { "href_matches": "/verifikasi?*" },
                        { "not": { "selector_matches": "[data-no-prerender]" } }
                    ]
                },
                "eagerness": "conservative"
            }
        ]
    }
    </script>
@yield('ldjson')
</head>
<body>
<a class="skip-link" href="#konten">Langsung ke konten</a>

<header id="top" class="site-header">
    <div class="wrap site-header__inner">
        <a class="brand" href="{{ $isHome ? '#top' : route('home') }}" aria-label="PT Dharma Masagi Indonesia, beranda">
            <span class="brand__mark">
                <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="Logo PT Dharma Masagi Indonesia">
            </span>
            <span class="brand__name">{{ $dmi['short'] }}</span>
        </a>

        <nav class="nav" aria-label="Navigasi utama">
            <a href="{{ $homePrefix }}#tentang">Profil</a>
            <a href="{{ $homePrefix }}#layanan">Layanan</a>
            <a href="{{ $homePrefix }}#katalog" class="{{ in_array($routeName, ['katalog', 'program'], true) ? 'is-active' : '' }}">Katalog</a>
            <a href="{{ $homePrefix }}#verifikasi" class="{{ $routeName === 'verifikasi' ? 'is-active' : '' }}">Verifikasi</a>
            <a href="{{ $homePrefix }}#kontak" class="{{ $routeName === 'kontak' ? 'is-active' : '' }}">Kontak</a>
        </nav>

        <div class="header-actions">
            @if ($isAdminUser)
                <a class="header-btn" href="{{ route('admin.dashboard') }}">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                    <span>Panel Admin</span>
                </a>
            @elseif ($user !== null)
                @php($firstName = explode(' ', trim((string) ($user->display_name ?: explode('@', (string) $user->email)[0])))[0])
                <a class="header-btn" href="{{ route('account') }}">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <span>{{ $firstName }}</span>
                </a>
            @else
                <a class="header-btn" href="{{ route('login') }}">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <span>Masuk</span>
                </a>
            @endif

            <button
                type="button"
                class="mobile-menu-btn"
                data-mobile-toggle
                aria-expanded="false"
                aria-controls="mobile-nav"
                aria-label="Buka menu navigasi"
            >
                <svg class="icon icon--lg menu-icon--open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/></svg>
                <svg class="icon icon--lg menu-icon--close" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
    </div>

    <nav id="mobile-nav" class="mobile-drawer" aria-label="Navigasi seluler">
        <div class="mobile-drawer__list">
            <a href="{{ $homePrefix }}#tentang">Profil</a>
            <a href="{{ $homePrefix }}#layanan">Layanan</a>
            <a href="{{ $homePrefix }}#katalog">Katalog</a>
            <a href="{{ $homePrefix }}#verifikasi">Verifikasi</a>
            <a href="{{ $homePrefix }}#kontak">Kontak</a>
            <a href="{{ $homePrefix }}#mitra" class="is-sub">Mitra Institusi ({{ count($dmi['partners']) }})</a>
            <a href="{{ $homePrefix }}#asesor" class="is-sub">Asesor &amp; Trainer ({{ count($dmi['personnel']) }})</a>
        </div>
    </nav>
</header>

<button
    type="button"
    class="theme-fab"
    data-theme-toggle
    aria-label="Ubah tema terang atau gelap"
    title="Ubah tema terang atau gelap"
>
    <svg class="icon theme-icon--moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
    <svg class="icon theme-icon--sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
</button>

<main id="konten" tabindex="-1">
    <div class="wrap" style="padding-top:18px">
        @include('partials.flash')
    </div>
    @yield('content')
</main>

<footer class="site-footer">
    <div class="wrap">
        <div class="footer__top">
            <div>
                <img class="footer__logo" src="{{ asset('images/dmi-footer-logo.png') }}" alt="{{ $dmi['name'] }}" width="388" height="130" loading="lazy" decoding="async">
                <p class="footer__about">
                    Lembaga Pelatihan Kerja dan Tempat Uji Kompetensi di bawah induk {{ $dmi['parent_lsp'] }} ({{ $dmi['lsp'] }}). Pelatihan vokasi TIK, manajemen bisnis, sertifikasi BNSP, dan penyedia aplikasi CBT di Kota Bekasi.
                </p>
                <p class="footer__license">{{ $dmi['lsp'] }} &middot; {{ $dmi['parent_lsp'] }}</p>
            </div>

            <div class="footer__cols">
                <div>
                    <h4>Navigasi</h4>
                    <ul>
                        <li><a href="{{ $homePrefix }}#tentang">Profil &amp; Visi Misi</a></li>
                        <li><a href="{{ $homePrefix }}#layanan">Empat Pilar Layanan</a></li>
                        <li><a href="{{ $homePrefix }}#katalog">Katalog Skema</a></li>
                        <li><a href="{{ $homePrefix }}#mitra">{{ count($dmi['partners']) }} Institusi Mitra</a></li>
                        <li><a href="{{ $homePrefix }}#asesor">Asesor &amp; Trainer</a></li>
                    </ul>
                </div>
                <div>
                    <h4>Portal &amp; Layanan</h4>
                    <ul>
                        <li><a href="{{ route('verifikasi') }}">Verifikasi Sertifikat</a></li>
                        <li><a href="{{ route('login') }}">Masuk Peserta / Admin</a></li>
                        <li><a href="{{ route('kontak') }}">Formulir Admisi</a></li>
                    </ul>
                </div>
                <div>
                    <h4>Kanal Resmi</h4>
                    <ul>
                        <li><a href="mailto:{{ $dmi['contact']['email'] }}">{{ $dmi['contact']['email'] }}</a></li>
                        <li><a href="https://wa.me/{{ ltrim($dmi['contact']['whatsapp'], '+') }}" target="_blank" rel="noopener noreferrer">WhatsApp Admisi</a></li>
                        <li><a href="{{ $dmi['contact']['lab_maps'] }}" target="_blank" rel="noopener noreferrer">Lab TUK Bantargebang</a></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="footer__bottom">
            <p>&copy; {{ date('Y') }} PT. Dharma Masagi Indonesia. Seluruh hak cipta dilindungi.</p>
            <nav class="footer__legal" aria-label="Kebijakan dan ketentuan">
                <a href="{{ route('privasi') }}">Kebijakan Privasi</a>
                <a href="{{ route('ketentuan') }}">Syarat &amp; Ketentuan</a>
            </nav>
            <p class="mono-note">Jatiasih &amp; Bantargebang, Kota Bekasi</p>
        </div>
    </div>
</footer>

{{-- TODO100 #66 (wave-11): aset berat per-halaman via @push('scripts') di blade pemakai;
     stack WAJIB sebelum site.js — cabang readyState site.js membaca window.DmiCert/DmiPow. --}}
@stack('scripts')
<script src="{{ asset('js/site.js') }}?v={{ filemtime(public_path('js/site.js')) }}" defer></script>
</body>
</html>
