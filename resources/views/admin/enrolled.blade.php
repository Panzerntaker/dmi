@extends('admin.layout')

@section('title', 'Peserta Enrolled')
@section('tab_label', 'Peserta Enrolled')

@section('admin_content')
    @php
        $exportAllParams = array_filter([
            'scope' => 'enrolled',
            'phase' => $phase,
            'programId' => $programId !== 'all' ? $programId : null,
            'q' => $q !== '' ? $q : null,
        ]);
    @endphp

    <div class="admin-section-head">
        <div>
            <h2 class="admin-section-head__title">Peserta Enrolled per Batch &amp; Jadwal</h2>
            <p class="admin-section-head__sub">
                Daftar peserta resmi berstatus <strong>Lunas / Terjadwal</strong> dikelompokkan per batch. Batch yang tanggalnya sudah lewat otomatis masuk ke <strong>Riwayat / Selesai</strong>.
            </p>
        </div>

        <a href="{{ route('admin.registrations.export', $exportAllParams) }}"
           class="admin-pill-btn" style="height: 40px; padding: 0 14px;">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
            </svg>
            <span>Ekspor CSV ({{ $visibleCount }})</span>
        </a>
    </div>

    <form method="GET" action="{{ route('admin.enrolled') }}" class="admin-panel admin-enrolled-filter-card">
        <div class="admin-enrolled-filter-grid">
            <div>
                <label for="enrolledPhaseSelect" class="admin-filter-label">Status / Waktu Batch</label>
                <select id="enrolledPhaseSelect"
                        name="phase"
                        data-testid="enrolled-phase-select"
                        data-auto-submit>
                    <option value="all" @selected($phase === 'all')>Semua Batch ({{ $totalEnrolled }})</option>
                    <option value="active" @selected($phase === 'active')>Aktif &amp; Akan Datang ({{ $activeEnrolledCount }})</option>
                    <option value="ongoing" @selected($phase === 'ongoing')>Sedang Berlangsung ({{ $ongoingCount }})</option>
                    <option value="upcoming" @selected($phase === 'upcoming')>Akan Datang ({{ $upcomingCount }})</option>
                    <option value="past" @selected($phase === 'past')>Riwayat / Selesai ({{ $pastCount }})</option>
                </select>
            </div>

            <div>
                <label for="enrolledProgramSelect" class="admin-filter-label">Program / Skema Diambil</label>
                <select id="enrolledProgramSelect"
                        name="programId"
                        data-testid="enrolled-program-select"
                        data-auto-submit>
                    <option value="all" @selected($programId === 'all')>Semua Program / Skema ({{ $totalEnrolled }})</option>
                    @foreach($programOptions as $opt)
                        <option value="{{ $opt['id'] }}" @selected($programId === $opt['id'])>
                            {{ $opt['code'] }} &mdash; {{ $opt['title'] }} ({{ $opt['count'] }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="enrolledSearchInput" class="admin-filter-label">Cari Peserta / Batch</label>
                <div class="admin-search" style="width: 100%;">
                    <svg class="admin-search__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                    </svg>
                    <input id="enrolledSearchInput"
                           type="search"
                           name="q"
                           value="{{ $q }}"
                           style="width: 100%;"
                           placeholder="Cari nama peserta, no. reg, atau Batch 1/2...">
                </div>
            </div>
        </div>
    </form>

    @if(empty($groups))
        <div class="admin-panel" style="padding: 44px 20px; text-align: center;">
            <div style="font-size: 14px; font-weight: 600; color: var(--ink);">
                Belum ada peserta enrolled yang cocok dengan filter ini
            </div>
            <p class="muted" style="font-size: 12px; max-width: 440px; margin: 6px auto 0;">
                Ubah filter <strong>Status / Waktu Batch</strong> atau <strong>Program / Skema</strong> di atas, atau tandai pendaftar sebagai <strong>Lunas / Terjadwal</strong> di tab Antrean Pendaftaran.
            </p>
        </div>
    @else
        <div style="display: grid; gap: 16px;">
            @foreach($groups as $group)
                @php
                    $split = $group['split'];
                    $phaseLabel = match ($group['phase']) {
                        'ongoing' => 'Sedang Berlangsung',
                        'upcoming' => 'Akan Datang',
                        default => 'Selesai · Arsip',
                    };
                    $phaseClass = match ($group['phase']) {
                        'ongoing' => 'admin-inline-pill--ok',
                        'upcoming' => 'admin-inline-pill--accent',
                        default => 'admin-inline-pill--neutral',
                    };
                    $count = count($group['participants']);
                @endphp
                <section data-testid="enrolled-batch-card-{{ $group['programId'] }}-{{ $group['phase'] }}" class="admin-panel">
                    <div class="admin-batch-card__head">
                        <div style="display: grid; gap: 6px;">
                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">
                                @if($split['batchName'] !== '')
                                    <span class="admin-batch-chip">{{ $split['batchName'] }}</span>
                                @endif
                                <h3 style="font-size: 14px; font-weight: 700; color: var(--ink); margin: 0;">
                                    {{ $group['programTitle'] }}
                                </h3>
                                <span class="admin-inline-pill {{ $phaseClass }}">{{ $phaseLabel }}</span>
                                <span class="mono muted" style="font-size: 10.5px; text-transform: uppercase;">
                                    {{ $group['scheme'] === 'bnsp' ? 'Skema BNSP' : 'Workshop Mandiri' }}
                                </span>
                            </div>
                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; font-size: 12px; color: var(--ink-soft);">
                                <strong style="color: var(--ink);">{{ $split['dateRange'] }}</strong>
                                <span>&middot;</span>
                                <span>{{ $group['batchPlace'] }}</span>
                                <span>&middot;</span>
                                <span class="mono" style="font-size: 11px;">{{ $count }} peserta terkonfirmasi</span>
                            </div>
                        </div>

                        <a href="{{ route('admin.registrations.export', ['scope' => 'enrolled', 'batchKey' => $group['key']]) }}"
                           class="admin-pill-btn" style="height: 32px; padding: 0 12px; font-size: 11.5px;">
                            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
                            </svg>
                            <span>CSV Batch ({{ $count }})</span>
                        </a>
                    </div>

                    <div class="table-wrap" style="border: 0; border-radius: 0; box-shadow: none;">
                        <table class="data admin-og-table">
                            <thead>
                            <tr>
                                <th>No. Registrasi</th>
                                <th>Peserta &amp; Kontak</th>
                                <th>Afiliasi</th>
                                <th>Catatan &amp; Status</th>
                                <th style="text-align: right;">Sertifikasi</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($group['participants'] as $r)
                                @php
                                    $certKey = strtolower(trim((string) $r->full_name)).'__'.strtolower(trim((string) $r->program_title));
                                    $regUpper = strtoupper(trim((string) $r->reg_code));
                                    $certAlreadyIssued = isset($issuedCertRegCodes[$regUpper]) || isset($issuedCertKeys[$certKey]);
                                    $unitGroup = $programUnits[$r->program_id] ?? 'J.620100';
                                @endphp
                                <tr data-testid="enrolled-row-{{ $r->reg_code }}">
                                    <td class="mono" style="font-size: 11px; font-weight: 600; color: var(--accent-ink); white-space: nowrap;">
                                        {{ $r->reg_code }}
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; color: var(--ink);">{{ $r->full_name }}</div>
                                        <div class="muted" style="font-size: 11.5px;">{{ $r->email }} &middot; {{ $r->phone }}</div>
                                    </td>
                                    <td>
                                        <div style="color: var(--ink-soft);">{{ $r->affiliation }}</div>
                                        <div class="mono" style="font-weight: 600; color: var(--ink); margin-top: 2px;">
                                            Rp {{ number_format($r->total_price, 0, ',', '.') }}
                                        </div>
                                    </td>
                                    <td style="min-width: 240px;">
                                        <form method="POST" action="{{ route('admin.registrations.update', $r->reg_code) }}" style="display: flex; gap: 6px; margin-bottom: 6px;">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="status" value="{{ $r->status }}">
                                            <input type="text" name="admin_note" value="{{ $r->admin_note }}" placeholder="Catatan asesmen / kehadiran..." style="height: 32px; font-size: 11.5px;">
                                            <button type="submit" class="admin-pill-btn" style="height: 32px; padding: 0 10px; font-size: 11px;">Simpan</button>
                                        </form>
                                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 11px;">
                                            <span style="color: var(--ok); font-weight: 600;">Lunas / Terjadwal</span>
                                            <form method="POST" action="{{ route('admin.registrations.update', $r->reg_code) }}">
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="status" value="confirmed">
                                                <input type="hidden" name="admin_note" value="{{ $r->admin_note }}">
                                                <button type="submit" class="admin-text-link">Kembalikan ke Antrean</button>
                                            </form>
                                        </div>
                                    </td>
                                    <td style="text-align: right; white-space: nowrap;">
                                        @if($r->scheme === 'bnsp')
                                            <div style="display: inline-flex; flex-direction: column; align-items: flex-end; gap: 4px;">
                                                @if($certAlreadyIssued)
                                                    <span style="display: inline-flex; align-items: center; gap: 4px; font-size: 10.5px; font-weight: 600; color: var(--ok);">
                                                        <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                            <path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>
                                                        </svg>
                                                        Sertifikat Terbit
                                                    </span>
                                                @endif
                                                <a href="{{ route('admin.certificates', ['holder' => $r->full_name, 'scheme' => $r->program_title, 'unitGroup' => $unitGroup, 'regCode' => $r->reg_code, 'batchLabel' => $r->batch_label]) }}"
                                                   data-testid="issue-cert-btn-{{ $r->reg_code }}"
                                                   class="admin-pill-btn" style="height: 32px; padding: 0 10px; font-size: 11px;">
                                                    <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                                                        <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="m9 15 2 2 4-4"/>
                                                    </svg>
                                                    <span>{{ $certAlreadyIssued ? 'Terbitkan Ulang' : 'Terbitkan Sertifikat' }}</span>
                                                </a>
                                            </div>
                                        @else
                                            <span class="muted" style="font-size: 11px;">Workshop Mandiri</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endforeach
        </div>
        @if(isset($groupsPaginator) && $groupsPaginator)
            <div style="display:flex;justify-content:center;padding:16px 0 4px;">
                {{ $groupsPaginator->links() }}
            </div>
        @endif
    @endif
@endsection
