{{--
    Blok flash global (status + daftar galat validasi).

    Dipasang di layouts/site.blade.php supaya SETIAP halaman publik yang
    menerima redirect `back()` mencetaknya — dulu hanya site/program.blade.php
    yang punya include, sehingga POST /daftar yang gagal dari modal /katalog
    mendarat di halaman yang tidak mencetak $errors (WEB-DAFTAR-SILENT-ERROR).

    Banyak view masih meng-include partial ini sendiri (program, verifikasi,
    login, akun, lupa-password, reset-password, verify-email, contact-form).
    `@once` membuat partial hanya dirender sekali per request, jadi menambah
    include di layout tidak menghasilkan blok galat ganda.
--}}
@once
    @if (session('status'))
        <div class="alert" role="status">
            <strong>Tersimpan</strong>
            {{ session('status') }}
            @if (session('wa_ping_url') && str_starts_with((string) session('wa_ping_url'), 'https://wa.me/'))
                <div style="margin-top: 10px;">
                    <a href="{{ session('wa_ping_url') }}"
                       target="_blank"
                       rel="noopener noreferrer"
                       class="btn btn--ghost"
                       style="height: 36px; padding: 0 14px; font-size: 12.5px;"
                       @if(session('wa_ping_auto')) data-wa-auto-ping @endif>
                        {{ session('wa_ping_label', 'Lanjut Kirim Ping ke WhatsApp Admisi') }}
                    </a>
                </div>
            @endif
        </div>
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
@endonce
