@extends('admin.layout')

@section('title', 'Pesan Admisi & Akses Admin')
@section('tab_label', 'Pesan & Akses')

@section('admin_content')
    @php
        $statusLabels = [
            'new' => 'Baru',
            'in_progress' => 'Diproses',
            'resolved' => 'Selesai',
        ];

        $currentUser = auth()->user();
        $currentUid = (string) ($currentUser?->uid ?? '');

        // Hak mengelola allowlist hanya milik Super Admin (S-01/S-02).
        $canManageAdmins = \App\Models\Admin::isSuperAdmin(auth()->user());
    @endphp

    <div class="admin-inbox-grid">
        <div class="admin-panel">
            <div class="admin-panel__head">
                <h2>Kotak Masuk Pesan Admisi ({{ $inquiries->total() }})</h2>
            </div>

            <div class="admin-divider-list">
                @forelse($inquiries as $inq)
                    <div class="admin-divider-item" style="display: grid; gap: 10px;">
                        <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px;">
                            <div>
                                <span style="font-weight: 700; font-size: 14px; color: var(--ink);">{{ $inq->full_name }}</span>
                                <span class="muted" style="margin-left: 8px; font-size: 12px;">{{ $inq->email }}</span>
                            </div>

                            <form method="POST" action="{{ route('admin.inquiries.update', $inq->id) }}">
                                @csrf
                                @method('PATCH')
                                <select name="status" aria-label="Status pesan dari {{ $inq->full_name }}"
                                        data-auto-submit
                                        style="width: auto; height: 32px; padding: 0 10px; font-size: 12px; font-weight: 500;">
                                    @foreach($statuses as $s)
                                        <option value="{{ $s }}" @selected($inq->status === $s)>{{ $statusLabels[$s] ?? $s }}</option>
                                    @endforeach
                                </select>
                            </form>
                        </div>

                        <div class="mono" style="font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.06em; color: var(--accent-ink); font-weight: 600;">
                            Topik: {{ $inq->topic ?: 'Umum' }}
                        </div>

                        <p style="font-size: 13px; line-height: 1.6; color: var(--ink); white-space: pre-line; margin: 0;">{{ $inq->message }}</p>
                    </div>
                @empty
                    <div style="padding: 36px; text-align: center; font-size: 12px; color: var(--ink-muted);">
                        Belum ada pesan masuk dari formulir kontak publik.
                    </div>
                @endforelse
            </div>

            @if($inquiries->hasPages())
                <div style="padding: 14px 20px; border-top: 1px solid var(--line);">
                    {{ $inquiries->links() }}
                </div>
            @endif
        </div>

        <div class="admin-panel" style="padding: 20px; display: grid; gap: 16px;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/><path d="m9 12 2 2 4-4"/>
                </svg>
                <h2 style="font-size: 14px; font-weight: 700; color: var(--ink); margin: 0;">Daftar Akses Administrator</h2>
            </div>

            <p style="font-size: 12px; color: var(--ink-soft); line-height: 1.55; margin: 0;">
                Hak administrator hanya berlaku untuk akun yang terdaftar di daftar akses ini.
                Penambahan dan pencabutan admin hanya dapat dilakukan oleh Super Admin.
            </p>

            @unless($canManageAdmins)
                <p role="status" style="font-size: 12px; color: var(--ink-soft); line-height: 1.55; margin: 0; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: var(--paper-sunken);">
                    Daftar akses tetap dapat dilihat. Aksi menambah admin, mencabut admin, dan menyetel kata sandi hanya tersedia untuk Super Admin.
                </p>
            @endunless

            <div style="display: grid; gap: 8px;">
                @foreach($admins as $a)
                    @php
                        $isSuperAdminRow = (bool) ($a->is_super_admin ?? false)
                            || (string) $a->uid === 'super-admin-bootstrap';
                        $isProtected = $isSuperAdminRow || (string) $a->uid === $currentUid;
                    @endphp
                    <div class="admin-allowlist-row">
                        <div class="u-min-w-0">
                            <div style="font-weight: 600; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                {{ $a->email }}
                                @if($isSuperAdminRow)
                                    <span class="badge badge--confirmed" style="margin-left: 6px; font-size: 10px;">Super Admin</span>
                                @endif
                            </div>
                            <div class="muted" style="font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                {{ $a->label ?: 'Administrator TUK' }} &middot; <span class="mono">{{ $a->uid }}</span>
                            </div>
                        </div>

                        @if($canManageAdmins && !$isProtected)
                            <details style="font-size: 11.5px; color: var(--ink-muted);">
                                <summary style="cursor: pointer; list-style-position: inside; user-select: none;">Cabut akses</summary>
                                <form method="POST" action="{{ route('admin.admins.destroy', $a->uid) }}"
                                      data-confirm="Cabut akses admin {{ $a->email }}?"
                                      style="display: grid; gap: 6px; justify-items: end; margin-top: 6px; min-width: 160px;">
                                    @csrf
                                    @method('DELETE')
                                    <label for="revokePassword{{ $loop->index }}" style="font-size: 11px; color: var(--ink-soft); text-align: right;">
                                        Kata sandi Anda saat ini
                                    </label>
                                    <input id="revokePassword{{ $loop->index }}" name="current_password" type="password"
                                           required autocomplete="current-password"
                                           aria-label="Kata sandi Anda saat ini untuk mencabut akses admin {{ $a->email }}"
                                           style="height: 30px; width: 150px; font-size: 12px;">
                                    <button type="submit"
                                            class="admin-pill-btn"
                                            aria-label="Cabut akses admin {{ $a->email }}"
                                            style="height: 30px; font-size: 11.5px; color: var(--danger);">
                                        Cabut
                                    </button>
                                </form>
                            </details>
                        @elseif($isSuperAdminRow || (string) $a->uid === $currentUid)
                            <span class="muted" style="font-size: 11px; white-space: nowrap;">
                                {{ $isSuperAdminRow ? 'Dilindungi' : 'Akun Anda' }}
                            </span>
                        @endif
                    </div>
                @endforeach
            </div>

            @if($canManageAdmins)
                <form method="POST" action="{{ route('admin.admins.store') }}" class="u-form-stack" aria-labelledby="addAdminTitle">
                    @csrf
                    <div class="u-form-title" id="addAdminTitle">Tambah Admin Baru</div>

                    <div style="display: grid; gap: 4px;">
                        <label for="newAdminEmail" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Email akun terdaftar</label>
                        <input id="newAdminEmail" name="email" type="email" required value="{{ old('email') }}"
                               autocomplete="email" placeholder="nama@contoh.com" style="height: 36px;">
                        <p style="font-size: 11px; color: var(--ink-muted); line-height: 1.45; margin: 0;">
                            Promosi dilakukan berdasarkan akun yang sudah terdaftar dengan email ini; ID pengguna diisi otomatis oleh server.
                        </p>
                    </div>

                    <div style="display: grid; gap: 4px;">
                        <label for="newAdminLabel" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Jabatan / label admin</label>
                        <input id="newAdminLabel" name="label" type="text" required value="{{ old('label') }}"
                               placeholder="Contoh: Staf Admisi TUK" style="height: 36px;">
                    </div>

                    <div style="display: grid; gap: 4px;">
                        <label for="newAdminCurrentPassword" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Kata sandi Anda saat ini</label>
                        <input id="newAdminCurrentPassword" name="current_password" type="password" required
                               autocomplete="current-password" aria-describedby="newAdminCurrentPasswordHelp"
                               style="height: 36px;">
                        <p id="newAdminCurrentPasswordHelp" style="font-size: 11px; color: var(--ink-muted); line-height: 1.45; margin: 0;">
                            Konfirmasi aksi sensitif dengan kata sandi akun Anda sendiri.
                        </p>
                    </div>

                    <button type="submit" class="admin-btn-navy" style="width: 100%; height: 36px;">
                        Tambahkan Admin
                    </button>
                </form>

                {{-- Jalur pemulihan saat reset mandiri lewat email tidak tersedia
                     (MAIL_MAILER=log / APP_URL masih IP internal). Admin menyetel
                     kata sandi sementara, menyampaikannya lewat kanal aman, lalu
                     pengguna menggantinya sendiri. Token reset tidak pernah dibuat
                     dan tidak pernah ditampilkan di respons. --}}
                <form method="POST" action="{{ route('admin.admins.password') }}"
                      class="u-form-stack" aria-labelledby="setPasswordTitle">
                    @csrf
                    <div class="u-form-title" id="setPasswordTitle">Setel Kata Sandi Sementara</div>
                    <p style="font-size: 11.5px; color: var(--ink-soft); margin: 0; line-height: 1.5;">
                        Untuk akun yang tidak bisa memakai reset lewat email. Kata sandi tidak dicatat di log audit.
                    </p>

                    <div style="display: grid; gap: 4px;">
                        <label for="tempPasswordEmail" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Email akun</label>
                        <input id="tempPasswordEmail" name="email" type="email" required value="{{ old('email') }}"
                               autocomplete="email" placeholder="nama@contoh.com" style="height: 36px;">
                    </div>

                    <div style="display: grid; gap: 4px;">
                        <label for="tempPasswordCurrent" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Kata sandi Anda saat ini</label>
                        <input id="tempPasswordCurrent" name="current_password" type="password" required
                               autocomplete="current-password" aria-describedby="tempPasswordCurrentHelp"
                               style="height: 36px;">
                        <p id="tempPasswordCurrentHelp" style="font-size: 11px; color: var(--ink-muted); line-height: 1.45; margin: 0;">
                            Konfirmasi aksi sensitif dengan kata sandi akun Anda sendiri.
                        </p>
                    </div>

                    <div style="display: grid; gap: 4px;">
                        <label for="tempPasswordNew" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Kata sandi sementara baru</label>
                        <input id="tempPasswordNew" name="password" type="password" required minlength="10" autocomplete="new-password"
                               placeholder="Minimal 10 karakter, huruf dan angka" style="height: 36px;">
                    </div>

                    <div style="display: grid; gap: 4px;">
                        <label for="tempPasswordConfirm" style="font-size: 11.5px; font-weight: 600; color: var(--ink);">Ulangi kata sandi sementara</label>
                        <input id="tempPasswordConfirm" name="password_confirmation" type="password" required minlength="10" autocomplete="new-password"
                               style="height: 36px;">
                    </div>

                    <button type="submit" class="admin-btn-navy" style="width: 100%; height: 36px;">
                        Setel Kata Sandi
                    </button>
                </form>
            @endif
        </div>
    </div>
@endsection
