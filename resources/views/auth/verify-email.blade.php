@extends('layouts.site')

@section('title', 'Verifikasi Email · PT Dharma Masagi Indonesia')
@section('robots', 'noindex, nofollow')

@section('content')
<section class="section section--plain">
    <div class="wrap" style="max-width:480px">
        <div class="section__head" style="margin-bottom:24px;padding-bottom:18px">
            <div>
                <span class="mono">portal akun &middot; {{ config('dmi.short') }}</span>
                <h2 style="font-size:26px">Verifikasi Email Anda</h2>
                @if ($verificationAvailable)
                    <p style="font-size:13.5px;margin-top:4px">
                        Kami telah mengirim tautan verifikasi ke
                        <strong>{{ $email !== '' ? $email : 'alamat email akun Anda' }}</strong>.
                        Buka tautan tersebut untuk mengaktifkan akun.
                    </p>
                @else
                    <p style="font-size:13.5px;margin-top:4px">
                        Pengiriman email belum diaktifkan di server ini, jadi tautan verifikasi
                        tidak dapat dikirim ke <strong>{{ $email !== '' ? $email : 'akun Anda' }}</strong>.
                        Akun Anda tetap dapat dipakai; hubungi admisi bila memerlukan bantuan akses akun.
                        Email ini akan tetap berstatus belum terverifikasi sampai pengiriman email diaktifkan.
                    </p>
                @endif
            </div>
        </div>

        @include('partials.flash')

        <div class="panel">
            @if ($verificationAvailable)
                <p style="font-size:13px;color:var(--ink-soft);margin-bottom:16px">
                    Tidak menerima email? Periksa folder spam, atau minta tautan baru.
                    Tautan lama akan tetap berlaku sampai kedaluwarsa.
                </p>

                <form method="POST" action="{{ route('verification.send') }}">
                    @csrf
                    <button class="btn btn--accent btn--lg" type="submit" style="width:100%">Kirim Ulang Tautan</button>
                </form>
            @else
                <p style="font-size:13px;color:var(--ink-soft);margin-bottom:0">
                    <a href="{{ route('kontak') }}">Hubungi admisi</a> bila memerlukan bantuan akses akun.
                    Verifikasi email belum dapat dilakukan sampai pengiriman email diaktifkan, jadi
                    status email tetap belum terverifikasi.
                </p>
            @endif

            <p style="font-size:12.5px;margin-top:16px;text-align:center">
                <a href="{{ route('login') }}">Kembali ke halaman masuk</a>
            </p>
        </div>
    </div>
</section>
@endsection
