@extends('layouts.site')

@section('title', 'Verifikasi Sertifikat · TUK-2121-067')

@section('content')
<section class="section section--plain">
    <div class="wrap">
        <div class="section__head section__head--catalog">
            <div class="section__head-copy">
                <span class="mono">03 &middot; Verifikasi Sertifikat BNSP</span>
                <h2>Periksa keaslian sertifikat kompetensi</h2>
                <p>Masukkan ID sertifikat seperti yang tercetak pada lembar sertifikat. Pemeriksaan bersifat publik, tanpa akun, dan menyertakan cap integritas SHA-256.</p>
            </div>
            <div class="section__right">
                <span class="section__right-label">Lembaga Penerbit</span>
                <span class="section__right-value">{{ config('dmi.tuk') }}</span>
            </div>
        </div>

        <form class="verify-form" method="GET" action="{{ route('verifikasi') }}" style="margin-bottom:16px">
            <input
                type="text"
                name="cert"
                value="{{ $raw }}"
                placeholder="DMI-BNSP-2026-BI-0042"
                aria-label="ID Sertifikat"
                autocomplete="off"
                spellcheck="false"
                required
            >
            <button class="btn btn--accent btn--lg" type="submit">Verifikasi</button>
        </form>

        <div class="sample-ids" style="flex-direction:row;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:28px">
            <span style="font-size:12px;color:var(--ink-muted)">Coba contoh:</span>
            @foreach ($samples as $sample)
                <a class="sample-id" href="{{ route('verifikasi', ['cert' => $sample]) }}" style="width:auto;height:34px;padding:0 12px">
                    <span>{{ $sample }}</span>
                </a>
            @endforeach
        </div>

        @if (! $searched)
            <div class="spec-card" style="max-width:680px">
                <div class="spec-card__label">Format ID Sertifikat</div>
                <code class="spec-card__format">DMI-BNSP-YYYY-XX-NNNN</code>
                <p style="font-size:13.5px;color:var(--ink-soft)">
                    Pilih salah satu ID contoh di atas atau ketik nomor sertifikat pada kolom pencarian untuk menampilkan pratinjau sertifikat serta cap integritas SHA-256.
                </p>
            </div>
        @elseif ($certificate === null)
            @php($validFormat = preg_match('/^DMI-BNSP-\d{4}-[A-Z]{2,4}-\d{4}$/', $raw) === 1)
            <div class="alert alert--error" role="status">
                <strong>Sertifikat tidak ditemukan ({{ $raw }})</strong>
                @if (! $validFormat)
                    Format yang berlaku adalah <code>DMI-BNSP-TAHUN-KODE-NOMOR</code>, contoh <code>DMI-BNSP-2026-BI-0042</code>.
                @else
                    Format ID sesuai, namun belum terdaftar pada basis data {{ config('dmi.tuk') }}. Hubungi admisi untuk konfirmasi.
                @endif
            </div>
        @else
            <article class="cert" id="kartu-sertifikat">
                <div class="cert__seal" aria-hidden="true">BNSP<br>TUK 067</div>

                @if ($certificate->status === 'active')
                    <span class="cert__stamp">● TERVERIFIKASI — SERTIFIKAT AKTIF</span>
                @else
                    <span class="cert__stamp cert__stamp--revoked">● SERTIFIKAT DICABUT (REVOKED)</span>
                @endif

                <p class="mono">Sertifikat Kompetensi Kerja · {{ $certificate->cert_id }}</p>
                <h3>{{ $certificate->holder }}</h3>
                <p style="font-size:15px;color:var(--ink-soft)">{{ $certificate->scheme }}</p>

                <div class="cert__rows">
                    <div><span>Nomor Registrasi BNSP</span><strong style="font-family:var(--font-mono)">{{ $certificate->reg_bnsp }}</strong></div>
                    <div><span>Kelompok Unit SKKNI</span><strong style="font-family:var(--font-mono)">{{ $certificate->unit_group ?: '—' }}</strong></div>
                    <div><span>Asesor Kompetensi</span><strong>{{ $certificate->assessor }}</strong></div>
                    <div><span>Tanggal Terbit</span><strong>{{ $certificate->issued_label ?: $certificate->issued->format('Y-m-d') }}</strong></div>
                    <div><span>Masa Berlaku</span><strong>{{ $certificate->valid_label }}</strong></div>
                    <div><span>Lembaga</span><strong>{{ $certificate->tuk }} · {{ $certificate->lsp }}</strong></div>
                </div>

                <div class="cert__integrity">
                    <span class="mono">cap integritas sha-256</span>
                    <code>{{ $digest }}</code>
                </div>

                <div class="cert__actions">
                    <button class="btn" type="button" data-print-certificate>Cetak Sertifikat</button>
                    <button class="btn btn--ghost" type="button" data-copy="{{ $digest }}">
                        <span data-copy-label>Salin Hash</span>
                    </button>
                    <a class="btn btn--ghost" href="{{ route('verifikasi') }}">Cari ID Lain</a>
                </div>
            </article>
        @endif
    </div>
</section>
@endsection
