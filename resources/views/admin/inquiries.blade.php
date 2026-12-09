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
                Hanya akun terverifikasi yang terdaftar di sini yang berhak mengubah katalog, pendaftaran, dan menerbitkan sertifikat BNSP.
            </p>

            <div style="display: grid; gap: 8px;">
                @foreach($admins as $a)
                    @php
                        $isProtected = $a->uid === 'super-admin-bootstrap' || $a->uid === auth()->user()?->uid;
                    @endphp
                    <div class="admin-allowlist-row">
                        <div style="min-width: 0;">
                            <div style="font-weight: 600; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                {{ $a->email }}
                            </div>
                            <div class="muted" style="font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                {{ $a->label ?: 'Administrator TUK' }} &middot; <span class="mono">{{ $a->uid }}</span>
                            </div>
                        </div>

                        @if(!$isProtected)
                            <form method="POST" action="{{ route('admin.admins.destroy', $a->uid) }}"
                                  data-confirm="Cabut akses admin {{ addslashes($a->email) }}?">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        style="background: transparent; border: 0; padding: 4px; color: var(--ink-muted); cursor: pointer;"
                                        aria-label="Cabut admin {{ $a->email }}"
                                        title="Cabut akses admin">
                                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                                        <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                                    </svg>
                                </button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>

            <form method="POST" action="{{ route('admin.admins.store') }}" style="padding-top: 12px; border-top: 1px solid var(--line); display: grid; gap: 10px;">
                @csrf
                <div style="font-size: 12px; font-weight: 600; color: var(--ink);">Tambah Admin Baru</div>

                <input id="newAdminEmail" name="email" type="email" required value="{{ old('email') }}"
                       placeholder="Email akun terdaftar" style="height: 36px;">
                <input id="newAdminLabel" name="label" type="text" required value="{{ old('label') }}"
                       placeholder="Jabatan (contoh: Staf Admisi TUK)" style="height: 36px;">
                <input id="newAdminUid" name="uid" type="text" class="mono" value="{{ old('uid') }}"
                       placeholder="ID pengguna (opsional)" style="height: 36px;">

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
                  style="padding-top: 12px; border-top: 1px solid var(--line); display: grid; gap: 10px;">
                @csrf
                <div style="font-size: 12px; font-weight: 600; color: var(--ink);">Setel Kata Sandi Sementara</div>
                <p style="font-size: 11.5px; color: var(--ink-soft); margin: 0; line-height: 1.5;">
                    Untuk akun yang tidak bisa memakai reset lewat email. Kata sandi tidak dicatat di log audit.
                </p>
                <input name="email" type="email" required value="{{ old('email') }}"
                       placeholder="Email akun" style="height: 36px;">
                <input name="password" type="password" required minlength="10" autocomplete="new-password"
                       placeholder="Kata sandi sementara (min. 10)" style="height: 36px;">
                <input name="password_confirmation" type="password" required minlength="10" autocomplete="new-password"
                       placeholder="Ulangi kata sandi" style="height: 36px;">
                <button type="submit" class="admin-btn-navy" style="width: 100%; height: 36px;">
                    Setel Kata Sandi
                </button>
            </form>
        </div>
    </div>
@endsection
