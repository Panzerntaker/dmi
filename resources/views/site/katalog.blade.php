@extends('layouts.site')

@section('title', 'Katalog Skema & Pelatihan · TUK-2121-067')

@section('content')
<section class="section">
    <div class="wrap">
        <div class="section__head">
            <div>
                <span class="mono">katalog skema · {{ config('dmi.tuk') }}</span>
                <h2>Program Sertifikasi &amp; Pelatihan</h2>
                <p>Skema sertifikasi BNSP berbasis SKKNI dan pelatihan teknis mandiri. Teori daring, uji kompetensi tatap muka di laboratorium TUK Bekasi.</p>
            </div>
            <span class="section__count">Lisensi {{ config('dmi.lsp') }}</span>
        </div>

        <div class="filters">
            <a href="{{ route('katalog', array_filter(['q' => $q])) }}" class="{{ $cat === '' || $cat === 'semua' ? 'is-active' : '' }}">Semua</a>
            @foreach ($categories as $category)
                <a href="{{ route('katalog', array_filter(['cat' => $category->cat, 'q' => $q])) }}"
                   class="{{ $cat === $category->cat ? 'is-active' : '' }}">
                    {{ $category->cat_label }} · {{ $category->total }}
                </a>
            @endforeach
        </div>

        <form class="search-row" method="GET" action="{{ route('katalog') }}" role="search">
            @if ($cat !== '' && $cat !== 'semua')
                <input type="hidden" name="cat" value="{{ $cat }}">
            @endif
            <input type="search" name="q" value="{{ $q }}" placeholder="Cari judul, kode unit SKKNI, atau kompetensi…" aria-label="Cari program">
            <button class="btn" type="submit">Cari</button>
            @if ($q !== '' || ($cat !== '' && $cat !== 'semua'))
                <a class="btn btn--ghost" href="{{ route('katalog') }}">Reset</a>
            @endif
        </form>

        <p class="mono" style="margin-bottom:20px">Menampilkan {{ $programs->count() }} dari {{ $total }} program aktif</p>

        @if ($programs->isEmpty())
            <div class="empty">
                <p style="font-weight:600;color:var(--ink)">Tidak ada program yang cocok</p>
                <p style="margin-top:6px">Ubah kata kunci atau pilih kategori lain. Pencarian mencakup judul, kode unit SKKNI, dan deskripsi kompetensi.</p>
                <a class="btn btn--ghost btn--sm" href="{{ route('katalog') }}" style="margin-top:14px">Reset filter</a>
            </div>
        @else
            <div class="grid-3">
                @foreach ($programs as $program)
                    @include('partials.program-card', ['program' => $program])
                @endforeach
            </div>
        @endif
    </div>
</section>
@endsection
