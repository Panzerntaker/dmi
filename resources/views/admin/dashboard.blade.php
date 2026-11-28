@extends('admin.layout')

@section('title', 'Ringkasan')

@section('content')
<div class="admin-head">
    <div>
        <span class="mono">panel admisi · TUK-2121-067</span>
        <h1>Ringkasan operasional</h1>
    </div>
    <span class="section__count">Dibuat {{ now()->format('d/m/Y H:i') }} WIB</span>
</div>

<div class="admin-cards">
    <div class="admin-card"><b class="tabular">{{ $counts['registrations'] }}</b><span>Total pendaftaran</span></div>
    <div class="admin-card"><b class="tabular">{{ $counts['pending'] }}</b><span>Menunggu konfirmasi</span></div>
    <div class="admin-card"><b class="tabular">{{ $counts['certificates'] }}</b><span>Sertifikat terbit</span></div>
    <div class="admin-card"><b class="tabular">{{ $counts['inquiries'] }}</b><span>Pesan baru</span></div>
    <div class="admin-card"><b class="tabular">{{ $counts['programs'] }}</b><span>Program aktif</span></div>
</div>

<div class="grid-2" style="align-items:start">
    <div>
        <h2 style="font-size:18px;margin-bottom:12px">Pendaftaran terbaru</h2>
        <div class="table-wrap">
            <table class="data">
                <thead><tr><th>Kode</th><th>Nama</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($latestRegistrations as $registration)
                        <tr>
                            <td style="font-family:var(--font-mono);font-size:11px">{{ $registration->reg_code }}</td>
                            <td>
                                {{ $registration->full_name }}
                                <span class="sub">{{ $registration->program_title }}</span>
                            </td>
                            <td><span class="badge badge--{{ $registration->status }}">{{ $registration->status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" style="color:var(--ink-muted)">Belum ada pendaftaran.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <a class="btn btn--ghost btn--sm" href="{{ route('admin.registrations') }}" style="margin-top:12px">Kelola pendaftaran</a>
    </div>

    <div>
        <h2 style="font-size:18px;margin-bottom:12px">Pesan admisi terbaru</h2>
        <div class="table-wrap">
            <table class="data">
                <thead><tr><th>Pengirim</th><th>Topik</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($latestInquiries as $inquiry)
                        <tr>
                            <td>
                                {{ $inquiry->full_name }}
                                <span class="sub">{{ $inquiry->email }}</span>
                            </td>
                            <td>{{ $inquiry->topic ?: '—' }}</td>
                            <td><span class="badge badge--{{ $inquiry->status }}">{{ $inquiry->status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" style="color:var(--ink-muted)">Belum ada pesan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <a class="btn btn--ghost btn--sm" href="{{ route('admin.inquiries') }}" style="margin-top:12px">Buka kotak masuk</a>
    </div>
</div>

<div class="panel panel--accent" style="margin-top:24px">
    <span class="mono">pendapatan terkonfirmasi</span>
    <p style="font-family:var(--font-display);font-size:28px;font-weight:800;margin-top:6px">Rp {{ number_format($revenue, 0, ',', '.') }}</p>
    <p style="font-size:12px;color:var(--ink-muted);margin-top:4px">Akumulasi pendaftaran berstatus <code>paid</code>.</p>
</div>
@endsection
