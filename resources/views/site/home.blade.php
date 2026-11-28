@extends('layouts.site')

@php($dmi = config('dmi'))

@section('content')

<section class="hero">
    <div class="wrap hero__inner">
        <span class="hero__eyebrow">● {{ $dmi['tagline'] }}</span>
        <h1>{{ $dmi['headline'] }}</h1>
        <p class="hero__lead">{{ $dmi['intro'] }}</p>
        <div class="hero__actions">
            <a class="btn btn--accent" href="{{ route('katalog') }}">Jelajahi Skema &amp; Daftar</a>
            <a class="btn btn--ghost" href="{{ route('verifikasi') }}">Verifikasi Sertifikat</a>
        </div>
        <p class="mono">Kantor administrasi Jatiasih · laboratorium uji Bantargebang · Kota Bekasi</p>
    </div>
</section>

<section class="stats" aria-label="Ringkasan lembaga">
    <div class="wrap">
        <div class="stats__grid">
            <div class="stat">
                <b class="tabular">{{ $stats['schemes'] }}</b>
                <span>Skema BNSP &amp; pelatihan</span>
            </div>
            <div class="stat">
                <b class="tabular">{{ $stats['jp'] }}</b>
                <span>Total jam pelatihan</span>
            </div>
            <div class="stat">
                <b class="tabular">{{ $stats['partners'] }}</b>
                <span>Institusi mitra</span>
            </div>
            <div class="stat">
                <b class="tabular">{{ $stats['personnel'] }}</b>
                <span>Asesor &amp; trainer</span>
            </div>
        </div>
    </div>
</section>

<section class="section" id="profil">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">01 · identitas lembaga</span>
                <h2>Visi &amp; Misi Perusahaan</h2>
            </div>
            <span class="section__count">{{ $dmi['tuk'] }}</span>
        </div>

        <div class="identity">
            <div>
                <dl>
                    @foreach ($dmi['identity'] as $row)
                        <div>
                            <dt>{{ $row['label'] }}</dt>
                            <dd>{{ $row['value'] }}</dd>
                        </div>
                    @endforeach
                </dl>
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px">
                    <a class="btn btn--ghost btn--sm" href="{{ route('kontak') }}">Hubungi admisi</a>
                    <a class="btn btn--ghost btn--sm" href="#mitra">Lihat {{ $stats['partners'] }} institusi mitra</a>
                </div>
            </div>
            <div class="panel">
                <span class="mono">visi</span>
                <p class="vision" style="margin-top:10px">{{ $dmi['vision'] }}</p>
                <span class="mono" style="display:block;margin-top:24px">misi</span>
                <ol class="mission">
                    @foreach ($dmi['missions'] as $mission)
                        <li><span>{{ $mission }}</span></li>
                    @endforeach
                </ol>
            </div>
        </div>
    </div>
</section>

<section class="section" id="layanan">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">02 · layanan lembaga</span>
                <h2>Empat pilar layanan pelatihan, sertifikasi, dan infrastruktur ujian</h2>
                <p>Layanan disusun mengikuti kebutuhan industri: peningkatan keterampilan teknis, penguatan manajemen, pengakuan kompetensi resmi, dan penyediaan sarana ujian berbasis komputer.</p>
            </div>
            <span class="section__count">4 bidang utama</span>
        </div>

        <div class="grid-2">
            @foreach ($dmi['services'] as $i => $service)
                <article class="service {{ $i === 2 ? 'service--feature' : '' }}">
                    <span class="service__no">{{ sprintf('%02d', $i + 1) }}</span>
                    <h3>{{ $service['title'] }}</h3>
                    <p>{{ $service['body'] }}</p>
                    <span class="service__tag">{{ $service['tag'] }}</span>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="section" id="katalog">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">03 · katalog skema · {{ $dmi['tuk'] }}</span>
                <h2>Katalog Program Sertifikasi &amp; Pelatihan</h2>
                <p>Skema sertifikasi BNSP berbasis SKKNI dan pelatihan teknis mandiri. Pelaksanaan teori online dan uji kompetensi tatap muka di laboratorium TUK Bekasi.</p>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
                <span class="section__count">Lisensi {{ $dmi['lsp'] }}</span>
                <a class="btn btn--ghost btn--sm" href="{{ route('verifikasi') }}">Cek sertifikat</a>
            </div>
        </div>

        <div class="grid-3">
            @foreach ($programs as $program)
                @include('partials.program-card', ['program' => $program])
            @endforeach
        </div>

        <p class="mono" style="margin-top:22px">Menampilkan {{ $programs->count() }} dari {{ $programs->count() }} program aktif</p>
    </div>
</section>

<section class="section section--tight" id="verifikasi">
    <div class="wrap">
        <div class="grid-2" style="align-items:center">
            <div>
                <span class="mono">04 · verifikasi sertifikat</span>
                <h2 style="font-size:clamp(24px,3vw,32px);margin-top:8px">Periksa keaslian sertifikat dalam satu langkah.</h2>
                <p style="margin-top:12px;color:var(--ink-soft);font-size:15px">
                    Setiap sertifikat yang diterbitkan {{ $dmi['tuk'] }} memiliki ID unik dan cap integritas SHA-256 atas data pemegangnya.
                    Pemeriksaan tidak memerlukan akun dan tidak menampilkan data melebihi yang tercetak pada sertifikat.
                </p>
                <ul class="detail-list" style="margin-top:18px">
                    <li><span>Masukkan ID yang tercetak pada sertifikat.</span></li>
                    <li><span>Sistem mencocokkan skema, asesor, dan nomor registrasi BNSP.</span></li>
                    <li><span>Status aktif atau dicabut ditampilkan apa adanya.</span></li>
                </ul>
                <div style="margin-top:22px">
                    <a class="btn btn--accent" href="{{ route('verifikasi') }}">Buka Verifikasi</a>
                </div>
            </div>
            <div class="panel">
                <span class="mono">format id sertifikat</span>
                <p class="mono" style="font-size:18px;letter-spacing:0.04em;color:var(--ink);margin-top:10px">DMI-BNSP-YYYY-XX-NNNN</p>
                <p style="font-size:13px;color:var(--ink-soft);margin-top:10px">
                    XX adalah kode skema (BI untuk Business Intelligence, DS untuk Data Science).
                    Contoh: <strong>DMI-BNSP-2026-BI-0001</strong>.
                </p>
            </div>
        </div>
    </div>
</section>

<section class="section" id="mitra">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">05 · kemitraan institusi</span>
                <h2>Sekolah Menengah Kejuruan, Perguruan Tinggi, dan Badan Nasional Mitra</h2>
                <p>Kolaborasi penyelenggaraan uji kompetensi keahlian dan pengembangan infrastruktur aplikasi ujian berbasis komputer (CBT).</p>
            </div>
            <span class="section__count">Total {{ $stats['partners'] }} institusi</span>
        </div>

        <div class="grid-3">
            @foreach ($dmi['partners'] as $i => $partner)
                <div class="partner">
                    <div class="partner__logo">
                        @if ($partner['logo'])
                            <img src="{{ $partner['logo'] }}" alt="Logo {{ $partner['name'] }}" loading="lazy">
                        @else
                            <span>{{ sprintf('%02d', $i + 1) }}</span>
                        @endif
                    </div>
                    <div>
                        <h4>{{ $partner['name'] }}</h4>
                        <p>{{ $partner['scope'] }}</p>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</section>

<section class="section" id="personel">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">06 · personel tersertifikasi</span>
                <h2>Data Asesor &amp; Trainer Sektor LSP</h2>
                <p>Personel bersertifikat yang mendukung pelatihan, pendampingan, dan penilaian kompetensi di lingkungan LSP.</p>
            </div>
            <span class="section__count">Total {{ $stats['personnel'] }} orang</span>
        </div>

        <div class="grid-3">
            @foreach ($dmi['personnel'] as $person)
                <article class="person">
                    <div class="person__photo">
                        @if (! empty($person['photo']))
                            <img src="{{ $person['photo'] }}" alt="{{ $person['name'] }}" loading="lazy">
                        @else
                            <span>{{ $person['initials'] }}</span>
                        @endif
                    </div>
                    <div class="person__body">
                        <span class="person__role">{{ $person['role'] }}</span>
                        <h4>{{ $person['name'] }}</h4>
                        <p class="person__bio">{{ $person['bio'] }}</p>
                        <div class="person__links">
                            <a href="mailto:{{ $person['email'] }}">Email</a>
                            <a href="{{ $person['instagram'] }}" rel="noopener">Instagram</a>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="section" id="kontak">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">07 · kontak &amp; lokasi</span>
                <h2>Kantor, laboratorium uji, dan admisi</h2>
                <p>Pendaftaran, konsultasi skema, dan penjadwalan uji kompetensi dilayani pada hari kerja 08.00-17.00 WIB.</p>
            </div>
            <span class="section__count">Waktu layanan {{ $dmi['contact']['hours'] }}</span>
        </div>

        <div class="grid-2" style="align-items:start">
            @include('partials.contact-form')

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
                    <a class="program__link" href="https://wa.me/{{ ltrim($dmi['contact']['whatsapp'], '+') }}" rel="noopener" style="margin-top:10px">Buka WhatsApp →</a>
                </div>
            </div>
        </div>
    </div>
</section>

@endsection
