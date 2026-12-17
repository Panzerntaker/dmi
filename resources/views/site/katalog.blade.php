@extends('layouts.site')

@section('title', 'Katalog Skema & Pelatihan · PT Dharma Masagi Indonesia')

@section('content')
@php
    $dmi ??= config('dmi');
    // TODO100 #65 (wave-11): $catCounts kini dari SiteController (tanpa query di blade).
    $filterLabels = [
        'semua' => 'Semua',
        'bnsp' => 'Sertifikasi BNSP',
        'data' => 'Data & BI',
        'rpl' => 'Rekayasa Perangkat Lunak',
        'bisnis' => 'Manajemen & Bisnis',
    ];
    $activeKey = $cat === '' ? 'semua' : $cat;
@endphp
<section class="section section--plain" data-catalog-root>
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
            <form class="search-box" method="GET" action="{{ route('katalog') }}" role="search">
                @if ($cat !== '' && $cat !== 'semua')
                    <input type="hidden" name="cat" value="{{ $cat }}">
                @endif
                <svg class="icon icon--sm search-box__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input type="search" name="q" value="{{ $q }}" placeholder="Cari program, skema, atau kode unit..." aria-label="Cari program">
            </form>

            <div class="filters" role="group" aria-label="Filter kategori program">
                @foreach ($filterLabels as $key => $label)
                    <a
                        href="{{ route('katalog', array_filter(['cat' => $key === 'semua' ? null : $key, 'q' => $q])) }}"
                        class="{{ $activeKey === $key ? 'is-active' : '' }}"
                    >
                        <span>{{ $label }}</span>
                        <span class="filters__count">{{ $catCounts[$key] }}</span>
                    </a>
                @endforeach
            </div>
        </div>

        <p class="catalog-status">
            Menampilkan <strong>{{ $programs->count() }}</strong> dari <span class="tabular">{{ $total }}</span> program
            @if ($q !== '')
                untuk &ldquo;{{ $q }}&rdquo;
            @endif
        </p>

        @if ($programs->isEmpty())
            <div class="empty">
                <h3 style="font-size:16px;margin-bottom:6px">Tidak ada program yang cocok</h3>
                <p style="font-size:14px;color:var(--ink-soft);max-width:44ch;margin:0 auto 18px">
                    Ubah kata kunci atau pilih kategori lain. Pencarian mencakup judul, kode unit SKKNI, dan deskripsi kompetensi.
                </p>
                <a class="btn btn--ghost" href="{{ route('katalog') }}">Reset filter</a>
            </div>
        @else
            <div class="grid-3">
                @foreach ($programs as $i => $program)
                    @include('partials.program-card', ['program' => $program, 'index' => $i + 1, 'liveDrawer' => true])
                @endforeach
            </div>
        @endif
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
