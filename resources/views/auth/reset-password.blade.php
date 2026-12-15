@extends('layouts.site')

@section('title', 'Reset Kata Sandi · PT Dharma Masagi Indonesia')

@section('robots', 'noindex, nofollow')

@section('content')
<section class="section section--plain">
    <div class="wrap" style="max-width:480px">
        <div class="section__head" style="margin-bottom:24px;padding-bottom:18px">
            <div>
                <span class="mono">portal akun &middot; {{ config('dmi.short') }}</span>
                <h2 style="font-size:26px">Buat Kata Sandi Baru</h2>
                <p style="font-size:13.5px;margin-top:4px">
                    Minimal 10 karakter, kombinasi huruf dan angka.
                </p>
            </div>
        </div>

        @include('partials.flash')

        <form method="POST" action="{{ route('password.update') }}" class="panel">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">

            <div class="field">
                <label for="resetEmail">Email</label>
                <input
                    id="resetEmail"
                    name="email"
                    type="email"
                    required
                    maxlength="160"
                    autocomplete="email"
                    value="{{ old('email', $email) }}"
                    placeholder="nama@email.com"
                >
            </div>

            <div class="field">
                <label for="resetPassword">Kata sandi baru</label>
                <input
                    id="resetPassword"
                    name="password"
                    type="password"
                    required
                    minlength="10"
                    autocomplete="new-password"
                    placeholder="Minimal 10 karakter"
                >
            </div>

            <div class="field">
                <label for="resetPasswordConfirm">Ulangi kata sandi baru</label>
                <input
                    id="resetPasswordConfirm"
                    name="password_confirmation"
                    type="password"
                    required
                    minlength="10"
                    autocomplete="new-password"
                    placeholder="Ulangi kata sandi"
                >
            </div>

            <button class="btn btn--accent btn--lg" type="submit" style="width:100%">Simpan Kata Sandi Baru</button>

            <p style="font-size:12.5px;margin-top:16px;text-align:center">
                <a href="{{ route('login') }}">Kembali ke halaman masuk</a>
            </p>
        </form>
    </div>
</section>
@endsection
