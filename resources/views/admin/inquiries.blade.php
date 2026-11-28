@extends('admin.layout')

@section('title', 'Pesan Admisi & Akses Admin')
@section('tab_label', 'Pesan & Akses')

@section('admin_content')
    @php
        $ic = $inquiryCounts ?? ['all' => 0, 'new' => 0, 'in_progress' => 0, 'resolved' => 0];
        $statusLabels = [
            '' => 'Semua',
            'new' => 'Baru',
            'in_progress' => 'Diproses',
            'resolved' => 'Selesai',
        ];
    @endphp

    <div class="admin-inbox-grid">
        <div class="admin-panel">
            <div class="admin-panel__head">
                <h2>Kotak Masuk Pesan Admisi ({{ $inquiries->total() }})</h2>

                <div class="admin-filter-pills" role="group" aria-label="Filter status pesan">
                    @foreach($statusLabels as $key => $label)
                        @php
                            $countVal = $key === '' ? $ic['all'] : ($ic[$key] ?? 0);
                            $isActive = $status === $key;
                        @endphp
                        <a href="{{ route('admin.inquiries', array_filter(['status' => $key ?: null])) }}"
                           class="admin-filter-pill {{ $isActive ? 'is-active' : '' }}">
                            <span>{{ $label }}</span>
                            <span class="mono" style="font-size: 10px; opacity: .78;">({{ $countVal }})</span>
                        </a>
                    @endforeach
                </div>
            </div>

            <div class="admin-divider-list">
                @forelse($inquiries as $inq)
                    <div class="admin-divider-item">
                        <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px;">
                            <div>
                                <strong style="font-size: 14px; color: var(--ink);">{{ $inq->full_name }}</strong>
                                <span class="muted" style="margin-left: 8px; font-size: 12px;">{{ $inq->email }}</span>
                            </div>

                            <form method="POST" action="{{ route('admin.inquiries.update', $inq->id) }}" class="inline-form" style="gap: 6px;">
                                @csrf
                                @method('PATCH')
                                <span class="badge badge--{{ $inq->status }}">{{ $statusLabels[$inq->status] ?? $inq->status }}</span>
                                <select name="status" aria-label="Status pesan dari {{ $inq->full_name }}" onchange="this.form.submit()">
                                    @foreach($statuses as $s)
                                        <option value="{{ $s }}" @selected($inq->status === $s)>{{ $statusLabels[$s] ?? $s }}</option>
                                    @endforeach
                                </select>
                                <noscript><button type="submit" class="admin-btn-navy">Simpan</button></noscript>
                            </form>
                        </div>

                        <div class="mono" style="font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.08em; color: var(--accent-ink); font-weight: 700; margin-bottom: 6px;">
                            Topik: {{ $inq->topic ?: 'Umum' }} &middot; {{ $inq->created_at?->format('d M Y H:i') }}
                        </div>

                        <p style="font-size: 13px; line-height: 1.65; color: var(--ink); white-space: pre-line; margin: 0;">{{ $inq->message }}</p>
                    </div>
                @empty
                    <div class="muted" style="padding: 36px; text-align: center;">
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

        <div class="admin-panel">
            <div class="admin-panel__head">
                <h2 style="display: inline-flex; align-items: center; gap: 8px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/><path d="m9 12 2 2 4-4"/>
                    </svg>
                    <span>Daftar Akses Administrator</span>
                </h2>
            </div>

            <div class="admin-panel__body">
                <p class="muted" style="font-size: 12px; line-height: 1.55; margin-bottom: 14px;">
                    Hanya akun terverifikasi yang terdaftar di sini yang berhak mengubah katalog, pendaftaran, dan menerbitkan sertifikat BNSP.
                </p>

                <div style="display: grid; gap: 8px; margin-bottom: 18px;">
                    @forelse($admins as $a)
                        @php
                            $isProtected = $a->uid === 'super-admin-bootstrap' || $a->uid === auth()->user()?->uid;
                        @endphp
                        <div class="admin-allowlist-row">
                            <div style="min-width: 0;">
                                <div style="font-weight: 700; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                    {{ $a->email }}
                                </div>
                                <div class="muted" style="font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                    {{ $a->label ?: 'Administrator TUK' }} &middot; <span class="mono">{{ $a->uid }}</span>
                                </div>
                            </div>

                            @if(!$isProtected)
                                <form method="POST" action="{{ route('admin.admins.destroy', $a->uid) }}"
                                      onsubmit="return confirm('Cabut akses admin {{ addslashes($a->email) }}?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="admin-icon-btn" style="width: 30px; height: 30px; color: var(--danger);" aria-label="Cabut admin {{ $a->email }}" title="Cabut akses admin">
                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                                            <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                                        </svg>
                                    </button>
                                </form>
                            @else
                                <span class="mono" style="font-size: 10px; font-weight: 700; color: var(--accent-ink);">UTAMA</span>
                            @endif
                        </div>
                    @empty
                        <div class="muted" style="font-size: 12px;">Belum ada entri allowlist administrator.</div>
                    @endforelse
                </div>

                <form method="POST" action="{{ route('admin.admins.store') }}" style="padding-top: 14px; border-top: 1px solid var(--line); display: grid; gap: 10px;">
                    @csrf
                    <div style="font-size: 13px; font-weight: 700; color: var(--ink);">Tambah Admin Baru</div>

                    <div>
                        <label for="newAdminEmail" style="font-size: 11.5px;">Email akun terdaftar <span class="req">*</span></label>
                        <input id="newAdminEmail" name="email" type="email" required value="{{ old('email') }}" placeholder="staf@dharmasagi.local">
                    </div>
                    <div>
                        <label for="newAdminLabel" style="font-size: 11.5px;">Jabatan <span class="req">*</span></label>
                        <input id="newAdminLabel" name="label" type="text" required value="{{ old('label') }}" placeholder="contoh: Staf Admisi TUK">
                    </div>
                    <div>
                        <label for="newAdminUid" style="font-size: 11.5px;">UID Pengguna (opsional jika akun sudah daftar)</label>
                        <input id="newAdminUid" name="uid" type="text" class="mono" value="{{ old('uid') }}" placeholder="Otomatis dari email terdaftar">
                    </div>

                    <button type="submit" class="admin-btn-navy" style="width: 100%; height: 38px;">
                        Tambahkan Admin
                    </button>
                </form>
            </div>
        </div>
    </div>
@endsection
