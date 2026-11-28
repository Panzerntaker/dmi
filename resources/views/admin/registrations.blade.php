@extends('admin.layout')

@section('title', 'Pendaftaran Peserta')
@section('tab_label', 'Pendaftaran')

@section('admin_content')
    @php
        $sc = $statusCounts ?? ['all' => 0, 'pending' => 0, 'confirmed' => 0, 'paid' => 0, 'cancelled' => 0];
        $statusLabels = [
            '' => 'Semua',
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
                <input type="search" name="q" value="{{ $q }}" placeholder="Cari kode, nama, email, program...">
                <button type="submit" class="admin-btn-navy">Cari</button>
            </form>

            <div class="admin-filter-pills" role="group" aria-label="Filter status pendaftaran">
                @foreach($statusLabels as $key => $label)
                    @php
                        $countVal = $key === '' ? $sc['all'] : ($sc[$key] ?? 0);
                        $isActive = $status === $key;
                    @endphp
                    <a href="{{ route('admin.registrations', array_filter(['status' => $key ?: null, 'q' => $q ?: null])) }}"
                       class="admin-filter-pill {{ $isActive ? 'is-active' : '' }}">
                        <span>{{ $label }}</span>
                        <span class="mono" style="font-size: 10px; opacity: .78;">({{ $countVal }})</span>
                    </a>
                @endforeach
            </div>
        </div>

        <a href="{{ route('admin.registrations.export', array_filter(['status' => $status ?: null, 'q' => $q ?: null])) }}"
           class="admin-pill-btn">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
            </svg>
            <span>Ekspor CSV ({{ $registrations->total() }})</span>
        </a>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
            <tr>
                <th>Registrasi &amp; Peserta</th>
                <th>Program &amp; Batch</th>
                <th>Biaya</th>
                <th>Status &amp; Catatan Admisi</th>
                <th>Aksi</th>
            </tr>
            </thead>
            <tbody>
            @forelse($registrations as $r)
                @php
                    $unitGroup = $programUnits[$r->program_id] ?? 'J.62DMI00';
                @endphp
                <tr>
                    <td>
                        <code class="mono" style="font-size: 11.5px; font-weight: 700; color: var(--accent-ink);">
                            {{ $r->reg_code }}
                        </code>
                        <div style="font-weight: 700; margin-top: 3px;">{{ $r->full_name }}</div>
                        <span class="sub">{{ $r->email }} &middot; {{ $r->phone }}</span>
                        <span class="sub" style="margin-top: 4px;">
                            <span class="badge">{{ $r->affiliation }}</span>
                            &middot; {{ $r->created_at?->format('d M Y H:i') }}
                        </span>
                    </td>
                    <td>
                        <strong>{{ $r->program_title }}</strong>
                        <span class="sub">
                            <span class="mono" style="text-transform: uppercase; font-weight: 600;">{{ $r->scheme }}</span>
                            &middot; {{ $r->batch_label }} &middot; {{ $r->batch_place }}
                        </span>
                    </td>
                    <td class="mono" style="white-space: nowrap; font-weight: 700;">
                        Rp {{ number_format($r->total_price, 0, ',', '.') }}
                    </td>
                    <td>
                        <div style="margin-bottom: 6px;">
                            <span class="badge badge--{{ $r->status }}">{{ $statusLabels[$r->status] ?? $r->status }}</span>
                        </div>
                        <form method="POST" action="{{ route('admin.registrations.update', $r->reg_code) }}" class="inline-form">
                            @csrf
                            @method('PATCH')
                            <select name="status" aria-label="Ubah status {{ $r->reg_code }}">
                                @foreach($statuses as $s)
                                    <option value="{{ $s }}" @selected($r->status === $s)>{{ $statusLabels[$s] ?? $s }}</option>
                                @endforeach
                            </select>
                            <input name="admin_note" value="{{ $r->admin_note }}" placeholder="Catatan admisi...">
                            <button type="submit" class="admin-btn-navy">Simpan</button>
                        </form>
                    </td>
                    <td>
                        @if($r->scheme === 'bnsp')
                            <a href="{{ route('admin.certificates', ['holder' => $r->full_name, 'scheme' => $r->program_title, 'unitGroup' => $unitGroup]) }}"
                               class="admin-pill-btn" title="Siapkan formulir sertifikat BNSP atas nama {{ $r->full_name }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>
                                </svg>
                                <span>Terbitkan Sertifikat</span>
                            </a>
                        @else
                            <span class="muted" style="font-size: 11.5px;">Non-BNSP</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="muted" style="text-align: center; padding: 36px;">
                        Tidak ada pendaftaran yang cocok dengan filter ini.
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top: 16px;">{{ $registrations->links() }}</div>
@endsection
