@php($current = request()->route()?->getName())
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>@yield('title', 'Panel Admin') · TUK-2121-067</title>
    <link rel="icon" href="{{ asset('images/dmi-brand-mark.png') }}" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..700;1,9..40,400..700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap">
    <link rel="stylesheet" href="{{ asset('css/dmi.css') }}">
</head>
<body>
<div class="admin-shell">
    <aside class="admin-side">
        <div class="admin-side__brand">
            <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="">
            <div>
                <b>Panel Admisi</b>
                <small>TUK-2121-067</small>
            </div>
        </div>
        <nav class="admin-nav" aria-label="Navigasi admin">
            <a href="{{ route('admin.dashboard') }}" class="{{ $current === 'admin.dashboard' ? 'is-active' : '' }}">Ringkasan <span>01</span></a>
            <a href="{{ route('admin.registrations') }}" class="{{ $current === 'admin.registrations' ? 'is-active' : '' }}">Pendaftaran <span>02</span></a>
            <a href="{{ route('admin.certificates') }}" class="{{ $current === 'admin.certificates' ? 'is-active' : '' }}">Sertifikat <span>03</span></a>
            <a href="{{ route('admin.inquiries') }}" class="{{ $current === 'admin.inquiries' ? 'is-active' : '' }}">Pesan Admisi <span>04</span></a>
            <a href="{{ route('admin.programs') }}" class="{{ $current === 'admin.programs' ? 'is-active' : '' }}">Program <span>05</span></a>
            <a href="{{ route('home') }}">← Situs publik <span>↗</span></a>
        </nav>
        <form method="POST" action="{{ route('logout') }}" style="margin-top:20px">
            @csrf
            <button class="btn btn--ghost btn--sm" type="submit" style="width:100%;border-color:rgba(255,255,255,.28);color:#d9d3c7;background:transparent">Keluar</button>
        </form>
        <p class="mono" style="color:#8f989f;margin-top:16px;font-size:9px">{{ auth()->user()?->email }}</p>
    </aside>

    <main class="admin-main" id="konten">
        @if (session('status'))
            <div class="alert" role="status"><strong>Tersimpan</strong>{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert--error" role="alert">
                <strong>Periksa kembali isian berikut</strong>
                <ul style="margin:6px 0 0 18px;padding:0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>
</div>
</body>
</html>
