@extends('admin.layout')

@section('title', 'Akun Peserta')
@section('tab_label', 'Akun Peserta')

@section('admin_content')
    @php
        $filterItems = [
            'all' => 'Semua (' . $totalCount . ')',
            'active' => 'Aktif (' . $activeCount . ')',
            'disabled' => 'Dinonaktifkan (' . $disabledCount . ')',
        ];
    @endphp

    <div class="admin-section-head">
        <div>
            <h2 class="admin-section-head__title">Manajemen Akun Peserta &amp; Pembatasan Akses</h2>
            <p class="admin-section-head__sub">
                Nonaktifkan akun pelanggar (sesi web &amp; token API dicabut seketika) atau lakukan penghapusan/anonimisasi akun sesuai ketentuan UU PDP &amp; arsip BNSP/LSP.
            </p>
        </div>
    </div>

    <div class="admin-toolbar">
        <div class="admin-toolbar__left">
            <form method="GET" action="{{ route('admin.users') }}" class="admin-search">
                <input type="hidden" name="status" value="{{ $status }}">
                <svg class="admin-search__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                </svg>
                <input type="search" name="q" value="{{ $q }}" placeholder="Cari nama, email, atau UID...">
            </form>

            <div class="admin-filter-pills" role="group" aria-label="Filter status akun">
                @foreach($filterItems as $key => $label)
                    <a href="{{ route('admin.users', array_filter(['status' => $key, 'q' => $q ?: null])) }}"
                       data-testid="users-filter-{{ $key }}"
                       class="admin-filter-btn {{ $status === $key ? 'is-active' : '' }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>
        </div>
    </div>

    <div class="admin-panel">
        <div class="table-wrap" style="border: 0; border-radius: 0; box-shadow: none;">
            <table class="data admin-og-table">
                <thead>
                    <tr>
                        <th>Akun Peserta</th>
                        <th>Peran &amp; Verifikasi</th>
                        <th>Riwayat TUK</th>
                        <th>Status Akun</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $u)
                        @php
                            $isProtected = $u->uid === 'super-admin-bootstrap'
                                || $u->isAdmin()
                                || isset($adminUids[$u->uid])
                                || $u->uid === auth()->user()?->uid;
                            $isDisabled = $u->isDisabled();
                            $paidCount = (int) ($u->paid_registrations_count ?? 0);
                            $holdCount = (int) ($u->holding_registrations_count ?? 0);
                            $totalRegs = (int) ($u->registrations_count ?? 0);
                        @endphp
                        <tr>
                            <td>
                                <div style="font-weight: 600; color: var(--ink);">{{ $u->display_name ?: 'Peserta' }}</div>
                                <div style="font-size: 12.5px; color: var(--ink-soft);">{{ $u->email }}</div>
                                <div class="mono" style="font-size: 10.5px; color: var(--ink-muted); margin-top: 2px;">{{ $u->uid }}</div>
                            </td>
                            <td>
                                <div>
                                    <span class="badge {{ $u->isAdmin() || isset($adminUids[$u->uid]) ? 'badge--confirmed' : '' }}">
                                        {{ $u->isAdmin() || isset($adminUids[$u->uid]) ? 'Admin' : 'Peserta' }}
                                    </span>
                                </div>
                                <div style="font-size: 11.5px; color: var(--ink-muted); margin-top: 4px;">
                                    {{ $u->email_verified_at !== null ? 'Email terverifikasi' : 'Belum terverifikasi' }}
                                </div>
                            </td>
                            <td>
                                <div style="font-size: 12.5px;">Total: <strong>{{ $totalRegs }}</strong></div>
                                @if($paidCount > 0)
                                    <div style="font-size: 11.5px; color: var(--ok);">Enrolled/Lunas: {{ $paidCount }}</div>
                                @endif
                                @if($holdCount > 0)
                                    <div style="font-size: 11.5px; color: var(--warn);">Hold aktif: {{ $holdCount }}</div>
                                @endif
                            </td>
                            <td>
                                @if($isDisabled)
                                    <span class="badge badge--off">Dinonaktifkan</span>
                                    @if($u->disabled_reason !== '')
                                        <div style="font-size: 11.5px; color: var(--ink-soft); margin-top: 4px; max-width: 24ch;">
                                            {{ $u->disabled_reason }}
                                        </div>
                                    @endif
                                @else
                                    <span class="badge badge--active">Aktif</span>
                                @endif
                            </td>
                            <td>
                                @if($isProtected)
                                    <span class="muted" style="font-size: 11.5px;">Dilindungi (Admin/Aktif)</span>
                                @else
                                    <div style="display: grid; gap: 6px; min-width: 210px;">
                                        @if(!$isDisabled)
                                            <form method="POST" action="{{ route('admin.users.disable', $u->uid) }}"
                                                  style="display: grid; gap: 6px;"
                                                  data-confirm="Nonaktifkan akun {{ $u->email }}? Semua sesi &amp; token API akan dicabut seketika.">
                                                @csrf
                                                @method('PATCH')
                                                <label for="disable-current-password-{{ $u->uid }}" style="font-size: 11px; color: var(--ink-soft);">Kata sandi admin (wajib)</label>
                                                <input id="disable-current-password-{{ $u->uid }}" type="password" name="current_password"
                                                       autocomplete="current-password" required maxlength="200"
                                                       aria-label="Kata sandi admin untuk menonaktifkan {{ $u->email }}"
                                                       placeholder="Kata sandi Anda"
                                                       style="height: 30px; font-size: 12px;">
                                                <div style="display: flex; gap: 6px; align-items: center;">
                                                    <input type="text" name="reason" maxlength="255" placeholder="Alasan (opsional)"
                                                           style="height: 30px; font-size: 12px; min-width: 110px; flex: 1;">
                                                    <button type="submit" class="admin-pill-btn" style="height: 30px; font-size: 11.5px; color: var(--warn);">
                                                        Nonaktifkan
                                                    </button>
                                                </div>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('admin.users.enable', $u->uid) }}"
                                                  data-confirm="Aktifkan kembali akun {{ $u->email }}?">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="admin-pill-btn" style="height: 30px; font-size: 11.5px; color: var(--ok);">
                                                    Aktifkan Kembali
                                                </button>
                                            </form>
                                        @endif

                                        @if($paidCount === 0)
                                            <form method="POST" action="{{ route('admin.users.destroy', $u->uid) }}"
                                                  style="display: grid; gap: 6px;"
                                                  data-confirm="Hapus permanen akun {{ $u->email }}? Hold unpaid dilepas &amp; riwayat lama dianonimkan.">
                                                @csrf
                                                @method('DELETE')
                                                <label for="delete-current-password-{{ $u->uid }}" style="font-size: 11px; color: var(--ink-soft);">Kata sandi admin (wajib)</label>
                                                <input id="delete-current-password-{{ $u->uid }}" type="password" name="current_password"
                                                       autocomplete="current-password" required maxlength="200"
                                                       aria-label="Kata sandi admin untuk menghapus {{ $u->email }}"
                                                       placeholder="Kata sandi Anda"
                                                       style="height: 30px; font-size: 12px;">
                                                <button type="submit" class="admin-pill-btn" style="height: 30px; font-size: 11.5px; color: var(--danger);">
                                                    Hapus / Anonimkan
                                                </button>
                                            </form>
                                        @else
                                            <span class="muted" style="font-size: 11px;">Ada pendaftaran Lunas (arsip BNSP)</span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="muted" style="text-align: center; padding: 28px;">
                                Tidak ada akun peserta yang cocok dengan filter ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($users->hasPages())
            <div style="padding: 14px 16px;">{{ $users->links() }}</div>
        @endif
    </div>
@endsection
