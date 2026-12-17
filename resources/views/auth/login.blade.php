@extends('layouts.site')

@section('title', 'Masuk & Daftar Akun · PT Dharma Masagi Indonesia')

@section('robots', 'noindex, nofollow')

@section('content')
@php
    $activeTab = old('_auth_tab', ($errors->has('name') || $errors->has('password_confirmation')) ? 'register' : ($initialTab ?? 'login'));
@endphp
<section class="section section--plain">
    <div class="wrap" style="max-width:500px">
        <div class="section__head" style="margin-bottom:24px;padding-bottom:18px">
            <div>
                <span class="mono">portal akun &middot; {{ config('dmi.short') }}</span>
                <h2 style="font-size:26px" data-auth-heading>
                    {{ $activeTab === 'register' ? 'Daftar Akun Peserta' : 'Masuk Portal Dharma Masagi' }}
                </h2>
                <p style="font-size:13.5px;margin-top:4px">
                    Gunakan email dan kata sandi untuk mengakses riwayat pendaftaran peserta atau Panel Admin.
                </p>
            </div>
        </div>

        <div class="auth-tabs" role="tablist" aria-label="Pilih mode autentikasi">
            <button
                type="button"
                role="tab"
                id="authTabLogin"
                aria-controls="authPanelLogin"
                tabindex="{{ $activeTab === 'login' ? '0' : '-1' }}"
                data-auth-tab="login"
                aria-selected="{{ $activeTab === 'login' ? 'true' : 'false' }}"
                class="{{ $activeTab === 'login' ? 'is-active' : '' }}"
            >
                Masuk
            </button>
            <button
                type="button"
                role="tab"
                id="authTabRegister"
                aria-controls="authPanelRegister"
                tabindex="{{ $activeTab === 'register' ? '0' : '-1' }}"
                data-auth-tab="register"
                aria-selected="{{ $activeTab === 'register' ? 'true' : 'false' }}"
                class="{{ $activeTab === 'register' ? 'is-active' : '' }}"
            >
                Daftar Akun
            </button>
        </div>

        @include('partials.flash')

        <form
            method="POST"
            action="{{ route('login') }}"
            id="authPanelLogin"
            role="tabpanel"
            aria-labelledby="authTabLogin"
            tabindex="0"
            class="panel {{ $activeTab === 'login' ? '' : 'is-hidden' }}"
            data-auth-panel="login"
        >
            @csrf
            <input type="hidden" name="_auth_tab" value="login">
            <div class="field">
                <label for="loginEmail">Email</label>
                <input id="loginEmail" name="email" type="email" required autofocus autocomplete="username" placeholder="nama@email.com" value="{{ $activeTab === 'login' ? old('email') : '' }}">
            </div>
            <div class="field">
                <label for="loginPassword">Kata sandi</label>
                <input id="loginPassword" name="password" type="password" required autocomplete="current-password" placeholder="Masukkan kata sandi">
            </div>
            <p style="font-size:12.5px;margin:-6px 0 12px">
                @if ($resetAvailable ?? false)
                    <a href="{{ route('password.request') }}">Lupa kata sandi?</a>
                @else
                    {{-- Reset mandiri tidak tersedia: jangan arahkan pengguna ke
                         formulir yang tidak bisa mengirim apa pun. --}}
                    <span style="opacity:.75">Lupa kata sandi? Hubungi admin admisi untuk mengatur ulang.</span>
                @endif
            </p>
            <div class="field">
                <label class="check">
                    <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
                    <span>Ingat perangkat ini</span>
                </label>
            </div>
            <button class="btn btn--accent btn--lg" type="submit" style="width:100%">Masuk</button>
        </form>

        <form
            method="POST"
            action="{{ route('register.store') }}"
            id="authPanelRegister"
            role="tabpanel"
            aria-labelledby="authTabRegister"
            tabindex="0"
            class="panel {{ $activeTab === 'register' ? '' : 'is-hidden' }}"
            data-auth-panel="register"
        >
            @csrf
            <input type="hidden" name="_auth_tab" value="register">
            <div class="field">
                <label for="regAccountName">Nama lengkap *</label>
                <input id="regAccountName" name="name" type="text" required minlength="3" maxlength="120" autocomplete="name" placeholder="Nama lengkap sesuai identitas" value="{{ $activeTab === 'register' ? old('name') : '' }}">
            </div>
            <div class="field">
                <label for="regAccountEmail">Email *</label>
                <input id="regAccountEmail" name="email" type="email" required maxlength="160" autocomplete="email" placeholder="nama@email.com" value="{{ $activeTab === 'register' ? old('email') : '' }}">
            </div>
            <p style="font-size:12.5px;color:var(--ink-muted);margin:-6px 0 12px">
                Pendaftaran akun baru hanya menerima email @gmail.com.
            </p>
            <div class="field">
                <label for="regAccountPassword">Kata sandi * <span style="font-weight:400;color:var(--ink-muted)">(min. 10 karakter, huruf &amp; angka)</span></label>
                <input id="regAccountPassword" name="password" type="password" required minlength="10" autocomplete="new-password" placeholder="Minimal 10 karakter, kombinasi huruf dan angka">
            </div>
            <div class="field">
                <label for="regAccountPasswordConfirm">Konfirmasi kata sandi *</label>
                <input id="regAccountPasswordConfirm" name="password_confirmation" type="password" required minlength="10" autocomplete="new-password" placeholder="Ulangi kata sandi">
            </div>
            <button class="btn btn--accent btn--lg" type="submit" style="width:100%">Buat Akun Peserta</button>
            <p class="legal-note">Dengan membuat akun, Anda menyetujui <a href="{{ route('privasi') }}" target="_blank" rel="noopener noreferrer">Kebijakan Privasi</a> dan <a href="{{ route('ketentuan') }}" target="_blank" rel="noopener noreferrer">Syarat &amp; Ketentuan</a> kami.</p>
        </form>
    </div>
</section>
@endsection
