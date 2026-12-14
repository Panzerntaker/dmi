@extends('layouts.site')

@section('title', 'Kontak & Lokasi · PT Dharma Masagi Indonesia')

@section('content')
@php($dmi ??= config('dmi'))
<section class="section section--plain">
    <div class="wrap">
        <div class="section__head">
            <div class="section__head-copy">
                <span class="mono">06 &middot; Kontak &amp; Lokasi</span>
                <h2>Kantor, laboratorium uji, dan admisi</h2>
                <p>Pendaftaran, konsultasi skema, dan penjadwalan uji kompetensi dilayani pada hari kerja 08.00-17.00 WIB. Kirim pesan melalui formulir atau hubungi kanal di samping.</p>
            </div>
            <div class="section__right">
                <span class="section__right-label">Waktu Layanan</span>
                <span class="section__right-value">{{ $dmi['contact']['hours'] }}</span>
            </div>
        </div>

        <div class="contact-grid">
            @include('partials.contact-form', ['topics' => $topics])
            @include('partials.contact-cards')
        </div>
        <p style="font-size:13px;color:var(--ink-muted);margin-top:16px">Pesan yang Anda kirim melalui formulir ini diproses untuk keperluan admisi dan komunikasi terkait, sesuai <a href="{{ route('privasi') }}" target="_blank" rel="noopener noreferrer">Kebijakan Privasi</a> kami.</p>
    </div>
</section>
@endsection
