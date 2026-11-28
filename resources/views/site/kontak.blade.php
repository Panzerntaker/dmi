@extends('layouts.site')

@section('title', 'Kontak & Lokasi · TUK-2121-067')

@section('content')
@php($dmi = config('dmi'))
<section class="section">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">kontak &amp; lokasi</span>
                <h2>Kantor, laboratorium uji, dan admisi</h2>
                <p>Pendaftaran, konsultasi skema, dan penjadwalan uji kompetensi dilayani pada hari kerja 08.00-17.00 WIB.</p>
            </div>
            <span class="section__count">Waktu layanan {{ $dmi['contact']['hours'] }}</span>
        </div>

        <div class="grid-2" style="align-items:start">
            @include('partials.contact-form', ['topics' => $topics])

            <div style="display:grid;gap:16px">
                <div class="panel">
                    <span class="mono">kantor administrasi</span>
                    <p style="font-size:14px;margin-top:8px">{{ $dmi['contact']['office'] }}</p>
                    <p style="font-size:12px;color:var(--ink-muted);margin-top:6px">{{ $dmi['contact']['office_note'] }}</p>
                    <a class="program__link" href="{{ $dmi['contact']['office_maps'] }}" rel="noopener" style="margin-top:10px">Buka peta kantor →</a>
                </div>
                <div class="panel">
                    <span class="mono">laboratorium uji TUK</span>
                    <p style="font-size:14px;margin-top:8px">{{ $dmi['contact']['lab'] }}</p>
                    <p style="font-size:12px;color:var(--ink-muted);margin-top:6px">{{ $dmi['contact']['lab_note'] }}</p>
                    <a class="program__link" href="{{ $dmi['contact']['lab_maps'] }}" rel="noopener" style="margin-top:10px">Buka peta laboratorium →</a>
                </div>
                <div class="panel panel--accent">
                    <span class="mono">kontak langsung</span>
                    <p style="font-size:15px;font-weight:600;margin-top:8px">{{ $dmi['contact']['whatsapp_label'] }}</p>
                    <p style="font-size:15px;font-weight:600">{{ $dmi['contact']['email'] }}</p>
                    <p style="font-size:12px;color:var(--ink-muted);margin-top:6px">WhatsApp aktif pada jam kerja. Sertakan nama program pada pesan pertama.</p>
                    <a class="program__link" href="https://wa.me/{{ ltrim($dmi['contact']['whatsapp'], '+') }}" rel="noopener" style="margin-top:10px">Buka WhatsApp →</a>
                </div>
            </div>
        </div>
    </div>
</section>
@endsection
