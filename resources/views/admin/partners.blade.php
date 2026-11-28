@extends('admin.layout')

@section('title', 'Kelola Mitra Institusi')
@section('tab_label', 'Mitra Institusi')

@section('admin_content')
    <div style="margin-bottom: 16px;">
        <h2 style="font-size: 16px; font-weight: 700; color: var(--ink); margin: 0;">
            Kelola Mitra Institusi ({{ $partners->count() }})
        </h2>
        <p class="muted" style="font-size: 12px; margin-top: 2px;">
            Tambahkan sekolah, kampus, atau lembaga mitra baru &mdash; perubahan langsung tersinkronisasi ke halaman publik.
        </p>
    </div>

    <form method="POST" action="{{ route('admin.partners.store') }}" class="admin-panel" style="padding: 20px; margin-bottom: 18px;">
        @csrf

        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 14px;">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                <path d="M5 12h14"/><path d="M12 5v14"/>
            </svg>
            <h3 style="font-size: 14px; font-weight: 700; color: var(--ink); margin: 0;">Tambah Mitra Institusi Baru</h3>
        </div>

        <div class="admin-partner-form-grid">
            <div>
                <label for="partnerName" style="font-size: 12px; font-weight: 500;">Nama Institusi <span class="req">*</span></label>
                <input id="partnerName" name="name" type="text" required minlength="2" maxlength="140"
                       value="{{ old('name') }}" placeholder="Contoh: SMK Telkom Bekasi">
            </div>

            <div>
                <label for="partnerCode" style="font-size: 12px; font-weight: 500;">Kode Monogram (opsional)</label>
                <input id="partnerCode" name="shortCode" type="text" maxlength="24" class="mono"
                       style="text-transform: uppercase;"
                       value="{{ old('shortCode') }}" placeholder="Auto jika kosong (cth: SMKTEL)">
            </div>

            <div>
                <label for="partnerKind" style="font-size: 12px; font-weight: 500;">Jenis Kolaborasi</label>
                <select id="partnerKind" name="kind">
                    @foreach($kinds as $kind)
                        <option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ $kind }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="partnerLogo" style="font-size: 12px; font-weight: 500;">URL Logo (opsional)</label>
                <input id="partnerLogo" name="logoUrl" type="text" maxlength="500"
                       value="{{ old('logoUrl') }}" placeholder="https://... (kosong = tampil monogram)">
            </div>
        </div>

        <div style="display: flex; justify-content: flex-end; margin-top: 14px;">
            <button type="submit" class="admin-btn-accent" style="height: 40px; padding: 0 18px;">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 12h14"/><path d="M12 5v14"/>
                </svg>
                <span>Tambahkan Mitra</span>
            </button>
        </div>
    </form>

    <div class="admin-partner-grid">
        @forelse($partners as $p)
            <article class="admin-partner-card">
                <div class="admin-partner-card__logo" data-monogram="{{ $p->short_code }}">
                    @if($p->logo_url)
                        <img src="{{ $p->logo_url }}"
                             alt="Logo {{ $p->name }}"
                             loading="lazy"
                             decoding="async"
                             referrerpolicy="no-referrer"
                             onerror="var b=this.parentNode;b.textContent=b.getAttribute('data-monogram');">
                    @else
                        <span>{{ $p->short_code }}</span>
                    @endif
                </div>

                <div class="admin-partner-card__body">
                    <div class="admin-partner-card__meta">
                        #{{ $p->no }} &middot; {{ $p->short_code }}
                    </div>
                    <h3 class="admin-partner-card__name" title="{{ $p->name }}">{{ $p->name }}</h3>
                    <div class="admin-partner-card__kind" title="{{ $p->kind }}">{{ $p->kind }}</div>
                </div>

                <form method="POST" action="{{ route('admin.partners.destroy', $p->id) }}"
                      onsubmit="return confirm('Hapus mitra {{ addslashes($p->name) }}?');">
                    @csrf
                    @method('DELETE')
                    <button type="submit"
                            class="admin-icon-btn"
                            style="width: 32px; height: 32px;"
                            aria-label="Hapus mitra {{ $p->name }}"
                            title="Hapus mitra">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                            <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                        </svg>
                    </button>
                </form>
            </article>
        @empty
            <div class="admin-panel" style="grid-column: 1 / -1; padding: 36px; text-align: center; color: var(--ink-muted);">
                Belum ada mitra institusi yang terdaftar.
            </div>
        @endforelse
    </div>
@endsection
