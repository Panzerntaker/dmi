@extends('admin.layout')

@section('title', 'Penerbitan & Registri Sertifikat BNSP')
@section('tab_label', 'Sertifikat BNSP')

@section('admin_content')
    @php
        $pf = $prefill ?? [
            'holder' => '',
            'scheme' => 'Business Intelligence Analyst',
            'unitGroup' => 'J.620100',
            'issued' => now()->toDateString(),
            'regBnsp' => 'MET.000.004921 2022',
            'batchId' => null,
            'batchLabel' => '',
            'registrationCode' => '',
        ];
        $defaultAssessor = old('assessor', $assessorOptions[0] ?? 'Yulianawati, SE., M.Pd., C.DMP., Gr.');
        $selectedBatchId = old('batchId', $pf['batchId']);
        $exportBundleParams = array_filter([
            'batch' => ($batchFilter ?? 'all') !== 'all' ? $batchFilter : null,
            'q' => ($q ?? '') !== '' ? $q : null,
        ]);
    @endphp

    <div class="admin-cert-grid">
        <form method="POST" action="{{ route('admin.certificates.store') }}" class="admin-panel" id="certIssueForm" style="padding: 20px;" data-next-seq="{{ (int) ($certificates->total() + 1) }}" data-digest-url="{{ route('admin.certificates.preview-digest') }}">
            @csrf

            <div class="u-mb-16">
                <h2 style="font-size: 14px; font-weight: 700; color: var(--ink); margin: 0;">
                    Terbitkan Sertifikat BNSP Baru
                </h2>
                <p class="muted" style="font-size: 12px; margin-top: 2px;">
                    Sertifikat langsung dapat diverifikasi pada portal publik beserta cap SHA-256.
                </p>
            </div>

            <div style="display: grid; gap: 12px; font-size: 12px;">
                <div>
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 4px;">
                        <label for="cId" style="margin: 0; font-size: 12px; font-weight: 500;">ID Sertifikat (DMI-BNSP-YYYY-XX-NNNN-XXXXXXXX)</label>
                        <span id="certIdModeBadge" class="mono" style="font-size: 10.5px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--accent-ink);">
                            Otomatis
                        </span>
                    </div>
                    <div style="display: flex; gap: 8px;">
                        <input id="cId" name="certId" type="text" required class="mono" style="text-transform: uppercase; flex: 1;"
                               value="{{ old('certId', $suggestedCertId ?? '') }}"
                               placeholder="DMI-BNSP-2026-BI-0001-7QX9K2MA">
                        <button type="button" id="cIdAutoBtn" class="admin-pill-btn" style="height: 40px; padding: 0 12px; flex-shrink: 0;">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/>
                                <path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/>
                                <path d="M8 16H3v5"/>
                            </svg>
                            <span>Auto</span>
                        </button>
                    </div>
                    <p class="muted" style="margin-top: 4px; font-size: 11px;">
                        Otomatis mengikuti kode skema &amp; tahun terbit (tetap bisa diubah manual).
                    </p>
                </div>

                <div>
                    <label for="cHolder" style="font-size: 12px; font-weight: 500;">Nama Pemegang Sertifikat</label>
                    <input id="cHolder" name="holder" type="text" required
                           value="{{ old('holder', $pf['holder']) }}"
                           placeholder="Nama lengkap sesuai KTP">
                </div>

                <div class="admin-form-grid-2">
                    <div>
                        <label for="cScheme" style="font-size: 12px; font-weight: 500;">Skema Kompetensi</label>
                        <input id="cScheme" name="scheme" type="text" required list="certSchemeSuggestions"
                               value="{{ old('scheme', $pf['scheme']) }}">
                        <datalist id="certSchemeSuggestions">
                            @foreach($programs as $prog)
                                <option value="{{ $prog->title }}"
                                        data-code="{{ $prog->reg_code }}"
                                        data-unit="{{ $prog->unit_group }}">
                            @endforeach
                        </datalist>
                    </div>
                    <div>
                        <label for="cGroup" style="font-size: 12px; font-weight: 500;">Grup Unit SKKNI</label>
                        <input id="cGroup" name="unitGroup" type="text" class="mono"
                               value="{{ old('unitGroup', $pf['unitGroup']) }}">
                    </div>
                </div>

                <div class="admin-form-grid-2">
                    <div>
                        <label for="cIssued" style="font-size: 12px; font-weight: 500;">Tanggal Terbit (Berlaku 3 Thn)</label>
                        <input id="cIssued" name="issued" type="date" required
                               value="{{ old('issued', $pf['issued']) }}">
                    </div>
                    <div>
                        <label for="cRegBnsp" style="font-size: 12px; font-weight: 500;">No. Registrasi Asesor BNSP</label>
                        <input id="cRegBnsp" name="regBnsp" type="text" required class="mono"
                               value="{{ old('regBnsp', $pf['regBnsp']) }}">
                    </div>
                </div>

                <div>
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 4px;">
                        <label for="cAssessorSelect" style="margin: 0; font-size: 12px; font-weight: 500;">Asesor Penguji</label>
                        <button type="button" id="cAssessorAddToggle"
                                style="background: transparent; border: 0; padding: 0; font-size: 11px; font-weight: 600; color: var(--accent-ink); cursor: pointer; display: inline-flex; align-items: center; gap: 4px;">
                            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                                <line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11"/>
                            </svg>
                            <span>Tambah Custom</span>
                        </button>
                    </div>

                    <input type="hidden" name="assessor" id="cAssessorValue" value="{{ $defaultAssessor }}">
                    <select id="cAssessorSelect">
                        @foreach($assessorOptions as $assessorName)
                            <option value="{{ $assessorName }}" @selected($defaultAssessor === $assessorName)>
                                {{ $assessorName }}
                            </option>
                        @endforeach
                        <option value="__CUSTOM__">+ Tambah Asesor Baru (Custom)...</option>
                    </select>

                    <div id="cCustomAssessorBox" style="display: none; margin-top: 8px; padding: 12px; border-radius: 9px; background: var(--paper-sunken); border: 1px solid var(--line);">
                        <label for="cCustomAssessorInput" style="font-size: 11px; margin-bottom: 6px;">Nama &amp; Gelar Asesor Baru</label>
                        <div style="display: flex; gap: 8px;">
                            <input id="cCustomAssessorInput" type="text" placeholder="Contoh: Dr. Budi Santoso, M.Kom." style="height: 36px;">
                            <button type="button" id="cCustomAssessorSave" class="admin-btn-navy">Simpan</button>
                            <button type="button" id="cCustomAssessorCancel" class="admin-pill-btn">Batal</button>
                        </div>
                    </div>
                </div>

                <div>
                    <label for="cBatchId" style="font-size: 12px; font-weight: 500;">Gelombang / Batch <span class="muted">(opsional)</span></label>
                    <select id="cBatchId" name="batchId">
                        <option value="">Tanpa Batch / Manual</option>
                        @foreach($programBatches ?? [] as $pb)
                            <option value="{{ $pb->id }}"
                                    data-batch-label="{{ $pb->label }}"
                                    @selected((string) $selectedBatchId === (string) $pb->id)>
                                {{ $pb->program?->title ?? $pb->program_id }} — {{ $pb->label }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="admin-form-grid-2">
                    <div>
                        <label for="cBatchLabel" style="font-size: 12px; font-weight: 500;">Label Batch (Snapshot)</label>
                        <input id="cBatchLabel" name="batchLabel" type="text"
                               value="{{ old('batchLabel', $pf['batchLabel'] ?? '') }}"
                               placeholder="Otomatis dari batch atau isi manual">
                    </div>
                    <div>
                        <label for="cRegCode" style="font-size: 12px; font-weight: 500;">Kode Pendaftaran</label>
                        <input id="cRegCode" name="registrationCode" type="text" class="mono" style="text-transform: uppercase;"
                               value="{{ old('registrationCode', $pf['registrationCode'] ?? '') }}"
                               placeholder="DMI-REG-...">
                    </div>
                </div>

                <div class="admin-digest-box" id="cDigestPreviewBox" style="display: {{ trim((string) old('holder', $pf['holder'])) !== '' ? 'block' : 'none' }};">
                    <div class="admin-digest-box__label" id="cDigestLabel">
                        Pratinjau Cap SHA-256
                    </div>
                    <div class="admin-digest-box__hash" id="cDigestValue">
                        Isi nama pemegang untuk melihat pratinjau cap SHA-256...
                    </div>
                </div>

                <button type="submit" class="admin-btn-accent" style="width: 100%; height: 44px; margin-top: 4px;">
                    Terbitkan Sertifikat &amp; Simpan
                </button>
            </div>
        </form>

        <div class="admin-panel">
            <div class="admin-panel__head" style="flex-wrap: wrap; gap: 12px;">
                <h2>Registri Sertifikat ({{ $certificates->total() }})</h2>

                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-left: auto;">
                    <form method="GET" action="{{ route('admin.certificates') }}" class="u-flex-wrap-center-8">
                        <select name="batch" aria-label="Filter batch sertifikat" data-testid="cert-batch-filter" data-auto-submit style="height: 34px; font-size: 12px; min-width: 190px;">
                            <option value="all" @selected(($batchFilter ?? 'all') === 'all')>Semua Batch</option>
                            @foreach($batchFilterOptions ?? [] as $opt)
                                <option value="{{ $opt['key'] }}" @selected(($batchFilter ?? 'all') === $opt['key'])>{{ $opt['label'] }}</option>
                            @endforeach
                        </select>
                        <input type="search" name="q" value="{{ $q ?? '' }}" placeholder="Cari ID, nama, batch..." style="height: 34px; font-size: 12px; width: 170px;">
                    </form>

                    <a href="{{ route('admin.certificates.export', $exportBundleParams) }}"
                       data-testid="export-cert-bundle-btn"
                       class="admin-btn-navy"
                       style="height: 34px; padding: 0 12px; font-size: 12px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
                        </svg>
                        <span>Ekspor Bundle Batch ({{ $certificates->total() }})</span>
                    </a>
                </div>
            </div>

            <div class="admin-divider-list">
                @forelse($certificates as $c)
                    @php
                        $certPayload = [
                            'certId' => $c->cert_id,
                            'holder' => $c->holder,
                            'scheme' => $c->scheme,
                            'unitGroup' => $c->unit_group,
                            'issued' => $c->issued?->format('Y-m-d') ?? '',
                            'issuedLabel' => $c->issued_label,
                            'validLabel' => $c->valid_label,
                            'assessor' => $c->assessor,
                            'regBnsp' => $c->reg_bnsp,
                            'tuk' => $c->tuk,
                            'lsp' => $c->lsp,
                            'status' => $c->status,
                            'digest' => app(\App\Services\VerificationSecurityService::class)->certificateDigestHex($c),
                            'validUntil' => $c->validUntilDate()?->format('Y-m-d'),
                            'expired' => $c->isExpired(),
                        ];
                    @endphp
                    <div class="admin-divider-item" style="display: grid; gap: 6px;">
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                            <code class="mono" style="font-weight: 700; color: var(--accent-ink); font-size: 12px;">{{ $c->cert_id }}</code>
                            <span class="mono admin-cert-status {{ $c->status === 'active' ? 'is-active' : 'is-revoked' }}">
                                {{ $c->status === 'active' ? 'Aktif' : 'Dicabut' }}
                            </span>
                        </div>

                        <div class="u-fs-14-600">{{ $c->holder }}</div>

                        <div class="u-fs-12-soft">
                            {{ $c->scheme }}
                            @if($c->unit_group) ({{ $c->unit_group }})@endif
                            &middot; {{ $c->issued_label }} s/d {{ $c->valid_label }}
                        </div>

                        <div style="display: flex; flex-wrap: wrap; gap: 10px; font-size: 11px; color: var(--ink-muted);">
                            <span>Batch: <strong style="color: var(--ink-soft); font-weight: 600;">{{ $c->batch_label ?: '—' }}</strong></span>
                            <span>&middot;</span>
                            <span class="mono">Reg: {{ $c->registration_code ?: '—' }}</span>
                            <span>&middot;</span>
                            <span class="mono">Template: {{ $c->template_version ?: '—' }}</span>
                        </div>

                        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding-top: 6px;">
                            <button type="button"
                                    class="admin-btn-navy"
                                    style="height: 32px; padding: 0 12px; font-size: 11.5px;"
                                    data-cert-download='@json($certPayload)'>
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 18v-6"/><path d="m9 15 3 3 3-3"/>
                                </svg>
                                <span>Unduh PDF</span>
                            </button>

                            <button type="button"
                                    class="admin-pill-btn"
                                    style="height: 32px; padding: 0 12px; font-size: 11.5px;"
                                    data-cert-preview='@json($certPayload)'>
                                Pratinjau Verifikasi (WebP)
                            </button>

                            <form method="POST" action="{{ route('admin.certificates.update', $c->cert_id) }}" style="margin-left: auto;">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="status" value="{{ $c->status === 'active' ? 'revoked' : 'active' }}">
                                <button type="submit"
                                        style="background: transparent; border: 0; padding: 4px 2px; font-size: 11.5px; font-weight: 500; color: var(--ink-muted); cursor: pointer;">
                                    {{ $c->status === 'active' ? 'Cabut Sertifikat' : 'Aktifkan Kembali' }}
                                </button>
                            </form>
                        </div>
                    </div>
                @empty
                    <div class="muted" style="padding: 36px; text-align: center;">
                        Belum ada sertifikat yang tercatat.
                    </div>
                @endforelse
            </div>

            @if($certificates->hasPages())
                <div style="padding: 14px 20px; border-top: 1px solid var(--line);">
                    {{ $certificates->links() }}
                </div>
            @endif
        </div>
    </div>
@endsection

@push('modals')
    <div id="adminCertModal" class="backdrop backdrop--modal" role="dialog" aria-modal="true" aria-labelledby="adminCertModalTitle">
        <div class="modal-card modal-card--wide" style="max-width: 920px;">
            <div class="dialog__head">
                <div>
                    <div class="mono muted" style="font-size: 10px; text-transform: uppercase; letter-spacing: 0.1em;">Pratinjau Sertifikat Digital BNSP</div>
                    <h3 id="adminCertModalTitle" style="margin: 2px 0 0; font-size: 16px;">—</h3>
                </div>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <button type="button" id="adminCertModalDownload" class="admin-btn-accent" style="height: 34px; padding: 0 12px; font-size: 12px;">
                        Unduh PDF
                    </button>
                    <button type="button" id="adminCertModalClose" class="dialog__close" aria-label="Tutup pratinjau sertifikat">
                        <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                        </svg>
                    </button>
                </div>
            </div>
            <div class="dialog__body" style="text-align: center;">
                <img id="adminCertModalImg" alt="Pratinjau Sertifikat BNSP" style="width: 100%; height: auto; border-radius: 10px; border: 1px solid var(--line); display: none;">
                <div id="adminCertModalLoading" class="muted" style="padding: 40px;">Menyiapkan gambar sertifikat WebP...</div>
                <div id="adminCertModalDigest" class="mono muted" style="font-size: 11px; word-break: break-all;"></div>
            </div>
        </div>
    </div>
@endpush

@push('scripts')
    <script src="{{ asset('js/cert-renderer.js') }}?v={{ filemtime(public_path('js/cert-renderer.js')) }}"></script>
<script type="application/json" nonce="@cspNonce" id="cert-program-data">@json($programs->map(fn ($prog) => ['title' => $prog->title, 'code' => $prog->reg_code, 'unit' => $prog->unit_group])->values())</script>
    <script src="{{ asset('js/admin-certificates.js') }}?v={{ filemtime(public_path('js/admin-certificates.js')) }}" defer></script>
@endpush
