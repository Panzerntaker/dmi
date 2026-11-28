@php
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
    <link rel="icon" href="{{ asset('images/dmi-brand-mark.png') }}" type="image/png">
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
            <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="">
            <span>Dharma Masagi<small>TUK-2121-067</small></span>
        </a>
        <nav class="nav" aria-label="Navigasi utama">
            <a href="{{ route('home') }}#profil">Profil</a>
            <a href="{{ route('home') }}#layanan">Layanan</a>
            <a href="{{ route('katalog') }}" class="{{ $current === 'katalog' || $current === 'program' ? 'is-active' : '' }}">Katalog</a>
            <a href="{{ route('verifikasi') }}" class="{{ $current === 'verifikasi' ? 'is-active' : '' }}">Verifikasi</a>
            <a href="{{ route('kontak') }}" class="{{ $current === 'kontak' ? 'is-active' : '' }}">Kontak</a>
            <a href="{{ route('login') }}">Masuk</a>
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
                    <img src="{{ asset('images/dmi-footer-logo.png') }}" alt="">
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
</body>
</html>
