<div id="verifyModal" class="backdrop backdrop--modal" role="dialog" aria-modal="true" aria-labelledby="verifyModalTitle">
    <div class="modal-card modal-card--wide">
        <div class="dialog__head">
            <div>
                <h2 id="verifyModalTitle" style="font-size:18px">Verifikasi Sertifikat BNSP</h2>
                <p style="font-size:12px;color:var(--ink-muted);margin-top:2px">
                    Pratinjau sertifikat WebP &amp; cap integritas SHA-256 &middot; {{ config('dmi.short') }}
                </p>
            </div>
            <button type="button" class="dialog__close" data-close-verify aria-label="Tutup dialog verifikasi">
                <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>

        <div class="dialog__body" style="gap:16px">
            <form class="inline-form" data-verify-modal-form style="display:flex;gap:10px">
                <input
                    type="text"
                    data-verify-modal-input
                    placeholder="DMI-BNSP-2026-XX-0001-7QX9K2MA"
                    aria-label="ID sertifikat"
                    autocomplete="off"
                    spellcheck="false"
                    style="flex:1;height:44px;font-family:var(--font-mono);text-transform:uppercase"
                >
                <button type="submit" class="btn btn--accent btn--lg" data-verify-modal-submit>Verifikasi</button>
            </form>

            <div class="verify-challenge-box is-hidden" data-verify-modal-challenge></div>

            @if (! empty($dmi['verify_samples']))
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:12px;color:var(--ink-muted)">
                    <span>Coba contoh:</span>
                    @foreach ($dmi['verify_samples'] as $sampleId)
                        <button type="button" class="sample-id" data-open-verify="{{ $sampleId }}" style="width:auto;height:30px;padding:0 10px;font-size:11.5px">
                            {{ $sampleId }}
                        </button>
                    @endforeach
                </div>
            @endif

            <div data-verify-modal-result aria-live="polite">
                <div style="padding:24px;text-align:center;border:1px dashed var(--line-strong);border-radius:var(--radius);font-size:13.5px;color:var(--ink-muted)">
                    Masukkan ID sertifikat untuk memulai pemeriksaan.
                </div>
            </div>
        </div>

        <div class="dialog__foot">
            <span style="font-size:11.5px;color:var(--ink-muted)">Validasi resmi {{ config('dmi.name') }}</span>
            <button type="button" class="btn btn--ghost btn--sm" data-close-verify>Tutup</button>
        </div>
    </div>
</div>

<div id="certLightbox" class="backdrop backdrop--modal" style="z-index:60;background:rgba(5,12,24,0.82)" role="dialog" aria-modal="true" aria-label="Pratinjau penuh sertifikat">
    <div style="max-width:1120px;width:100%;display:grid;gap:12px">
        <div style="display:flex;align-items:center;justify-content:space-between;color:#f4efe6;font-size:12px">
            <span class="mono" data-lightbox-meta style="color:#f4efe6;text-transform:none;letter-spacing:0"></span>
            <div style="display:flex;align-items:center;gap:8px">
                <button type="button" class="btn btn--sm" data-lightbox-download style="background:#ede4d3;color:#0a1628">Simpan PDF</button>
                <button type="button" class="dialog__close" data-lightbox-close aria-label="Tutup pratinjau penuh" style="border-color:rgba(244,239,230,0.22);color:#f4efe6">
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>
        </div>
        <img data-lightbox-img src="" alt="Pratinjau penuh sertifikat" style="width:100%;height:auto;border-radius:12px;border:1px solid rgba(244,239,230,0.16);box-shadow:var(--shadow-lg)">
    </div>
</div>
