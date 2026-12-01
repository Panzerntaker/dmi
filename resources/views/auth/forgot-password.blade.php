@extends('layouts.site')

@section('title', 'Lupa Kata Sandi · PT Dharma Masagi Indonesia')

@section('content')
<section class="section section--plain">
    <div class="wrap" style="max-width:480px">
        <div class="section__head" style="margin-bottom:24px;padding-bottom:18px">
            <div>
                <span class="mono">portal akun &middot; {{ config('dmi.short') }}</span>
                <h2 style="font-size:26px">Atur Ulang Kata Sandi</h2>
                <p style="font-size:13.5px;margin-top:4px">
                    Masukkan email akun Anda. Tautan reset berlaku 60 menit dan hanya dapat dipakai sekali.
                </p>
            </div>
        </div>

        @include('partials.flash')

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
    </div>
</section>
@endsection
