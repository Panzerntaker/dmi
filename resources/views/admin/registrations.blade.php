@extends('admin.layout')

@section('title', 'Pendaftaran Peserta')
@section('tab_label', 'Pendaftaran')

@section('admin_content')
    @php
        $filterLabels = [
            '' => 'Semua',
            'pending' => 'Menunggu Konfirmasi',
            'confirmed' => 'Kursi Dikonfirmasi',
            'paid' => 'Lunas / Terjadwal',
            'cancelled' => 'Dibatalkan',
        ];
        $shortStatusLabels = [
            'pending' => 'Menunggu',
            'confirmed' => 'Dikonfirmasi',
            'paid' => 'Lunas',
            'cancelled' => 'Dibatalkan',
        ];
    @endphp

    <div class="admin-toolbar">
        <div class="admin-toolbar__left">
            <form method="GET" action="{{ route('admin.registrations') }}" class="admin-search">
                @if($status !== '')
                    <input type="hidden" name="status" value="{{ $status }}">
                @endif
                <svg class="admin-search__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                </svg>
                <input type="search" name="q" value="{{ $q }}" placeholder="Cari nomor reg, nama, email...">
            </form>

            <div class="admin-filter-pills" role="group" aria-label="Filter status pendaftaran">
                @foreach($filterLabels as $key => $label)
                    <a href="{{ route('admin.registrations', array_filter(['status' => $key ?: null, 'q' => $q ?: null])) }}"
                       class="admin-filter-btn {{ $status === $key ? 'is-active' : '' }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>
        </div>

        <a href="{{ route('admin.registrations.export', array_filter(['status' => $status ?: null, 'q' => $q ?: null])) }}"
           class="admin-pill-btn" style="height: 40px; padding: 0 14px;">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
            </svg>
            <span>Ekspor CSV ({{ $registrations->total() }})</span>
        </a>
    </div>

    <div class="admin-panel">
        <div class="table-wrap" style="border: 0; border-radius: 0; box-shadow: none;">
            <table class="data admin-og-table">
                <thead>
                <tr>
                    <th>Registrasi &amp; Peserta</th>
                    <th>Program &amp; Batch</th>
                    <th>Biaya</th>
                    <th>Status &amp; Catatan Admisi</th>
                    <th style="text-align: right;">Aksi</th>
                </tr>
                </thead>
                <tbody>
                @forelse($registrations as $r)
                    @php
                        $unitGroup = $programUnits[$r->program_id] ?? 'J.620100';
                    @endphp
                    <tr>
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
                            <div class="muted" style="font-size: 11px;">{{ $r->affiliation }}</div>
                        </td>
                        <td class="mono" style="font-weight: 600; white-space: nowrap; color: var(--ink);">
                            Rp {{ number_format($r->total_price, 0, ',', '.') }}
                        </td>
                        <td style="min-width: 230px;">
                            <form method="POST" action="{{ route('admin.registrations.update', $r->reg_code) }}" style="display: grid; gap: 7px;">
                                @csrf
                                @method('PATCH')
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <select name="status" aria-label="Status untuk {{ $r->full_name }}" onchange="this.form.submit()" style="height: 36px; font-size: 12px;">
                                        @foreach($statuses as $s)
                                            <option value="{{ $s }}" @selected($r->status === $s)>
                                                {{ $filterLabels[$s] ?? ($shortStatusLabels[$s] ?? $s) }}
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
                        <td style="text-align: right;">
                            @if($r->scheme === 'bnsp')
                                <a href="{{ route('admin.certificates', ['holder' => $r->full_name, 'scheme' => $r->program_title, 'unitGroup' => $unitGroup]) }}"
                                   class="admin-pill-btn" style="height: 32px; padding: 0 10px; font-size: 11px;">
                                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                                        <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="m9 15 2 2 4-4"/>
                                    </svg>
                                    <span>Terbitkan Sertifikat</span>
                                </a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="muted" style="text-align: center; padding: 40px;">
                            Belum ada data pendaftaran yang sesuai filter.
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($registrations->hasPages())
        <div style="margin-top: 16px;">{{ $registrations->links() }}</div>
    @endif
@endsection
