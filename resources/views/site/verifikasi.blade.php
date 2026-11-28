@extends('layouts.site')

@section('title', 'Verifikasi Sertifikat · TUK-2121-067')
@section('description', 'Periksa keaslian sertifikat kompetensi BNSP yang diterbitkan TUK-2121-067 PT Dharma Masagi Indonesia. Tanpa login, tanpa data berlebih.')

@section('content')
<section class="section">
    <div class="wrap" style="max-width:920px">
        <div class="section__head">
            <div>
                <span class="mono">verifikasi sertifikat</span>
                <h2>Periksa keaslian sertifikat dalam satu langkah.</h2>
                <p>Masukkan ID yang tercetak pada sertifikat. Pemeriksaan tidak memerlukan akun dan hanya menampilkan data yang tercetak pada sertifikat.</p>
            </div>
            <span class="section__count">Tanpa login</span>
        </div>

        <form class="verify-form" method="GET" action="{{ route('verifikasi') }}">
            <input
                type="text"
                name="cert"
                id="cert-input"
                value="{{ $raw }}"
                placeholder="DMI-BNSP-YYYY-XX-NNNN"
                aria-label="ID sertifikat"
                autocomplete="off"
                spellcheck="false"
                required
                maxlength="32"
            >
            <button class="btn btn--accent" type="submit">
                <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <span>Verifikasi</span>
            </button>
        </form>

        @if (! empty($samples))
            <div class="sample-ids">
                <span class="mono">Coba contoh</span>
                @foreach ($samples as $sample)
                    <a class="sample-id" href="{{ route('verifikasi', ['cert' => $sample]) }}">
                        {{ $sample }}
                        <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
                    </a>
                @endforeach
            </div>
        @endif

        <p class="hint" style="margin-top:10px">Format ID: DMI-BNSP-YYYY-XX-NNNN · XX adalah kode skema (BI, DS, …).</p>

        @if ($searched)
            <div style="margin-top:28px">
                @if ($certificate === null)
                    <div class="alert alert--error" role="alert" style="margin-bottom:0">
                        <strong>Sertifikat tidak ditemukan</strong>
                        <span>ID <span class="mono" style="font-size:12px">{{ $raw }}</span> tidak terdaftar pada basis data {{ config('dmi.tuk') }}. Periksa kembali penulisan ID atau hubungi admisi.</span>
                    </div>
                @else
                    <article class="cert" id="certificate-preview">
                        <span class="cert__seal" aria-hidden="true">BNSP<br>SKKNI</span>

                        <span class="cert__stamp {{ $certificate->status === 'revoked' ? 'cert__stamp--revoked' : '' }}">
                            <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                @if ($certificate->status === 'revoked')
                                    <circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/>
                                @else
                                    <path d="M12 3l7 3v6c0 4.4-3 8-7 9-4-1-7-4.6-7-9V6l7-3Z"/><path d="M9 12l2 2 4-4"/>
                                @endif
                            </svg>
                            {{ $certificate->status === 'revoked' ? 'Dicabut' : 'Terdaftar & aktif' }}
                        </span>

                        <span class="mono">sertifikat kompetensi · {{ $certificate->tuk }}</span>
                        <h3>{{ $certificate->holder }}</h3>
                        <p style="font-size:14.5px;color:var(--ink-soft)">{{ $certificate->scheme }}</p>

                        <div class="cert__rows">
                            <div><span>ID sertifikat</span><strong style="font-family:var(--font-mono);font-size:13px">{{ $certificate->cert_id }}</strong></div>
                            <div><span>Kelompok unit</span><strong>{{ $certificate->unit_group ?: '—' }}</strong></div>
                            <div><span>Tanggal terbit</span><strong>{{ $certificate->issued_label }}</strong></div>
                            <div><span>Masa berlaku</span><strong>{{ $certificate->valid_label }}</strong></div>
                            <div><span>Asesor</span><strong>{{ $certificate->assessor }}</strong></div>
                            <div><span>Registrasi BNSP</span><strong>{{ $certificate->reg_bnsp }}</strong></div>
                            <div><span>TUK</span><strong>{{ $certificate->tuk }}</strong></div>
                            <div><span>LSP</span><strong>{{ $certificate->lsp }}</strong></div>
                        </div>

                        <div class="cert__integrity">
                            <span class="mono">
                                <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline;vertical-align:-3px;margin-right:5px"><path d="M12 3l7 3v6c0 4.4-3 8-7 9-4-1-7-4.6-7-9V6l7-3Z"/><path d="M9 12l2 2 4-4"/></svg>
                                cap integritas sha-256
                            </span>
                            <code>{{ $digest }}</code>
                            <p class="hint" style="margin-top:8px">
                                Digest dihitung dari ID, nama pemegang, skema, kelompok unit, tanggal terbit, dan nomor registrasi BNSP.
                                Perubahan satu karakter pada sertifikat akan mengubah seluruh rangkaian.
                            </p>
                        </div>

                        @if ($certificate->status === 'revoked')
                            <p style="margin-top:16px;font-size:13px;color:var(--danger);font-weight:600">
                                Sertifikat ini berstatus dicabut dan tidak berlaku. Hubungi admisi untuk keterangan lebih lanjut.
                            </p>
                        @endif

                        <div class="cert__actions">
                            <button type="button" class="btn btn--ghost btn--sm" data-print-certificate>
                                <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 17h12v4H6z"/></svg>
                                <span>Cetak pratinjau</span>
                            </button>
                            <a class="btn btn--ghost btn--sm" href="{{ route('verifikasi') }}">
                                <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/></svg>
                                <span>Periksa ID lain</span>
                            </a>
                        </div>
                    </article>
                @endif
            </div>
        @else
            <div class="grid-2" style="margin-top:28px;align-items:start">
                <div class="panel">
                    <span class="mono">cara kerja</span>
                    <ol class="mission" style="margin-top:14px">
                        <li><span>Masukkan ID yang tercetak pada sertifikat.</span></li>
                        <li><span>Sistem mencocokkan skema, asesor, dan nomor registrasi BNSP.</span></li>
                        <li><span>Status aktif atau dicabut ditampilkan apa adanya, tanpa data tambahan.</span></li>
                    </ol>
                </div>
                <div class="panel panel--accent">
                    <span class="mono">apa yang diperiksa</span>
                    <ul class="detail-list" style="margin-top:14px">
                        <li><span>Keberadaan ID pada registry resmi {{ config('dmi.tuk') }}.</span></li>
                        <li><span>Kesesuaian pemegang, skema, dan kelompok unit kompetensi.</span></li>
                        <li><span>Nomor registrasi BNSP serta asesor yang menandatangani.</span></li>
                        <li><span>Masa berlaku dan status pencabutan bila ada.</span></li>
                    </ul>
                </div>
            </div>
        @endif
    </div>
</section>

<script>
    (function () {
        var printBtn = document.querySelector('[data-print-certificate]');
        if (printBtn) {
            printBtn.addEventListener('click', function () { window.print(); });
        }

        // Prefill cepat: klik contoh ID mengisi input tanpa submit (bila JS aktif).
        document.querySelectorAll('.sample-id').forEach(function (link) {
            link.addEventListener('click', function (event) {
                if (event.metaKey || event.ctrlKey || event.shiftKey) return;
                var input = document.getElementById('cert-input');
                if (!input) return;
                event.preventDefault();
                input.value = link.textContent.trim();
                input.focus();
            });
        });
    })();
</script>
@endsection
