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

    <form method="POST"
          action="{{ route('admin.partners.store') }}"
          enctype="multipart/form-data"
          data-partner-upload-form
          class="admin-panel"
          style="padding: 20px; margin-bottom: 18px;">
        @csrf
        <input type="hidden" name="logoUrl" value="{{ old('logoUrl') }}" data-partner-logo-url>

        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 14px;">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink);" aria-hidden="true">
                <path d="M5 12h14"/><path d="M12 5v14"/>
            </svg>
            <h3 style="font-size: 14px; font-weight: 700; color: var(--ink); margin: 0;">Tambah Mitra Institusi Baru</h3>
        </div>

        <div class="admin-partner-form-grid">
            <div>
                <label for="partnerName" style="font-size: 12px; font-weight: 500;">Nama Institusi <span class="req">*</span></label>
                <input id="partnerName"
                       name="name"
                       type="text"
                       required
                       minlength="3"
                       maxlength="140"
                       data-testid="partner-name-input"
                       value="{{ old('name') }}"
                       placeholder="Contoh: SMK Telkom Bekasi">
            </div>

            <div>
                <label for="partnerShort" style="font-size: 12px; font-weight: 500;">Kode Monogram (opsional)</label>
                <input id="partnerShort"
                       name="shortCode"
                       type="text"
                       maxlength="10"
                       class="mono"
                       data-testid="partner-short-input"
                       style="text-transform: uppercase;"
                       value="{{ old('shortCode') }}"
                       placeholder="Auto jika kosong (cth: SMKTEL)">
            </div>

            <div>
                <label for="partnerKind" style="font-size: 12px; font-weight: 500;">Jenis Kolaborasi</label>
                <select id="partnerKind" name="kind" data-testid="partner-kind-input">
                    @foreach($kinds as $kind)
                        <option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ $kind }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="partnerLogoFile" style="font-size: 12px; font-weight: 500;">Upload Logo (opsional)</label>
                <input id="partnerLogoFile"
                       name="logoFile"
                       type="file"
                       accept="image/png,image/jpeg,image/webp,image/svg+xml"
                       data-testid="partner-logo-file-input"
                       class="sr-only">

                <div class="admin-partner-upload-preview" data-partner-logo-preview-wrap hidden>
                    <div class="admin-partner-upload-preview__meta">
                        <img src="" alt="Pratinjau logo mitra" data-testid="partner-logo-preview">
                        <span data-partner-logo-filename>Logo terpilih</span>
                    </div>
                    <button type="button"
                            class="admin-icon-btn"
                            data-partner-logo-clear
                            aria-label="Hapus logo terpilih"
                            style="width: 26px; height: 26px;">
                        <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                        </svg>
                    </button>
                </div>

                <label for="partnerLogoFile" class="admin-partner-upload-drop" data-partner-logo-picker>
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--accent-ink); flex: none;" aria-hidden="true">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/>
                    </svg>
                    <span data-partner-logo-picker-text>Pilih gambar logo (PNG/JPG/SVG)</span>
                </label>

                <p class="admin-partner-upload-err" data-partner-logo-error hidden></p>
                <p class="admin-partner-upload-hint" data-partner-logo-hint>
                    Maks 2 MB &middot; kosong = tampil monogram otomatis
                </p>
            </div>
        </div>

        <div style="display: flex; justify-content: flex-end; margin-top: 14px;">
            <button type="submit"
                    data-testid="partner-submit-btn"
                    class="admin-btn-accent"
                    style="height: 40px; padding: 0 18px;">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 12h14"/><path d="M12 5v14"/>
                </svg>
                <span>Tambahkan Mitra</span>
            </button>
        </div>
    </form>

    <div class="admin-partner-grid">
        @forelse($partners as $p)
            <article class="admin-partner-card" data-testid="admin-partner-card-{{ $p->id }}">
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
                            data-testid="delete-partner-{{ $p->id }}"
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

@push('scripts')
    <script src="{{ asset('js/partner-logo.js') }}?v={{ filemtime(public_path('js/partner-logo.js')) }}" defer></script>
@endpush
