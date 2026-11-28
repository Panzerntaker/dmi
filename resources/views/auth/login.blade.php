@extends('layouts.site')

@section('title', 'Masuk Admin · TUK-2121-067')

@section('content')
<section class="section">
    <div class="wrap" style="max-width:460px">
        <div class="section__head">
            <div>
                <span class="mono">panel admisi</span>
                <h2>Masuk administrator</h2>
                <p>Akun administrator TUK-2121-067. Peserta tidak memerlukan akun untuk mendaftar atau memverifikasi sertifikat.</p>
            </div>
        </div>

        @include('partials.flash')

        <form method="POST" action="{{ route('login') }}" class="panel">
            @csrf
            <div class="field">
                <label for="email">Email</label>
                <input id="email" name="email" type="email" required autofocus autocomplete="username" value="{{ old('email') }}">
            </div>
            <div class="field">
                <label for="password">Kata sandi</label>
                <input id="password" name="password" type="password" required autocomplete="current-password">
            </div>
            <div class="field">
                <label class="check">
                    <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
                    <span>Ingat perangkat ini</span>
                </label>
            </div>
            <button class="btn" type="submit" style="width:100%">Masuk</button>
        </form>

        <p style="font-size:12px;color:var(--ink-muted);margin-top:14px">
            Kredensial default dibuat saat seeder dijalankan dengan ADMIN_EMAIL dan ADMIN_PASSWORD pada berkas <code>.env</code>.
        </p>
    </div>
</section>
@endsection
