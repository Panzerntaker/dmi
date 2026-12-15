@extends('layouts.site')

@section('title', 'Lupa Kata Sandi · PT Dharma Masagi Indonesia')

@section('robots', 'noindex, nofollow')

@section('content')
<section class="section section--plain">
    <div class="wrap" style="max-width:480px">
        <div class="section__head" style="margin-bottom:24px;padding-bottom:18px">
            <div>
                <span class="mono">portal akun &middot; {{ config('dmi.short') }}</span>
                <h2 style="font-size:26px">Atur Ulang Kata Sandi</h2>
                @if ($resetAvailable)
                    <p style="font-size:13.5px;margin-top:4px">
                        Masukkan email akun Anda. Tautan reset berlaku 60 menit dan hanya dapat dipakai sekali.
                    </p>
                @else
                    <p style="font-size:13.5px;margin-top:4px">
                        Reset kata sandi lewat email belum tersedia di server ini, jadi formulir ini tidak dapat dipakai.
                    </p>
                @endif
            </div>
        </div>

        @include('partials.flash')

        @if (! $resetAvailable)
            {{-- Jujur: jangan tampilkan formulir yang akan "berhasil" tanpa
                 mengirim apa pun. Dulu halaman ini menjanjikan tautan 60 menit
                 padahal MAIL_MAILER=log dan LOG_LEVEL=warning membuang isinya. --}}
            <div class="panel">
                <p style="font-size:13.5px;margin:0 0 12px">
                    {{ $resetUnavailableReason ?: 'Pengiriman email belum diaktifkan pada server ini.' }}
                    Hubungi admin admisi untuk mengatur ulang kata sandi akun Anda.
                </p>
                <p style="font-size:12.5px;margin:0;text-align:center">
                    <a href="{{ route('kontak') }}">Hubungi admisi</a> &middot;
                    <a href="{{ route('login') }}">Kembali ke halaman masuk</a>
                </p>
            </div>
        @else
            <form method="POST" action="{{ route('password.email') }}" class="panel">
                @csrf
                <div class="field">
                    <label for="forgotEmail">Email</label>
                    <input
                        id="forgotEmail"
                        name="email"
                        type="email"
                        required
                        maxlength="160"
                        autocomplete="email"
                        placeholder="nama@email.com"
                        value="{{ old('email') }}"
                    >
                </div>

                <button class="btn btn--accent btn--lg" type="submit" style="width:100%">Kirim Tautan Reset</button>

                <p style="font-size:12.5px;margin-top:16px;text-align:center">
                    <a href="{{ route('login') }}">Kembali ke halaman masuk</a>
                </p>
            </form>
        @endif
    </div>
</section>
@endsection
