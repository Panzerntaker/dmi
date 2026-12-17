@extends('layouts.site')

@section('title', 'PT. Dharma Masagi Indonesia')

@section('ldjson')
@php
    $ldOrg = [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => $dmi['name'],
        'legalName' => $dmi['name'],
        'url' => rtrim((string) config('app.url'), '/').'/',
        'logo' => rtrim((string) config('app.url'), '/').'/images/dmi-brand-mark.png',
        'email' => $dmi['contact']['email'],
        'description' => $dmi['intro'],
    ];
    $ldJson = json_encode($ldOrg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
@endphp
@if($ldJson !== false)
<script type="application/ld+json" nonce="@cspNonce">{!! $ldJson !!}</script>
@endif
@endsection


@section('content')
@php
    $dmi ??= config('dmi');
    $bnspCount = $programs->where('scheme', 'bnsp')->count();
    $mandiriCount = $programs->where('scheme', 'mandiri')->count();
    $catCounts = [
        'all' => $programs->count(),
        'bnsp' => $bnspCount,
        'data' => $programs->where('cat', 'data')->count(),
        'rpl' => $programs->where('cat', 'rpl')->count(),
        'bisnis' => $programs->where('cat', 'bisnis')->count(),
    ];
    $filterLabels = [
        'all' => 'Semua',
        'bnsp' => 'Sertifikasi BNSP',
        'data' => 'Data & BI',
        'rpl' => 'Rekayasa Perangkat Lunak',
        'bisnis' => 'Manajemen & Bisnis',
    ];
@endphp

{{-- Hero + Identitas Lembaga + Visi & Misi Band (#tentang) --}}
<section id="tentang" class="hero">
    <div class="wrap">
        <div class="hero__split">
            <div class="hero__left">
                <div>
                    <p class="hero__eyebrow">{{ $dmi['lsp'] }} &middot; {{ $dmi['tagline'] }}</p>
                    <h1>{{ $dmi['headline'] }}</h1>
                    <p class="hero__lead">{{ $dmi['intro'] }}</p>

                    <div class="hero__actions">
                        <a class="btn btn--accent btn--lg" href="#katalog">
                            <span>Jelajahi Skema &amp; Daftar</span>
                            <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                        </a>
                        <button type="button" class="btn btn--soft btn--lg" data-open-verify="">
                            <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--accent-strong)" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                            <span>Verifikasi Sertifikat</span>
                        </button>
                    </div>
                </div>

                <dl class="stat-strip">
                    <div>
                        <dt>Skema BNSP</dt>
                        <dd><b>{{ $bnspCount }}</b><small>SKKNI</small></dd>
                    </div>
                    <div>
                        <dt>Pelatihan Mandiri</dt>
                        <dd><b>{{ $mandiriCount }}</b><small>program</small></dd>
                    </div>
                    <div>
                        <dt>Mitra Institusi</dt>
                        <dd><b>{{ count($dmi['partners']) }}</b><small>institusi</small></dd>
                    </div>
                    <div>
                        <dt>Personel Tersertifikasi</dt>
                        <dd><b>{{ count($dmi['personnel']) }}</b><small>asesor</small></dd>
                    </div>
                </dl>
            </div>

            <aside class="identity-card" aria-label="Identitas dan legalitas lembaga">
                <div class="identity-card__head">
                    <h2>Identitas Lembaga</h2>
                    <span class="identity-card__badge">
                        <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                        Terdaftar BNSP
                    </span>
                </div>

                <dl class="identity-card__rows">
                    @foreach ($dmi['identity'] as $row)
                        <div>
                            <dt>{{ $row['label'] }}</dt>
                            <dd class="{{ ! empty($row['mono']) ? 'mono' : '' }}" style="{{ ! empty($row['mono']) ? 'color:var(--ink);font-size:12.5px;text-transform:none;letter-spacing:0' : '' }}">
                                @if (! empty($row['code']))
                                    <code>{{ $row['code'] }}</code>{{ $row['rest'] }}
                                @else
                                    {{ $row['value'] }}
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>

                <div class="identity-card__foot">
                    <p>Kantor administrasi Jatiasih, laboratorium uji Bantargebang, Kota Bekasi.</p>
                    <div class="identity-card__links">
                        <a href="#kontak">Hubungi admisi</a>
                        <a href="#mitra">Lihat {{ count($dmi['partners']) }} institusi mitra</a>
                    </div>
                </div>
            </aside>
        </div>

        <div class="visi-band">
            <div class="visi-band__head">
                <h2>Visi &amp; Misi Perusahaan</h2>
                <span class="visi-band__meta">Profil institusi &middot; {{ $dmi['short'] }}</span>
            </div>

            <div class="visi-grid">
                <div class="visi-cell">
                    <h3>Visi</h3>
                    <p>{{ $dmi['vision'] }}</p>
                </div>
                <div class="visi-cell">
                    <h3>Misi</h3>
                    <ol class="mission-list">
                        @foreach ($dmi['missions'] as $idx => $mission)
                            <li>
                                <span class="step-num">{{ str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT) }}</span>
                                <span>{{ $mission }}</span>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </div>
        </div>
    </div>
</section>

{{-- 01 · Layanan Lembaga --}}
<section id="layanan" class="section">
    <div class="wrap">
        <div class="section__head">
            <div class="section__head-copy">
                <span class="mono">01 &middot; Layanan Lembaga</span>
                <h2>Empat pilar layanan pelatihan, sertifikasi, dan infrastruktur ujian</h2>
                <p>Layanan disusun mengikuti kebutuhan industri: peningkatan keterampilan teknis, penguatan manajemen, pengakuan kompetensi resmi, dan penyediaan sarana ujian berbasis komputer.</p>
            </div>
            <div class="section__right">
                <span class="section__right-label">Pilar Layanan</span>
                <span class="section__right-value">{{ count($dmi['services']) }} bidang utama</span>
            </div>
        </div>

        <div class="grid-2">
            @foreach ($dmi['services'] as $service)
                @php($isLead = ! empty($service['lead']))
                <article class="service {{ $isLead ? 'service--lead' : '' }}">
                    <div class="service__top">
                        <span class="service__icon" aria-hidden="true">
                            @switch($service['icon'])
                                @case('monitor')
                                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="14" x="2" y="3" rx="2"/><line x1="8" x2="16" y1="21" y2="21"/><line x1="12" x2="12" y1="17" y2="21"/></svg>
                                    @break
                                @case('briefcase')
                                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 20V4a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/><rect width="20" height="14" x="2" y="6" rx="2"/></svg>
                                    @break
                                @case('award')
                                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15.477 12.89 1.515 8.526a.5.5 0 0 1-.81.47l-3.58-2.687a1 1 0 0 0-1.197 0l-3.586 2.686a.5.5 0 0 1-.81-.469l1.514-8.526"/><circle cx="12" cy="8" r="6"/></svg>
                                    @break
                                @default
                                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="16" x="4" y="4" rx="2"/><rect width="6" height="6" x="9" y="9" rx="1"/><path d="M15 2v2"/><path d="M15 20v2"/><path d="M2 15h2"/><path d="M2 9h2"/><path d="M20 15h2"/><path d="M20 9h2"/><path d="M9 2v2"/><path d="M9 20v2"/></svg>
                            @endswitch
                        </span>
                        <span class="service__no">
                            @if ($isLead)
                                <b>Layanan Utama</b> &middot; {{ $service['no'] }}
                            @else
                                {{ $service['no'] }}
                            @endif
                        </span>
                    </div>
                    <h3>{{ $service['title'] }}</h3>
                    <p>{{ $service['body'] }}</p>
                    <div class="service__tag">{{ $service['tag'] }}</div>
                </article>
            @endforeach
        </div>
    </div>
</section>

{{-- 02 · Katalog Skema (identik OG CatalogSection) --}}
<section id="katalog" class="section" data-catalog-root data-catalog-mode="live">
    <div class="wrap">
        <div class="section__head section__head--catalog">
            <div class="section__head-copy">
                <span class="mono">02 &middot; Katalog Skema &middot; {{ $dmi['short'] }}</span>
                <h2>Katalog Program Sertifikasi &amp; Pelatihan</h2>
                <p>Skema sertifikasi BNSP berbasis SKKNI dan pelatihan teknis mandiri. Pelaksanaan teori online dan uji kompetensi tatap muka di laboratorium TUK Bekasi.</p>
            </div>

            <div class="catalog-head-cta">
                <div class="catalog-head-license">
                    <small>Lisensi BNSP</small>
                    <strong>{{ $dmi['lsp'] }}</strong>
                </div>
                <span class="v-divider" aria-hidden="true"></span>
                <button type="button" class="btn" data-open-verify="">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                    <span>Cek Sertifikat</span>
                </button>
            </div>
        </div>

        <div class="catalog-controls">
            <div class="search-box">
                <svg class="icon icon--sm search-box__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input
                    type="search"
                    data-catalog-search
                    placeholder="Cari program, skema, atau kode unit..."
                    aria-label="Cari program"
                >
                <button type="button" class="search-box__clear is-hidden" data-catalog-clear aria-label="Bersihkan pencarian">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>

            <div class="filters" role="group" aria-label="Filter kategori program">
                @foreach ($filterLabels as $key => $label)
                    <button
                        type="button"
                        data-filter-key="{{ $key }}"
                        aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}"
                        class="{{ $key === 'all' ? 'is-active' : '' }}"
                    >
                        <span>{{ $label }}</span>
                        <span class="filters__count">{{ $catCounts[$key] }}</span>
                    </button>
                @endforeach
            </div>
        </div>

        <p class="catalog-status" aria-live="polite">
            Menampilkan <strong data-catalog-visible-count>{{ $programs->count() }}</strong> dari <span class="tabular">{{ $programs->count() }}</span> program
        </p>

        <div class="empty is-hidden" data-catalog-empty>
            <h3 style="font-size:16px;margin-bottom:6px">Tidak ada program yang cocok</h3>
            <p style="font-size:14px;color:var(--ink-soft);max-width:44ch;margin:0 auto 18px">
                Ubah kata kunci atau pilih kategori lain. Pencarian mencakup judul, kode unit SKKNI, dan deskripsi kompetensi.
            </p>
            <button type="button" class="btn btn--ghost" data-catalog-reset>Reset filter</button>
        </div>

        <div class="grid-3" data-catalog-grid>
            @foreach ($programs as $i => $program)
                @include('partials.program-card', ['program' => $program, 'index' => $i + 1, 'liveDrawer' => true])
            @endforeach
        </div>
    </div>
</section>

{{-- 03 · Verifikasi Sertifikat (identik OG VerifyBand) --}}
<section id="verifikasi" class="section section--sunken">
    <div class="wrap verify-band-grid">
        <div>
            <span class="mono" style="display:block;margin-bottom:8px">03 &middot; Verifikasi Sertifikat</span>
            <h2 style="font-size:clamp(24px,3vw,32px);margin-bottom:12px">Periksa keaslian sertifikat dalam satu langkah.</h2>
            <p class="verify-band-lead">
                Setiap sertifikat yang diterbitkan {{ $dmi['name'] }} memiliki ID unik, pratinjau sertifikat terformat, dan cap integritas SHA-256 atas data pemegangnya. Pemeriksaan tidak memerlukan akun dan tidak menampilkan data melebihi yang tercetak pada sertifikat.
            </p>

            <ol class="steps-list">
                <li>
                    <span class="steps-list__num">1</span>
                    <span>Masukkan ID yang tercetak pada sertifikat.</span>
                </li>
                <li>
                    <span class="steps-list__num">2</span>
                    <span>Sistem mencocokkan skema, asesor, dan nomor registrasi BNSP lalu menampilkan pratinjau sertifikat siap cetak.</span>
                </li>
                <li>
                    <span class="steps-list__num">3</span>
                    <span>Cap SHA-256 dihitung atas himpunan field yang sama untuk memastikan keutuhan data.</span>
                </li>
            </ol>

            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:16px">
                <button type="button" class="btn btn--lg" data-open-verify="">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                    <span>Buka Verifikasi</span>
                </button>
                <span style="font-size:12px;color:var(--ink-muted)">Tanpa login. Pratinjau WebP ringan &amp; cap SHA-256.</span>
            </div>
        </div>

        <div class="spec-card">
            <div class="spec-card__label">Format ID Sertifikat</div>
            <code class="spec-card__format">DMI-BNSP-YYYY-XX-NNNN-XXXXXXXX</code>

            @if (! empty($dmi['verify_samples']))
                <div class="sample-ids">
                    @foreach ($dmi['verify_samples'] as $sampleId)
                        <button type="button" class="sample-id" data-open-verify="{{ $sampleId }}">
                            <span>{{ $sampleId }}</span>
                            <span class="sample-id__cta">Uji</span>
                        </button>
                    @endforeach
                </div>
            @endif

            <div class="scheme-legend">
                <div><code>BI</code><span>Business Intelligence</span></div>
                <div><code>DS</code><span>Data Science</span></div>
            </div>
            <p style="font-size:11.5px;line-height:1.55;color:var(--ink-muted)">
                Klik salah satu ID untuk langsung membuka dialog verifikasi beserta pratinjau sertifikat WebP.
            </p>
        </div>
    </div>
</section>

{{-- 04 · Kemitraan Institusi (4 kolom OG PartnersSection) --}}
<section id="mitra" class="section">
    <div class="wrap">
        <div class="section__head">
            <div class="section__head-copy">
                <span class="mono">04 &middot; Kemitraan Institusi</span>
                <h2>Sekolah Menengah Kejuruan, Perguruan Tinggi, dan Badan Nasional Mitra</h2>
                <p>Kolaborasi penyelenggaraan uji kompetensi keahlian dan pengembangan infrastruktur aplikasi ujian berbasis komputer (CBT).</p>
            </div>
            <div class="section__right">
                <span class="section__right-label">Total Mitra</span>
                <span class="section__right-value">{{ count($dmi['partners']) }} institusi</span>
            </div>
        </div>

        <div class="grid-4">
            @foreach ($dmi['partners'] as $partner)
                <article class="partner">
                    <div class="partner__logo" data-monogram="{{ $partner['shortCode'] }}">
                        @if ($partner['logo'])
                            <img
                                src="{{ $partner['logo'] }}"
                                alt="Logo {{ $partner['name'] }}"
                                width="54"
                                height="54"
                                loading="lazy"
                                decoding="async"
                                referrerpolicy="no-referrer"
                                data-monogram-fallback
                            >
                        @else
                            <span>{{ $partner['shortCode'] }}</span>
                        @endif
                    </div>
                    <h3 class="partner__name">{{ $partner['name'] }}</h3>
                    <div class="partner__foot">
                        <span>{{ $partner['scope'] }}</span>
                        <span>{{ $partner['no'] }}</span>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

{{-- 05 · Personel Tersertifikasi (3 kolom 4:3 OG AssessorsSection) --}}
<section id="asesor" class="section">
    <div class="wrap">
        <div class="section__head">
            <div class="section__head-copy">
                <span class="mono">05 &middot; Personel Tersertifikasi</span>
                <h2>Data Asesor &amp; Trainer Sektor LSP</h2>
                <p>Personel bersertifikat yang mendukung pelatihan, pendampingan, dan penilaian kompetensi di lingkungan LSP.</p>
            </div>
            <div class="section__right">
                <span class="section__right-label">Total Personel</span>
                <span class="section__right-value">{{ count($dmi['personnel']) }} orang</span>
            </div>
        </div>

        <div class="grid-assessors">
            @foreach ($dmi['personnel'] as $person)
                <article class="person">
                    <div class="person__media">
                        <span class="person__initials" aria-hidden="true">{{ $person['initials'] }}</span>
                        <img
                            src="{{ $person['photo'] }}"
                            alt="Foto {{ $person['name'] }}"
                            loading="lazy"
                            decoding="async"
                            referrerpolicy="no-referrer"
                            style="object-position:{{ $person['focal'] }}"
                            data-remove-on-error
                        >
                        <div class="person__scrim" aria-hidden="true"></div>
                    </div>

                    <div class="person__body">
                        <span class="person__role">{{ $person['role'] }}</span>
                        <h3>{{ $person['name'] }}</h3>
                        <p class="person__bio">{{ $person['bio'] }}</p>

                        <div class="person__actions">
                            {{-- Email staf TIDAK dicetak plaintext: nilainya
                                 di-encode base64 dan baru dirakit saat tombol
                                 diklik, sehingga panen alamat lewat regex/HTML
                                 tidak lagi sepele. --}}
                            <button
                                type="button"
                                class="person__btn"
                                data-copy-b64="{{ base64_encode($person['email']) }}"
                                aria-label="Salin alamat email {{ $person['name'] }}"
                            >
                                <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                                <span data-copy-label>Salin Email</span>
                            </button>
                            <a
                                class="person__btn"
                                href="{{ $person['instagram'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                aria-label="Instagram {{ $person['name'] }}"
                            >
                                <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="20" x="2" y="2" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"/><line x1="17.5" x2="17.51" y1="6.5" y2="6.5"/></svg>
                                <span>Instagram</span>
                            </a>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

{{-- 06 · Kontak & Lokasi --}}
<section id="kontak" class="section section--plain">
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
            @include('partials.contact-form')
            @include('partials.contact-cards')
        </div>
    </div>
</section>

@push('scripts')
@include('partials.catalog-modals', ['programs' => $programs])
@include('partials.verify-modal')
@endpush

@endsection

@push('scripts')
    <script src="{{ asset('js/pow-solver.js') }}?v={{ filemtime(public_path('js/pow-solver.js')) }}" data-worker-v="{{ filemtime(public_path('js/pow-worker.js')) }}" defer></script>
    <script src="{{ asset('js/reg-pow-boot.js') }}?v={{ filemtime(public_path('js/reg-pow-boot.js')) }}" defer></script>
    <script src="{{ asset('js/cert-renderer.js') }}?v={{ filemtime(public_path('js/cert-renderer.js')) }}" defer></script>
@endpush
