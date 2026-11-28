@extends('admin.layout')

@section('title', 'Ringkasan Panel Admin')
@section('tab_label', 'Ringkasan')

@section('admin_content')
    @php
        $statusLabels = [
            'pending' => 'Menunggu',
            'confirmed' => 'Dikonfirmasi',
            'paid' => 'Lunas',
            'cancelled' => 'Dibatalkan',
        ];
    @endphp

    <div class="admin-kpi-grid">
        <div class="admin-kpi-card">
            <div class="admin-kpi-card__label">Total Pendaftaran</div>
            <div class="admin-kpi-card__val">{{ $counts['registrations'] }}</div>
            <div class="admin-kpi-card__sub">Semua skema &amp; batch</div>
        </div>

        <div class="admin-kpi-card {{ $counts['pending'] > 0 ? 'admin-kpi-card--warn' : '' }}">
            <div class="admin-kpi-card__label">Menunggu Verifikasi</div>
            <div class="admin-kpi-card__val">{{ $counts['pending'] }}</div>
            <div class="admin-kpi-card__sub">Perlu konfirmasi admisi</div>
        </div>

        <div class="admin-kpi-card">
            <div class="admin-kpi-card__label">Sertifikat BNSP Aktif</div>
            <div class="admin-kpi-card__val">{{ $counts['certificates'] }}</div>
            <div class="admin-kpi-card__sub">Terverifikasi SHA-256</div>
        </div>

        <div class="admin-kpi-card">
            <div class="admin-kpi-card__label">Pesan Masuk Baru</div>
            <div class="admin-kpi-card__val">{{ $counts['inquiries'] }}</div>
            <div class="admin-kpi-card__sub">Formulir kontak publik</div>
        </div>
    </div>

    <div class="admin-overview-grid">
        <div class="admin-panel">
            <div class="admin-panel__head">
                <h2>Pendaftaran Terbaru</h2>
                <a href="{{ route('admin.registrations') }}" class="admin-panel__link">Kelola semua</a>
            </div>
            <div class="table-wrap" style="border: 0; border-radius: 0; box-shadow: none;">
                <table class="data admin-og-table">
                    <thead>
                    <tr>
                        <th>No. Registrasi</th>
                        <th>Peserta</th>
                        <th>Program</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($latestRegistrations->take(5) as $r)
                        <tr>
                            <td class="mono" style="font-size: 11px; font-weight: 600; color: var(--accent-ink);">
                                {{ $r->reg_code }}
                            </td>
                            <td>
                                <div style="font-weight: 500; color: var(--ink);">{{ $r->full_name }}</div>
                                <div class="muted" style="font-size: 11px;">{{ $r->affiliation }}</div>
                            </td>
                            <td style="color: var(--ink-soft);">
                                {{ $r->program_title }}
                            </td>
                            <td style="font-weight: 600; color: var(--ink);">
                                {{ $statusLabels[$r->status] ?? $r->status }}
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

        <div class="admin-panel" style="padding: 20px;">
            <h2 style="font-size: 14px; font-weight: 600; color: var(--ink); margin-bottom: 14px;">Aksi Cepat Admisi</h2>

            <div class="admin-quick-list">
                <a href="{{ route('admin.certificates') }}" class="admin-btn-accent" style="width: 100%; height: 40px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>
                    </svg>
                    <span>Terbitkan Sertifikat BNSP Baru</span>
                </a>
                <a href="{{ route('admin.programs', ['new' => 1]) }}" class="admin-pill-btn" style="width: 100%; height: 40px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14"/><path d="M12 5v14"/>
                    </svg>
                    <span>Tambah Program / Skema</span>
                </a>
                <a href="{{ route('admin.registrations.export') }}" class="admin-pill-btn" style="width: 100%; height: 40px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>
                    </svg>
                    <span>Ekspor CSV Pendaftaran</span>
                </a>
            </div>

            <div class="admin-db-footnote">
                <div class="admin-db-footnote__title">
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                        <ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>
                    </svg>
                    <span>Siap Deploy 1GB VPS &amp; MySQL</span>
                </div>
                <p>
                    Skema tabel MySQL 8 / MariaDB siap pakai tersedia di proyek (<code>database/mysql-schema.sql</code>) dengan frontend ringan dan total pemasukan lunas <strong>Rp {{ number_format($revenue, 0, ',', '.') }}</strong>.
                </p>
            </div>
        </div>
    </div>
@endsection
