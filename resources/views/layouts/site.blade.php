@php
    // $dmi tersedia untuk semua view turunan (home, katalog, verifikasi, ...).
    $dmi = config('dmi');
    $current = request()->route()?->getName();
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'TUK-2121-067 · PT Dharma Masagi Indonesia')</title>
    <meta name="description" content="@yield('description', 'Tempat Uji Kompetensi TUK-2121-067 di bawah induk LSP Media Informatika (BNSP-LSP-2121-ID). Pelatihan vokasi TIK, manajemen bisnis, sertifikasi BNSP, dan penyedia aplikasi CBT di Kota Bekasi.')">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#F5F0E6" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0A1628" media="(prefers-color-scheme: dark)">
    <link rel="icon" href="{{ asset('images/dmi-brand-mark.png') }}" type="image/png">

    {{-- Anti-FOUC: terapkan tema sebelum paint pertama. Wajib inline & sinkron. --}}
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('dmi_theme');
                var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (saved === 'dark' || (!saved && prefersDark)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) { /* storage diblokir: pakai tema terang */ }
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..700;1,9..40,400..700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap">
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}">
</head>
<body>
<a class="skip-link" href="#konten">Lewati ke konten utama</a>

<header class="site-header">
    <div class="wrap site-header__inner">
        <a class="brand" href="{{ route('home') }}">
            <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="" width="32" height="32">
            <span>Dharma Masagi<small>TUK-2121-067</small></span>
        </a>
        <nav class="nav" aria-label="Navigasi utama">
            <a href="{{ route('home') }}#profil">Profil</a>
            <a href="{{ route('home') }}#layanan">Layanan</a>
            <a href="{{ route('katalog') }}" class="{{ $current === 'katalog' || $current === 'program' ? 'is-active' : '' }}">Katalog</a>
            <a href="{{ route('verifikasi') }}" class="{{ $current === 'verifikasi' ? 'is-active' : '' }}">Verifikasi</a>
            <a href="{{ route('kontak') }}" class="{{ $current === 'kontak' ? 'is-active' : '' }}">Kontak</a>
            <a class="nav-cta" href="{{ route('login') }}">{{ auth()->check() ? 'Panel Admin' : 'Masuk' }}</a>
            <button
                type="button"
                class="theme-toggle"
                data-theme-toggle
                aria-label="Ganti tema terang atau gelap"
                aria-pressed="false"
                title="Ganti tema"
            >
                <svg class="icon theme-icon--moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/>
                </svg>
                <svg class="icon theme-icon--sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="4"/>
                    <path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
                </svg>
            </button>
        </nav>
    </div>
</header>

<main id="konten">
    @yield('content')
</main>

<footer class="site-footer">
    <div class="wrap">
        <div class="footer__grid">
            <div>
                <div class="footer__brand">
                    <img src="{{ asset('images/dmi-footer-logo.png') }}" alt="" width="36" height="36">
                    <div>
                        <strong>PT Dharma Masagi Indonesia</strong>
                        <span class="mono" style="color:#8f989f">{{ $dmi['tuk'] }} · {{ $dmi['lsp'] }}</span>
                    </div>
                </div>
                <p style="font-size:13px;color:#b9b2a4;margin-top:14px;max-width:34ch">
                    Tempat Uji Kompetensi {{ $dmi['tuk'] }} di bawah induk LSP Media Informatika (BNSP-LSP-2121-ID).
                    Pelatihan vokasi TIK, manajemen bisnis, sertifikasi BNSP, dan penyedia aplikasi CBT di Kota Bekasi.
                </p>
            </div>
            <div>
                <h5>Navigasi</h5>
                <ul>
                    <li><a href="{{ route('home') }}#profil">Profil &amp; Visi Misi</a></li>
                    <li><a href="{{ route('home') }}#layanan">Empat Pilar Layanan</a></li>
                    <li><a href="{{ route('katalog') }}">Katalog Skema</a></li>
                    <li><a href="{{ route('home') }}#mitra">14 Institusi Mitra</a></li>
                    <li><a href="{{ route('home') }}#personel">Asesor &amp; Trainer</a></li>
                </ul>
            </div>
            <div>
                <h5>Portal &amp; Layanan</h5>
                <ul>
                    <li><a href="{{ route('verifikasi') }}">Verifikasi Sertifikat</a></li>
                    <li><a href="{{ route('login') }}">Masuk Admin</a></li>
                    <li><a href="{{ route('kontak') }}#formulir-admisi">Formulir Admisi</a></li>
                </ul>
            </div>
            <div>
                <h5>Kanal Resmi</h5>
                <ul>
                    <li><a href="mailto:{{ $dmi['contact']['email'] }}">{{ $dmi['contact']['email'] }}</a></li>
                    <li><a href="https://wa.me/{{ ltrim($dmi['contact']['whatsapp'], '+') }}">WhatsApp Admisi</a></li>
                    <li><a href="{{ $dmi['contact']['lab_maps'] }}">Lab TUK Bantargebang</a></li>
                </ul>
            </div>
        </div>
        <div class="footer__bottom">
            <span>© {{ date('Y') }} {{ $dmi['name'] }}. Seluruh hak cipta dilindungi.</span>
            <span>Jatiasih &amp; Bantargebang, Kota Bekasi</span>
        </div>
    </div>
</footer>

<script>
    (function () {
        var root = document.documentElement;
        var toggle = document.querySelector('[data-theme-toggle]');
        if (!toggle) return;

        function syncPressed() {
            toggle.setAttribute('aria-pressed', root.classList.contains('dark') ? 'true' : 'false');
        }
        syncPressed();

        toggle.addEventListener('click', function () {
            var next = root.classList.contains('dark') ? 'light' : 'dark';
            root.classList.toggle('dark', next === 'dark');
            try { localStorage.setItem('dmi_theme', next); } catch (e) { /* storage diblokir */ }
            syncPressed();
        });

        // Salin email / tautan asesor.
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-copy]');
            if (!button) return;
            event.preventDefault();
            var value = button.getAttribute('data-copy') || '';
            var label = button.querySelector('[data-copy-label]');
            var original = label ? label.textContent : '';

            function done() {
                if (label) label.textContent = 'Tersalin';
                button.classList.add('is-copied');
                window.setTimeout(function () {
                    if (label) label.textContent = original;
                    button.classList.remove('is-copied');
                }, 1600);
            }

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value).then(done).catch(done);
            } else {
                // Fallback untuk http:// tanpa secure context (mis. STB/lab lokal).
                var area = document.createElement('textarea');
                area.value = value;
                area.setAttribute('readonly', '');
                area.style.position = 'fixed';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.select();
                try { document.execCommand('copy'); } catch (e) { /* diabaikan */ }
                document.body.removeChild(area);
                done();
            }
        });
    })();
</script>
</body>
</html>
