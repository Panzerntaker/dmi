@extends('layouts.site')

@section('title', 'Verifikasi Sertifikat · PT Dharma Masagi Indonesia')

{{-- Halaman hasil verifikasi tidak boleh diindeks: URL-nya memuat ID sertifikat,
     dan ID yang terindeks mesin pencari = daftar target siap pakai untuk
     ditebak/diverifikasi otomatis. --}}
@section('robots', 'noindex, nofollow, noarchive')

@section('content')
@php
    $dmi ??= config('dmi');
@endphp
<section class="section section--plain">
    <div class="wrap">
        @include('partials.flash')
        <div class="verify-shell">
            <div class="section__head section__head--catalog">
                <div class="section__head-copy">
                    <span class="mono">03 &middot; Verifikasi Sertifikat BNSP</span>
                    <h2>Periksa keaslian sertifikat kompetensi</h2>
                    <p>Masukkan ID sertifikat seperti yang tercetak pada lembar sertifikat. Pemeriksaan bersifat publik, tanpa akun, dan menyertakan pratinjau WebP serta cap integritas SHA-256.</p>
                </div>
                <div class="section__right">
                    <span class="section__right-label">Lembaga Penerbit</span>
                    <span class="section__right-value">{{ $dmi['short'] }}</span>
                </div>
            </div>

            <form class="verify-form-wrap" method="GET" action="{{ route('verifikasi') }}" style="margin-bottom:14px">
                <div class="verify-form">
                    <input
                        type="text"
                        name="cert"
                        value="{{ $raw }}"
                        placeholder="DMI-BNSP-2026-XX-0001-7QX9K2MA"
                        aria-label="ID Sertifikat"
                        autocomplete="off"
                        spellcheck="false"
                        required
                    >
                    <button class="btn btn--accent btn--lg" type="submit">Verifikasi</button>
                </div>

                @if ($challengeRequired)
                    <div class="verify-challenge-box" data-verify-challenge-box>
                        <div class="verify-challenge-box__head">
                            <strong>Verifikasi Keamanan Diperlukan</strong>
                            <span>Aktif setelah {{ $missThreshold }} pencarian sertifikat dari koneksi Anda. Setiap pencarian dihitung, berhasil maupun tidak.</span>
                        </div>
                        @if ($turnstileSiteKey !== '')
                            <div class="cf-turnstile" data-sitekey="{{ $turnstileSiteKey }}" data-theme="auto"></div>
                            <script nonce="@cspNonce" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                        @elseif ($fallbackChallenge !== null)
                            <div class="verify-challenge-box__row" data-pow-box
                                 data-pow-challenge="{{ $fallbackChallenge['challenge'] }}"
                                 data-pow-difficulty="{{ $fallbackChallenge['difficulty'] }}">
                                <label for="verifyChallengeAnswer">
                                    {{ $fallbackChallenge['prompt'] }}
                                    <span data-pow-status style="display:block;font-size:12px;color:var(--ink-muted);margin-top:2px">Menghitung bukti kerja…</span>
                                </label>
                                <input type="hidden" name="_challenge_token" value="{{ $fallbackChallenge['token'] }}">
                                <input type="hidden" name="_challenge_answer" value="" data-pow-answer>
                                <noscript>
                                    <span style="font-size:12.5px;color:var(--danger)">
                                        JavaScript diperlukan untuk menyelesaikan verifikasi keamanan.
                                    </span>
                                </noscript>
                            </div>
                        @endif
                    </div>
                @endif
            </form>

            @if (! empty($samples))
                <div class="sample-ids" style="flex-direction:row;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:24px">
                    <span style="font-size:12px;color:var(--ink-muted)">Coba contoh:</span>
                    @foreach ($samples as $sample)
                        <a class="sample-id" href="{{ route('verifikasi', ['cert' => $sample]) }}" style="width:auto;height:32px;padding:0 12px;font-size:11.5px">
                            <span>{{ $sample }}</span>
                        </a>
                    @endforeach
                </div>
            @endif

            @if ($blockedByChallenge)
                <div class="alert alert--warn" data-testid="verify-challenge-blocked" role="status">
                    <strong>{{ $challengeError !== '' ? $challengeError : 'Pencarian sementara membutuhkan verifikasi keamanan.' }}</strong>
                    <span style="display:block;margin-top:4px;font-size:13px">
                        Selesaikan verifikasi di atas lalu klik tombol Verifikasi untuk melanjutkan.
                    </span>
                </div>
            @elseif (! $searched)
                <div class="spec-card">
                    <div class="spec-card__label">Format ID Sertifikat</div>
                    <code class="spec-card__format">DMI-BNSP-YYYY-XX-NNNN-XXXXXXXX</code>
                    <p style="font-size:13.5px;color:var(--ink-soft)">
                        Pilih salah satu ID contoh di atas atau ketik nomor sertifikat pada kolom pencarian untuk menampilkan pratinjau sertifikat resmi serta cap integritas SHA-256.
                    </p>
                </div>
            @elseif ($certificate === null)
                @php
                    $validFormat = preg_match('/^DMI-BNSP-\d{4}-[A-Z]{2,4}-\d{4}(-[0-9A-HJKMNP-TV-Z]{8})?$/', $raw) === 1;
                @endphp
                <div class="alert alert--error" role="status">
                    <strong>Sertifikat tidak ditemukan ({{ $raw }})</strong>
                    @if (! $validFormat)
                        Format yang berlaku adalah <code>DMI-BNSP-TAHUN-KODE-NOMOR-BLOKACAK</code>, contoh <code>DMI-BNSP-2026-XX-0001-7QX9K2MA</code>.
                    @else
                        Format ID sesuai, namun belum terdaftar pada basis data {{ $dmi['name'] }}. Hubungi admisi untuk konfirmasi.
                    @endif
                </div>
            @else
                {{-- Kartu Verifikasi Digital WebP (identik OG VerifyModal.tsx) --}}
                <div
                    id="verifikasi-webp-panel"
                    class="verify-result-card {{ $certificate->status === 'revoked' ? 'verify-result-card--revoked' : '' }} is-hidden"
                    data-page-cert='{!! json_encode([
                        'certId' => $certificate->cert_id,
                        'holder' => $displayHolder,
                        'holderMasked' => $holderMasked,
                        'scheme' => $certificate->scheme,
                        'unitGroup' => $certificate->unit_group,
                        'issued' => $certificate->issued?->format('Y-m-d'),
                        'issuedLabel' => $certificate->issued_label ?: $certificate->issued?->format('Y-m-d'),
                        'validLabel' => $certificate->valid_label,
                        'assessor' => $certificate->assessor,
                        'regBnsp' => $certificate->reg_bnsp,
                        'tuk' => $displayTuk,
                        'lsp' => $certificate->lsp,
                        'status' => $certificate->status,
                        'digest' => $hexDigest,
                        'validUntil' => $certificate->validUntilDate()?->format('Y-m-d'),
                        'expired' => $certificate->isExpired(),
                    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}'
                    style="margin-bottom:20px"
                >
                    <div class="verify-result-card__head">
                        @php
                            $certExpired = $certificate->isExpired();
                            $certBad = $certificate->status === 'revoked' || $certExpired;
                        @endphp
                        <span style="font-size:12.5px;font-weight:600;color:{{ $certBad ? 'var(--danger)' : 'var(--ok)' }}">
                            @if ($certificate->status === 'revoked')
                                Sertifikat Dicabut (Revoked)
                            @elseif ($certExpired)
                                Sertifikat Kedaluwarsa
                            @else
                                Terverifikasi / Sertifikat BNSP Valid
                            @endif
                        </span>
                        <span class="mono" style="color:var(--ink);font-size:12px">{{ $certificate->cert_id }}</span>
                    </div>

                    <div class="verify-result-card__body">
                        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">
                            <span class="mono" style="color:var(--ink-muted);font-size:10.5px">
                                Pratinjau Sertifikat Digital
                                <span data-page-webp-meta style="color:var(--accent-strong);margin-left:6px"></span>
                            </span>
                            <div style="display:flex;flex-wrap:wrap;gap:8px">
                                <button type="button" class="btn btn--soft btn--sm" data-page-zoom>Perbesar</button>
                                <button type="button" class="btn btn--sm" data-page-download>Simpan PDF</button>
                                <button type="button" class="btn btn--ghost btn--sm" data-print-certificate>Cetak Sertifikat</button>
                            </div>
                        </div>

                        <div class="webp-frame">
                            <button type="button" class="webp-frame__btn" data-page-zoom aria-label="Perbesar pratinjau sertifikat">
                                <img data-page-webp-img src="" alt="Sertifikat Kompetensi {{ $certificate->cert_id }} atas nama {{ $displayHolder }}">
                            </button>
                        </div>

                        <div>
                            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px">
                                <div data-testid="verify-holder-name" style="font-family:var(--font-display);font-size:19px;font-weight:700;color:var(--ink)">{{ $displayHolder }}</div>
                                @if ($holderMasked)
                                    <span class="verify-privacy-note">Privasi UU PDP · Disamarkan sebagian</span>
                                @endif
                            </div>
                            <div style="font-size:14px;font-weight:500;color:var(--accent-strong)">{{ $certificate->scheme }}</div>
                        </div>

                        <dl class="verify-dl">
                            <div>
                                <dt>Skema / Grup Unit</dt>
                                <dd>{{ $certificate->scheme }} / {{ $certificate->unit_group ?: '—' }}</dd>
                            </div>
                            <div>
                                <dt>Asesor</dt>
                                <dd>{{ $certificate->assessor }}</dd>
                            </div>
                            <div>
                                <dt>No. Registrasi BNSP</dt>
                                <dd style="font-family:var(--font-mono)">{{ $certificate->reg_bnsp }}</dd>
                            </div>
                            <div>
                                <dt>Masa Berlaku</dt>
                                <dd>{{ $certificate->issued_label ?: $certificate->issued?->format('Y-m-d') }} s/d {{ $certificate->valid_label }}</dd>
                            </div>
                            <div>
                                <dt>Lembaga</dt>
                                <dd>{{ $displayTuk }}</dd>
                            </div>
                            <div>
                                <dt>Induk LSP</dt>
                                <dd>{{ $certificate->lsp }}</dd>
                            </div>
                            <div>
                                <dt>Gelombang / Batch</dt>
                                <dd>{{ $certificate->batch_label ?: '—' }}</dd>
                            </div>
                            <div>
                                <dt>Versi Template</dt>
                                <dd style="font-family:var(--font-mono)">{{ $certificate->template_version ?: '—' }}</dd>
                            </div>
                        </dl>

                        <div class="curriculum-box">
                            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
                                <span class="mono" style="color:var(--ink-muted);font-size:10.5px">Cap Integritas / SHA-256</span>
                                <button type="button" class="btn btn--ghost btn--sm" data-copy="{{ $digest }}" style="height:28px;font-size:11px">
                                    <span data-copy-label>Salin</span>
                                </button>
                            </div>
                            <div style="font-family:var(--font-mono);font-size:11.5px;color:var(--ink);word-break:break-all">{{ $digest }}</div>
                        </div>
                    </div>
                </div>

                {{-- Pratinjau Diploma HTML Autentik (SSR / Cetak / Fallback tanpa JS) --}}
                <article class="cert" id="kartu-sertifikat">
                    @if ($certificate->status === 'active')
                        <span class="cert__stamp">● TERVERIFIKASI — SERTIFIKAT AKTIF</span>
                    @else
                        <span class="cert__stamp cert__stamp--revoked">● SERTIFIKAT DICABUT (REVOKED)</span>
                    @endif

                    <div class="cert__banner">
                        <div class="cert__brand">
                            <img src="{{ asset('images/dmi-brand-mark.png') }}" alt="{{ $dmi['name'] }}">
                            <div>
                                <div class="cert__brand-title">PT DHARMA MASAGI INDONESIA</div>
                                <div class="cert__brand-sub">{{ $diplomaSub }}</div>
                                <div class="cert__brand-lsp">Induk Sertifikasi: {{ $certificate->lsp }}</div>
                            </div>
                        </div>
                        <div class="cert__id-pill">
                            <span>{{ $certificate->status === 'revoked' ? 'STATUS: DICABUT (REVOKED)' : 'NOMOR SERTIFIKAT RESMI' }}</span>
                            <strong>{{ $certificate->cert_id }}</strong>
                        </div>
                    </div>

                    <div class="cert__center">
                        <span class="mono">Pengakuan Kompetensi Profesi &middot; SKKNI</span>
                        <h3>SERTIFIKAT KOMPETENSI</h3>
                        <div class="cert__rule" aria-hidden="true"></div>
                        <p style="font-size:13.5px;color:#42526b;max-width:56ch;margin:0 auto">
                            Diberikan sebagai pengakuan resmi atas pencapaian Standar Kompetensi Kerja Nasional Indonesia (SKKNI) kepada:
                        </p>

                        <div class="cert__holder">{{ $displayHolder }}</div>

                        <div class="cert__scheme-panel">
                            <span class="mono" style="color:#647082;font-size:10px">Dinyatakan kompeten pada skema sertifikasi okupasi</span>
                            <strong>{{ $certificate->scheme }}</strong>
                            <div class="cert__scheme-meta">
                                Grup Unit: {{ $certificate->unit_group ?: '—' }} &nbsp;&middot;&nbsp;
                                Berlaku: {{ $certificate->issued_label ?: $certificate->issued?->format('Y-m-d') }} s/d {{ $certificate->valid_label }} &nbsp;&middot;&nbsp;
                                Reg. Asesor: {{ $certificate->reg_bnsp }}
                            </div>
                        </div>
                    </div>

                    <div class="cert__sigs">
                        <div>
                            <div class="cert__sig-role">Penanggung Jawab Lembaga</div>
                            <div class="cert__sig-name">{{ $dmi['leader'] }}</div>
                            <div class="cert__sig-sub">Direktur Utama &middot; PT Dharma Masagi Indonesia</div>
                        </div>

                        <div class="cert__seal" aria-hidden="true">
                            DHARMA MASAGI<br>
                            {{ $certificate->status === 'revoked' ? 'DICABUT' : 'TERVERIFIKASI' }}<br>
                            SHA-256 SEAL
                        </div>

                        <div>
                            <div class="cert__sig-role">Kota Bekasi, {{ $certificate->issued_label ?: $certificate->issued?->format('Y-m-d') }} &middot; Asesor Kompetensi</div>
                            <div class="cert__sig-name">{{ $certificate->assessor }}</div>
                            <div class="cert__sig-sub">No. Reg. BNSP: {{ $certificate->reg_bnsp }}</div>
                        </div>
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
    </div>
</section>

@include('partials.verify-modal')

<script nonce="@cspNonce">
(function () {
    // Selesaikan proof-of-work tantangan fallback lalu isi field tersembunyi.
    var box = document.querySelector('[data-pow-box]');
    if (!box) return;
    var status = box.querySelector('[data-pow-status]');
    var answer = box.querySelector('[data-pow-answer]');
    var challenge = box.getAttribute('data-pow-challenge') || '';
    var difficulty = parseInt(box.getAttribute('data-pow-difficulty'), 10) || 0;

    // pow-solver.js di <head> memakai `defer`, jadi ia baru dieksekusi SETELAH
    // dokumen selesai diparse — sementara skrip inline ini berjalan saat parsing.
    // Tanpa penantian, window.DmiPow masih undefined dan status tertinggal di
    // "Menghitung bukti kerja…" selamanya: tantangan tidak pernah terpecahkan
    // dan setiap orang yang lewat ambang pencarian tidak bisa memverifikasi.
    var waited = 0;
    var boot = function () {
        if (!window.DmiPow) {
            waited += 100;
            if (waited < 10000) {
                window.setTimeout(boot, 100);
            } else if (status) {
                status.textContent = 'Gagal memuat penghitung bukti kerja. Muat ulang halaman.';
            }
            return;
        }

        window.setTimeout(function () {
            var nonce = window.DmiPow.solve(challenge, difficulty);
            if (!nonce) {
                if (status) status.textContent = 'Gagal menghitung bukti kerja. Muat ulang halaman.';
                return;
            }
            if (answer) answer.value = nonce;
            if (status) status.textContent = 'Bukti kerja selesai. Klik Verifikasi untuk melanjutkan.';
        }, 0);
    };

    boot();
})();
</script>
@endsection
