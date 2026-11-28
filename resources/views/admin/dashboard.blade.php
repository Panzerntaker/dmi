@extends('admin.layout')

@section('title', 'Ringkasan Panel Admin')
@section('tab_label', 'Ringkasan')

@section('admin_content')
    <div class="admin-kpi-grid">
        <a href="{{ route('admin.registrations') }}" class="admin-kpi-card">
            <div class="admin-kpi-card__top">
                <span class="admin-kpi-card__label">Total Pendaftaran</span>
                <svg class="admin-kpi-card__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                    <path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
            </div>
            <div class="admin-kpi-card__val">{{ $counts['registrations'] }}</div>
            <div class="admin-kpi-card__sub">{{ $counts['programs'] }} program aktif di katalog</div>
        </a>

        <a href="{{ route('admin.registrations', ['status' => 'pending']) }}"
           class="admin-kpi-card {{ $counts['pending'] > 0 ? 'admin-kpi-card--warn' : '' }}">
            <div class="admin-kpi-card__top">
                <span class="admin-kpi-card__label">Menunggu Verifikasi</span>
                <svg class="admin-kpi-card__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
                </svg>
            </div>
            <div class="admin-kpi-card__val">{{ $counts['pending'] }}</div>
            <div class="admin-kpi-card__sub">
                {{ $counts['pending'] > 0 ? 'Perlu peninjauan staf admisi' : 'Semua pendaftaran tertinjau' }}
            </div>
        </a>

        <a href="{{ route('admin.certificates') }}" class="admin-kpi-card">
            <div class="admin-kpi-card__top">
                <span class="admin-kpi-card__label">Sertifikat BNSP Aktif</span>
                <svg class="admin-kpi-card__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>
                </svg>
            </div>
            <div class="admin-kpi-card__val">{{ $counts['certificates'] }}</div>
            <div class="admin-kpi-card__sub">Dari total {{ $counts['certificates_total'] }} sertifikat tercatat</div>
        </a>

        <a href="{{ route('admin.inquiries') }}" class="admin-kpi-card">
            <div class="admin-kpi-card__top">
                <span class="admin-kpi-card__label">Pesan Masuk Baru</span>
                <svg class="admin-kpi-card__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/>
                    <path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>
                </svg>
            </div>
            <div class="admin-kpi-card__val">{{ $counts['inquiries'] }}</div>
            <div class="admin-kpi-card__sub">Pesan konsultasi belum diproses</div>
        </a>
    </div>

    <div class="admin-overview-grid">
        <div class="admin-panel">
            <div class="admin-panel__head">
                <h2>Pendaftaran Terbaru</h2>
                <a href="{{ route('admin.registrations') }}" class="admin-panel__link">
                    Lihat Semua
                    <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
                    </svg>
                </a>
            </div>
            <div class="table-wrap" style="border: 0; border-radius: 0; box-shadow: none;">
                <table class="data">
                    <thead>
                    <tr>
                        <th>Kode</th>
                        <th>Peserta</th>
                        <th>Program &amp; Batch</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($latestRegistrations as $r)
                        <tr>
                            <td class="mono" style="font-size: 11.5px; font-weight: 700; color: var(--accent-ink);">
                                {{ $r->reg_code }}
                            </td>
                            <td>
                                <strong>{{ $r->full_name }}</strong>
                                <span class="sub">{{ $r->email }} &middot; {{ $r->phone }}</span>
                            </td>
                            <td>
                                <strong>{{ $r->program_title }}</strong>
                                <span class="sub">{{ $r->batch_label }}</span>
                            </td>
                            <td>
                                <span class="badge badge--{{ $r->status }}">{{ $r->status }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="muted" style="text-align: center; padding: 28px;">
                                Belum ada pendaftaran masuk.
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="admin-panel">
            <div class="admin-panel__head">
                <h2>Aksi Cepat Admisi</h2>
            </div>
            <div class="admin-panel__body">
                <div class="admin-quick-list">
                    <a href="{{ route('admin.registrations', ['status' => 'pending']) }}"
                       class="admin-quick-item {{ $counts['pending'] > 0 ? 'admin-quick-item--accent' : '' }}">
                        <span>Verifikasi Pendaftaran Menunggu ({{ $counts['pending'] }})</span>
                        <span>&rarr;</span>
                    </a>
                    <a href="{{ route('admin.certificates') }}" class="admin-quick-item">
                        <span>Terbitkan Sertifikat BNSP Baru</span>
                        <span>&rarr;</span>
                    </a>
                    <a href="{{ route('admin.programs') }}" class="admin-quick-item">
                        <span>Kelola Katalog &amp; Batch ({{ $counts['programs'] }})</span>
                        <span>&rarr;</span>
                    </a>
                    <a href="{{ route('admin.inquiries') }}" class="admin-quick-item">
                        <span>Tinjau Kotak Masuk &amp; Admin ({{ $counts['inquiries'] }})</span>
                        <span>&rarr;</span>
                    </a>
                </div>

                <div class="admin-note-box">
                    <strong>Pendapatan Lunas &amp; Status Sinkronisasi</strong>
                    Total biaya terkonfirmasi <code>Lunas</code> saat ini:
                    <strong>Rp {{ number_format($revenue, 0, ',', '.') }}</strong>
                    Setiap perubahan kuota, pendaftaran, dan penerbitan sertifikat BNSP tersinkronisasi langsung dengan database TUK.
                </div>
            </div>
        </div>
    </div>
@endsection
