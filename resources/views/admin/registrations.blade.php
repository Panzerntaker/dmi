@extends('admin.layout')

@section('title', 'Pendaftaran')

@section('content')
<div class="admin-head">
    <div>
        <span class="mono">pendaftaran</span>
        <h1>Daftar pendaftar program</h1>
    </div>
    <div class="toolbar">
        <form class="inline-form" method="GET" action="{{ route('admin.registrations') }}">
            <input type="search" name="q" value="{{ $q }}" placeholder="Kode, nama, email, program" aria-label="Cari pendaftaran">
            <select name="status" aria-label="Filter status">
                <option value="">Semua status</option>
                @foreach ($statuses as $s)
                    <option value="{{ $s }}" @selected($status === $s)>{{ ucfirst(str_replace('_', ' ', $s)) }}</option>
                @endforeach
            </select>
            <button class="btn btn--sm" type="submit">Filter</button>
            @if ($q !== '' || $status !== '')
                <a class="btn btn--ghost btn--sm" href="{{ route('admin.registrations') }}">Reset</a>
            @endif
        </form>
        <a
            class="btn btn--accent btn--sm"
            href="{{ route('admin.registrations.export', array_filter(['q' => $q, 'status' => $status])) }}"
        >
            <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 11 5 5 5-5"/><path d="M5 21h14"/></svg>
            Ekspor CSV
        </a>
    </div>
</div>

<p class="hint" style="margin:-10px 0 16px">
    Ekspor mengikuti filter aktif ({{ $registrations->total() }} baris). Berkas CSV memakai pemisah koma dan BOM UTF-8 agar terbuka rapi di Excel.
</p>

<div class="table-wrap">
    <table class="data">
        <thead>
            <tr>
                <th>Kode</th><th>Pendaftar</th><th>Program &amp; jadwal</th><th>Biaya</th><th>Status &amp; catatan</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($registrations as $registration)
                <tr>
                    <td style="font-family:var(--font-mono);font-size:11px;white-space:nowrap">
                        {{ $registration->reg_code }}
                        <span class="sub">{{ $registration->created_at?->format('d/m/Y H:i') }}</span>
                    </td>
                    <td>
                        {{ $registration->full_name }}
                        <span class="sub">{{ $registration->email }}</span>
                        <span class="sub">{{ $registration->phone }} · {{ $registration->affiliation }}</span>
                    </td>
                    <td>
                        {{ $registration->program_title }}
                        <span class="sub">{{ $registration->batch_label }} · {{ $registration->batch_place }}</span>
                    </td>
                    <td class="tabular" style="white-space:nowrap">Rp {{ number_format($registration->total_price, 0, ',', '.') }}</td>
                    <td style="min-width:280px">
                        <span class="badge badge--{{ $registration->status }}">{{ $registration->status }}</span>
                        <form class="inline-form" method="POST" action="{{ route('admin.registrations.update', ['regCode' => $registration->reg_code]) }}" style="margin-top:8px">
                            @csrf
                            @method('PATCH')
                            <select name="status" aria-label="Status pendaftaran">
                                @foreach ($statuses as $s)
                                    <option value="{{ $s }}" @selected($registration->status === $s)>{{ $s }}</option>
                                @endforeach
                            </select>
                            <input type="text" name="admin_note" value="{{ $registration->admin_note }}" placeholder="Catatan admin" maxlength="500" style="min-width:150px">
                            <button class="btn btn--sm" type="submit">Simpan</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" style="color:var(--ink-muted)">Tidak ada pendaftaran yang cocok dengan filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{ $registrations->links('partials.pagination') }}
@endsection
