@extends('admin.layout')

@section('title', 'Antrean Pendaftaran')
@section('tab_label', 'Antrean Pendaftaran')

@section('admin_content')
    @php
        $statusSelectLabels = [
            'pending' => 'Menunggu Konfirmasi',
            'confirmed' => 'Kursi Dikonfirmasi',
            'paid' => 'Lunas / Terjadwal (Masuk Enrolled)',
            'cancelled' => 'Dibatalkan',
        ];
        $shortStatusLabels = [
            'pending' => 'Menunggu',
            'confirmed' => 'Dikonfirmasi',
            'paid' => 'Lunas',
            'cancelled' => 'Dibatalkan',
        ];
        $filterItems = [
            'active' => 'Antrean Aktif (' . $activeIntakeCount . ')',
            'overdue' => 'Perlu Reschedule (' . $overdueIntakeCount . ')',
            'pending' => 'Menunggu',
            'confirmed' => 'Dikonfirmasi',
            'cancelled' => 'Dibatalkan',
        ];
        $exportParams = array_filter([
            'filter' => $filter,
            'q' => $q !== '' ? $q : null,
        ]);
    @endphp

    <div class="admin-section-head">
        <div>
            <h2 class="admin-section-head__title">Antrean Pendaftaran &amp; Verifikasi Admisi</h2>
            <p class="admin-section-head__sub">
                Menampilkan pendaftar yang belum lunas. Saat status diubah ke <strong>Lunas / Terjadwal</strong>, peserta otomatis masuk ke tab <strong>Peserta Enrolled</strong> sesuai jadwal batch-nya.
            </p>
        </div>

        <a href="{{ route('admin.enrolled') }}" class="admin-pill-btn admin-pill-btn--enrolled">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--ok);" aria-hidden="true">
                <path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/>
                <path d="M3 10h18"/><path d="m9 16 2 2 4-4"/>
            </svg>
            <span>Lihat Peserta Enrolled ({{ $activeEnrolledCount }} Aktif)</span>
        </a>
    </div>

    @if($overdueIntakeCount > 0 && $filter !== 'overdue')
        <div class="admin-overdue-banner" data-testid="overdue-intake-banner" role="alert">
            <div class="admin-overdue-banner__msg">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>
                </svg>
                <span>
                    Ada <strong>{{ $overdueIntakeCount }} pendaftar</strong> belum lunas yang jadwal batch-nya sudah lewat. Pindahkan ke batch berikutnya atau batalkan agar antrean tetap rapi.
                </span>
            </div>
            <a href="{{ route('admin.registrations', array_filter(['filter' => 'overdue', 'q' => $q ?: null])) }}"
               class="admin-overdue-banner__cta">
                Tinjau ({{ $overdueIntakeCount }})
            </a>
        </div>
    @endif

    <div class="admin-toolbar">
        <div class="admin-toolbar__left">
            <form method="GET" action="{{ route('admin.registrations') }}" class="admin-search">
                <input type="hidden" name="filter" value="{{ $filter }}">
                <svg class="admin-search__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                </svg>
                <input type="search" name="q" value="{{ $q }}" placeholder="Cari nomor reg, nama, email...">
            </form>

            <div class="admin-filter-pills" role="group" aria-label="Filter antrean pendaftaran">
                @foreach($filterItems as $key => $label)
                    <a href="{{ route('admin.registrations', array_filter(['filter' => $key, 'q' => $q ?: null])) }}"
                       data-testid="intake-filter-{{ $key }}"
                       class="admin-filter-btn {{ $filter === $key ? 'is-active' : ($key === 'overdue' && $overdueIntakeCount > 0 ? 'is-warn' : '') }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>
        </div>

        <a href="{{ route('admin.registrations.export', $exportParams) }}"
           class="admin-pill-btn" style="height: 40px; padding: 0 14px;">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
            </svg>
            <span>Ekspor CSV ({{ $registrations->count() }})</span>
        </a>
    </div>

    <div class="admin-panel">
        <div class="table-wrap" style="border: 0; border-radius: 0; box-shadow: none;">
            <table class="data admin-og-table">
                <thead>
                <tr>
                    <th>Registrasi &amp; Peserta</th>
                    <th>Program &amp; Jadwal Batch</th>
                    <th>Biaya</th>
                    <th>Status &amp; Catatan Admisi</th>
                    <th style="text-align: right;">Aksi Admisi</th>
                </tr>
                </thead>
                <tbody>
                @forelse($registrations as $r)
                    @php
                        $meta = $rowMeta[$r->reg_code] ?? ['overdue' => false, 'phase' => 'upcoming', 'nextBatch' => null];
                        $overdue = $meta['overdue'];
                        $batchPhase = $meta['phase'];
                        $nextBatch = $meta['nextBatch'];
                    @endphp
                    <tr data-testid="admin-reg-row-{{ $r->reg_code }}" class="{{ $overdue ? 'admin-row-overdue' : '' }}">
                        <td>
                            <div class="mono" style="font-size: 11px; font-weight: 600; color: var(--accent-ink);">
                                {{ $r->reg_code }}
                            </div>
                            <div style="font-weight: 600; color: var(--ink); margin-top: 2px;">{{ $r->full_name }}</div>
                            <div class="muted" style="font-size: 11.5px;">{{ $r->email }} &middot; {{ $r->phone }}</div>
                        </td>
                        <td>
                            <div style="font-weight: 500; color: var(--ink);">{{ $r->program_title }}</div>
                            <div style="font-size: 11.5px; color: var(--ink-soft);">{{ $r->batch_label }} &middot; {{ $r->batch_place }}</div>
                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 4px;">
                                <span class="muted" style="font-size: 11px;">{{ $r->affiliation }}</span>
                                @if($overdue)
                                    <span data-testid="overdue-badge-{{ $r->reg_code }}" class="admin-inline-pill admin-inline-pill--warn">
                                        Batch Lewat &middot; Perlu Reschedule
                                    </span>
                                @elseif($batchPhase === 'ongoing' && $r->status !== 'cancelled')
                                    <span class="admin-inline-pill admin-inline-pill--ok">
                                        Batch Hari Ini
                                    </span>
                                @endif
                            </div>
                        </td>
                        <td class="mono" style="font-weight: 600; white-space: nowrap; color: var(--ink);">
                            Rp {{ number_format($r->total_price, 0, ',', '.') }}
                        </td>
                        <td style="min-width: 230px;">
                            <form method="POST" action="{{ route('admin.registrations.update', $r->reg_code) }}" style="display: grid; gap: 7px;">
                                @csrf
                                @method('PATCH')
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <select name="status"
                                            data-testid="status-select-{{ $r->reg_code }}"
                                            aria-label="Status untuk {{ $r->full_name }}"
                                            data-auto-submit
                                            style="height: 36px; font-size: 12px;">
                                        @foreach($statuses as $s)
                                            <option value="{{ $s }}" @selected($r->status === $s)>
                                                {{ $statusSelectLabels[$s] ?? $s }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <span class="badge badge--{{ $r->status }}" title="Status saat ini">{{ $shortStatusLabels[$r->status] ?? $r->status }}</span>
                                </div>
                                <div style="display: flex; gap: 6px;">
                                    <input type="text" name="admin_note" value="{{ $r->admin_note }}" placeholder="Catatan admisi..." style="height: 32px; font-size: 11.5px;">
                                    <button type="submit" class="admin-pill-btn" style="height: 32px; padding: 0 10px; font-size: 11px;">Simpan</button>
                                </div>
                            </form>
                        </td>
                        <td style="text-align: right; white-space: nowrap;">
                            <div style="display: inline-flex; flex-direction: column; align-items: flex-end; gap: 6px;">
                                @if($overdue && $nextBatch !== null)
                                    <form method="POST" action="{{ route('admin.registrations.reschedule', $r->reg_code) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit"
                                                data-testid="reschedule-btn-{{ $r->reg_code }}"
                                                class="admin-btn-accent"
                                                style="height: 32px; padding: 0 10px; font-size: 11px;">
                                            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M21 7.5V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h3.5"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h5"/><path d="M17.5 17.5 16 16.3V14"/><circle cx="16" cy="16" r="6"/>
                                            </svg>
                                            <span>Pindah ke {{ $nextBatch->label }}</span>
                                        </button>
                                    </form>
                                @elseif(!$overdue && $r->status !== 'cancelled')
                                    <form method="POST" action="{{ route('admin.registrations.update', $r->reg_code) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="status" value="paid">
                                        <input type="hidden" name="admin_note" value="{{ $r->admin_note }}">
                                        <button type="submit"
                                                data-testid="mark-paid-btn-{{ $r->reg_code }}"
                                                class="admin-btn-paid">
                                            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M20 6 9 17l-5-5"/>
                                            </svg>
                                            <span>Tandai Lunas</span>
                                        </button>
                                    </form>
                                @elseif($overdue)
                                    <span class="muted" style="font-size: 11px;">Tambah batch baru di Katalog</span>
                                @endif

                                @if($r->scheme === 'bnsp')
                                    <a href="{{ route('admin.certificates', ['holder' => $r->full_name, 'scheme' => $r->program_title, 'regCode' => $r->reg_code, 'batchLabel' => $r->batch_label]) }}"
                                       class="admin-pill-btn"
                                       style="height: 28px; padding: 0 9px; font-size: 10.5px;">
                                        <span>Terbitkan Sertifikat</span>
                                    </a>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="muted" style="text-align: center; padding: 40px;">
                            Tidak ada antrean pendaftaran pada filter ini.
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if(isset($registrationsPaginator) && $registrationsPaginator)
            <div style="display:flex;justify-content:center;padding:16px 0 4px;">
                {{ $registrationsPaginator->links() }}
            </div>
        @endif
    </div>
@endsection
