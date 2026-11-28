@extends('layouts.site')

@section('title', 'Verifikasi Sertifikat · TUK-2121-067')

@section('content')
<section class="section">
    <div class="wrap" style="max-width:900px">
        <div class="section__head">
            <div>
                <span class="mono">verifikasi sertifikat</span>
                <h2>Periksa keaslian sertifikat dalam satu langkah.</h2>
                <p>Masukkan ID yang tercetak pada sertifikat. Pemeriksaan tidak memerlukan akun dan hanya menampilkan data yang tercetak pada sertifikat.</p>
            </div>
            <span class="section__count">Tanpa login</span>
        </div>

        <form class="verify-form" method="GET" action="{{ route('verifikasi') }}">
            <input type="text" name="cert" value="{{ $raw }}" placeholder="DMI-BNSP-YYYY-XX-NNNN" aria-label="ID sertifikat" required maxlength="32">
            <button class="btn btn--accent" type="submit">Verifikasi</button>
        </form>
        <p class="hint" style="margin-top:8px">Format ID: DMI-BNSP-YYYY-XX-NNNN · XX adalah kode skema (BI, DS, …).</p>

        @if ($searched)
            <div style="margin-top:28px">
                @if ($certificate === null)
                    <div class="alert alert--error" role="alert" style="margin-bottom:0">
                        <strong>Sertifikat tidak ditemukan</strong>
                        ID <span class="mono" style="font-size:12px">{{ $raw }}</span> tidak terdaftar pada basis data {{ config('dmi.tuk') }}.
                        Periksa kembali penulisan ID atau hubungi admisi.
                    </div>
                @else
                    <div class="cert">
                        <span class="cert__stamp {{ $certificate->status === 'revoked' ? 'cert__stamp--revoked' : '' }}">
                            {{ $certificate->status === 'revoked' ? 'Dicabut' : 'Terdaftar & aktif' }}
                        </span>
                        <span class="mono">sertifikat kompetensi</span>
                        <h3 style="margin-top:8px">{{ $certificate->holder }}</h3>
                        <p style="font-size:14px;color:var(--ink-soft)">{{ $certificate->scheme }}</p>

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

                        @if ($certificate->status === 'revoked')
                            <p style="margin-top:16px;font-size:13px;color:var(--danger);font-weight:600">
                                Sertifikat ini berstatus dicabut dan tidak berlaku. Hubungi admisi untuk keterangan lebih lanjut.
                            </p>
                        @endif
                    </div>
                @endif
            </div>
        @else
            <div class="panel" style="margin-top:28px">
                <span class="mono">cara kerja</span>
                <ol class="mission" style="margin-top:14px">
                    <li><span>Masukkan ID yang tercetak pada sertifikat.</span></li>
                    <li><span>Sistem mencocokkan skema, asesor, dan nomor registrasi BNSP.</span></li>
                    <li><span>Status aktif atau dicabut ditampilkan apa adanya, tanpa data tambahan.</span></li>
                </ol>
            </div>
        @endif
    </div>
</section>
@endsection
