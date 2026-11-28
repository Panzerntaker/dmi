@extends('admin.layout')

@section('title', 'Katalog Program & Batch')
@section('tab_label', 'Katalog & Batch')

@section('admin_content')
    <div class="admin-toolbar" style="margin-bottom: 14px;">
        <div>
            <h1 style="font-size: 20px; font-weight: 800; letter-spacing: -0.02em; margin: 0;">
                Katalog Program &amp; Kuota Batch ({{ $programs->count() }})
            </h1>
            <p class="muted" style="font-size: 12.5px; margin-top: 3px;">
                Kelola skema BNSP dan pelatihan mandiri, rincian tarif, serta pantau sisa kursi tiap batch.
            </p>
        </div>
    </div>

    <details class="program-editor" id="new-program-panel" style="margin-bottom: 22px;" @if($errors->any() && old('_form') === 'create') open @endif>
        <summary>
            <span>+ Tambah Program Baru</span>
            <span class="mono muted" style="font-size: 10.5px;">Buka formulir program &rarr;</span>
        </summary>
        <form method="POST" action="{{ route('admin.programs.store') }}" class="program-editor__body">
            @csrf
            <input type="hidden" name="_form" value="create">
            <div class="program-editor__grid">
                <div>
                    <label for="new-id">Slug ID Program <span class="req">*</span></label>
                    <input id="new-id" name="id" required pattern="[a-z0-9][a-z0-9\-]*"
                           value="{{ old('id') }}" placeholder="contoh: data-engineer-bnsp">
                </div>
                <div>
                    <label for="new-reg-code">Kode Registrasi <span class="req">*</span></label>
                    <input id="new-reg-code" name="reg_code" required maxlength="6"
                           value="{{ old('reg_code') }}" placeholder="contoh: DE">
                </div>
                <div>
                    <label for="new-title">Judul Program <span class="req">*</span></label>
                    <input id="new-title" name="title" required value="{{ old('title') }}" placeholder="contoh: Data Engineer Associate">
                </div>
                <div>
                    <label for="new-scheme">Skema <span class="req">*</span></label>
                    <select id="new-scheme" name="scheme" required>
                        <option value="bnsp" @selected(old('scheme') === 'bnsp')>Sertifikasi BNSP (SKKNI)</option>
                        <option value="mandiri" @selected(old('scheme') === 'mandiri')>Pelatihan Mandiri</option>
                    </select>
                </div>
                <div>
                    <label for="new-cat">Kategori <span class="req">*</span></label>
                    <select id="new-cat" name="cat" required>
                        <option value="data" @selected(old('cat') === 'data')>Data &amp; BI</option>
                        <option value="rpl" @selected(old('cat') === 'rpl')>Rekayasa Perangkat Lunak</option>
                        <option value="bisnis" @selected(old('cat') === 'bisnis')>Bisnis &amp; Manajemen</option>
                    </select>
                </div>
                <div>
                    <label for="new-jp">Durasi (JP) <span class="req">*</span></label>
                    <input id="new-jp" name="jp" type="number" min="1" max="1000" required value="{{ old('jp', 40) }}">
                </div>
                <div>
                    <label for="new-price">Total Biaya (IDR) <span class="req">*</span></label>
                    <input id="new-price" name="price" type="number" min="0" required value="{{ old('price', 3000000) }}">
                </div>
                <div>
                    <label for="new-fee-uji">Tarif Uji Kompetensi (IDR)</label>
                    <input id="new-fee-uji" name="fee_uji" type="number" min="0" value="{{ old('fee_uji', 1500000) }}">
                </div>
                <div>
                    <label for="new-fee-latih">Tarif Pelatihan (IDR)</label>
                    <input id="new-fee-latih" name="fee_latih" type="number" min="0" value="{{ old('fee_latih', 1500000) }}">
                </div>
                <div>
                    <label for="new-unit-group">Grup Unit SKKNI</label>
                    <input id="new-unit-group" name="unit_group" value="{{ old('unit_group') }}" placeholder="contoh: J.62DMI00">
                </div>
                <div style="grid-column: span 2;">
                    <label for="new-delivery">Metode Pelaksanaan <span class="req">*</span></label>
                    <input id="new-delivery" name="delivery" required
                           value="{{ old('delivery', 'Tatap muka di TUK Bekasi / Live online instruktur') }}">
                </div>
            </div>

            <div class="grid-2" style="margin-top: 14px; gap: 14px;">
                <div>
                    <label for="new-audience">Target Peserta <span class="req">*</span></label>
                    <textarea id="new-audience" name="audience" rows="2" required>{{ old('audience', 'Profesional TI, analis data, dan lulusan Vokasi/S1.') }}</textarea>
                </div>
                <div>
                    <label for="new-outcome">Capaian Kompetensi <span class="req">*</span></label>
                    <textarea id="new-outcome" name="outcome" rows="2" required>{{ old('outcome', 'Mampu merancang solusi kerja terstandar SKKNI BNSP.') }}</textarea>
                </div>
            </div>

            <div class="program-editor__actions">
                <label class="inline-check" style="margin-right: auto;">
                    <input type="checkbox" name="active" value="1" checked>
                    <span>Langsung tayangkan di katalog publik</span>
                </label>
                <button type="submit" class="admin-btn-accent">Simpan Program Baru</button>
            </div>
        </form>
    </details>

    <div class="admin-program-grid">
        @foreach($programs as $p)
            <article class="admin-program-card">
                <div class="admin-program-card__meta">
                    <div class="admin-program-card__tags">
                        <span class="mono" style="font-weight: 700; color: var(--ink);">{{ $p->reg_code }}</span>
                        <span>&middot;</span>
                        <span style="text-transform: uppercase; font-weight: 700; color: {{ $p->scheme === 'bnsp' ? 'var(--accent-ink)' : 'inherit' }};">
                            {{ $p->scheme }}
                        </span>
                        <span>&middot;</span>
                        <span>{{ $p->cat_label }}</span>
                    </div>
                    <span class="badge {{ $p->active ? 'badge--active' : 'badge--off' }}">
                        {{ $p->active ? 'Aktif di Katalog' : 'Nonaktif' }}
                    </span>
                </div>

                <div>
                    <h3 class="admin-program-card__title">{{ $p->title }}</h3>
                    <div class="mono muted" style="font-size: 11px;">
                        {{ $p->id }}@if($p->unit_group) &middot; {{ $p->unit_group }}@endif
                    </div>
                </div>

                <div class="admin-program-card__price">
                    <div>
                        <strong>Rp {{ number_format($p->price, 0, ',', '.') }}</strong>
                        <span class="muted" style="font-size: 11.5px; display: block;">
                            Pelatihan Rp {{ number_format($p->fee_latih, 0, ',', '.') }} + Uji Rp {{ number_format($p->fee_uji, 0, ',', '.') }}
                        </span>
                    </div>
                    <span class="mono muted" style="font-size: 11.5px; font-weight: 600;">{{ $p->jp }} JP</span>
                </div>

                @if($p->batches->isNotEmpty())
                    <div class="admin-batch-list">
                        @foreach($p->batches as $b)
                            <div class="admin-batch-row">
                                <span>{{ $b->label }} &middot; {{ $b->place }}</span>
                                <span class="admin-batch-row__seats {{ $b->seats === 0 ? 'admin-batch-row__seats--full' : ($b->seats <= 3 ? 'admin-batch-row__seats--low' : '') }}">
                                    {{ $b->seats }} kursi
                                </span>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="admin-batch-row">
                        <span class="muted">Belum ada jadwal batch aktif</span>
                        <span class="mono muted">0 batch</span>
                    </div>
                @endif

                <div class="admin-program-card__foot">
                    <form method="POST" action="{{ route('admin.programs.toggle', $p->id) }}">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="admin-pill-btn">
                            {{ $p->active ? 'Nonaktifkan' : 'Aktifkan' }}
                        </button>
                    </form>

                    <a href="{{ route('program', $p->id) }}" class="admin-pill-btn" target="_blank" rel="noopener">
                        Lihat Publik
                    </a>

                    <form method="POST" action="{{ route('admin.programs.destroy', $p->id) }}"
                          style="margin-left: auto;"
                          onsubmit="return confirm('Hapus program {{ addslashes($p->title) }} dari katalog?');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="admin-pill-btn" title="Hapus program" aria-label="Hapus {{ $p->title }}" style="color: var(--danger);">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                                <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                            </svg>
                        </button>
                    </form>
                </div>

                <details class="program-editor" id="edit-{{ $p->id }}" style="margin-top: 4px;">
                    <summary>
                        <span>Edit Rincian &amp; Tarif Program</span>
                        <span class="mono muted" style="font-size: 10.5px;">Buka editor</span>
                    </summary>

                    <form method="POST" action="{{ route('admin.programs.update', $p->id) }}" class="program-editor__body">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="full" value="1">

                        <div class="program-editor__grid">
                            <div>
                                <label for="title-{{ $p->id }}">Judul Program</label>
                                <input id="title-{{ $p->id }}" name="title" required value="{{ $p->title }}">
                            </div>
                            <div>
                                <label for="reg-code-{{ $p->id }}">Kode Reg</label>
                                <input id="reg-code-{{ $p->id }}" name="reg_code" required maxlength="6" value="{{ $p->reg_code }}">
                            </div>
                            <div>
                                <label for="scheme-{{ $p->id }}">Skema</label>
                                <select id="scheme-{{ $p->id }}" name="scheme" required>
                                    <option value="bnsp" @selected($p->scheme === 'bnsp')>Sertifikasi BNSP</option>
                                    <option value="mandiri" @selected($p->scheme === 'mandiri')>Pelatihan Mandiri</option>
                                </select>
                            </div>
                            <div>
                                <label for="cat-{{ $p->id }}">Kategori</label>
                                <select id="cat-{{ $p->id }}" name="cat" required>
                                    <option value="data" @selected($p->cat === 'data')>Data &amp; BI</option>
                                    <option value="rpl" @selected($p->cat === 'rpl')>Rekayasa Perangkat Lunak</option>
                                    <option value="bisnis" @selected($p->cat === 'bisnis')>Bisnis &amp; Manajemen</option>
                                </select>
                            </div>
                            <div>
                                <label for="jp-{{ $p->id }}">Durasi (JP)</label>
                                <input id="jp-{{ $p->id }}" name="jp" type="number" min="1" max="1000" required value="{{ $p->jp }}">
                            </div>
                            <div>
                                <label for="unit-{{ $p->id }}">Grup Unit SKKNI</label>
                                <input id="unit-{{ $p->id }}" name="unit_group" value="{{ $p->unit_group }}">
                            </div>
                            <div>
                                <label for="price-{{ $p->id }}">Total Biaya (IDR)</label>
                                <input id="price-{{ $p->id }}" name="price" type="number" min="0" required value="{{ $p->price }}">
                            </div>
                            <div>
                                <label for="fee-uji-{{ $p->id }}">Tarif Uji (IDR)</label>
                                <input id="fee-uji-{{ $p->id }}" name="fee_uji" type="number" min="0" value="{{ $p->fee_uji }}">
                            </div>
                            <div>
                                <label for="fee-latih-{{ $p->id }}">Tarif Pelatihan (IDR)</label>
                                <input id="fee-latih-{{ $p->id }}" name="fee_latih" type="number" min="0" value="{{ $p->fee_latih }}">
                            </div>
                        </div>

                        <div style="margin-top: 14px;">
                            <label for="delivery-{{ $p->id }}">Metode Pelaksanaan</label>
                            <input id="delivery-{{ $p->id }}" name="delivery" required value="{{ $p->delivery }}">
                        </div>

                        <div class="grid-2" style="margin-top: 14px; gap: 14px;">
                            <div>
                                <label for="audience-{{ $p->id }}">Target Peserta</label>
                                <textarea id="audience-{{ $p->id }}" name="audience" rows="2" required>{{ $p->audience }}</textarea>
                            </div>
                            <div>
                                <label for="outcome-{{ $p->id }}">Capaian Kompetensi</label>
                                <textarea id="outcome-{{ $p->id }}" name="outcome" rows="2" required>{{ $p->outcome }}</textarea>
                            </div>
                        </div>

                        <div class="program-editor__actions">
                            <label class="inline-check" style="margin-right: auto;">
                                <input type="checkbox" name="active" value="1" @checked($p->active)>
                                <span>Aktif (ditampilkan di katalog publik)</span>
                            </label>
                            <button type="submit" class="admin-btn-navy">Simpan Perubahan</button>
                        </div>
                    </form>
                </details>
            </article>
        @endforeach
    </div>
@endsection
