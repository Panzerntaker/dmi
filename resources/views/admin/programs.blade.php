@extends('admin.layout')

@section('title', 'Katalog Program & Batch')
@section('tab_label', 'Katalog & Batch')

@section('admin_content')
    @php
        $openCreateOnLoad = request()->boolean('new') || ($errors->any() && old('_form') === 'create');
    @endphp

    <div class="admin-toolbar" style="margin-bottom: 16px;">
        <div>
            <h2 style="font-size: 16px; font-weight: 700; color: var(--ink); margin: 0;">
                Manajemen Skema, Biaya &amp; Kuota Batch
            </h2>
            <p class="muted" style="font-size: 12px; margin-top: 2px;">
                Perubahan harga, jadwal batch, atau status aktif langsung tampil pada katalog publik.
            </p>
        </div>

        <button type="button" id="toggleNewProgramBtn" class="admin-btn-accent" style="height: 40px; padding: 0 16px;">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M5 12h14"/><path d="M12 5v14"/>
            </svg>
            <span>Tambah Program</span>
        </button>
    </div>

    <form method="POST"
          action="{{ route('admin.programs.store') }}"
          id="programEditorPanel"
          class="program-editor admin-panel"
          style="display: {{ $openCreateOnLoad ? 'block' : 'none' }}; padding: 20px; margin-bottom: 18px;"
          data-store-url="{{ route('admin.programs.store') }}">
        @csrf
        <input type="hidden" name="_method" id="programFormMethod" value="POST">
        <input type="hidden" name="_form" id="programFormMode" value="create">
        <input type="hidden" name="full" id="programFormFull" value="1">
        <input type="hidden" name="active" value="1">

        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px;">
            <h3 id="programEditorHeading" style="font-size: 14px; font-weight: 700; color: var(--ink); margin: 0;">
                Tambah Program Baru
            </h3>
            <button type="button" id="closeProgramEditorBtn"
                    style="background: transparent; border: 0; font-size: 12px; color: var(--ink-muted); cursor: pointer;">
                Tutup
            </button>
        </div>

        <div class="program-editor__grid" style="font-size: 12px;">
            <div style="grid-column: span 2;">
                <label for="pfTitle">Judul Program</label>
                <input id="pfTitle" name="title" type="text" required minlength="3"
                       value="{{ old('title') }}" placeholder="Contoh: Junior Network Administrator">
            </div>
            <div>
                <label for="pfRegCode">Kode Reg (2-4 huruf)</label>
                <input id="pfRegCode" name="reg_code" type="text" required maxlength="6" class="mono"
                       style="text-transform: uppercase;" value="{{ old('reg_code', 'CL') }}">
            </div>

            <div id="pfIdWrap">
                <label for="pfId">Slug ID (unik)</label>
                <input id="pfId" name="id" type="text" required pattern="[a-z0-9][a-z0-9\-]*" class="mono"
                       value="{{ old('id') }}" placeholder="junior-network-admin">
            </div>
            <div>
                <label for="pfScheme">Skema</label>
                <select id="pfScheme" name="scheme" required>
                    <option value="bnsp" @selected(old('scheme') === 'bnsp')>Sertifikasi BNSP (SKKNI)</option>
                    <option value="mandiri" @selected(old('scheme') === 'mandiri')>Pelatihan Mandiri</option>
                </select>
            </div>
            <div>
                <label for="pfCat">Kategori</label>
                <select id="pfCat" name="cat" required>
                    <option value="data" @selected(old('cat') === 'data')>Data &amp; BI</option>
                    <option value="rpl" @selected(old('cat') === 'rpl')>Rekayasa Perangkat Lunak</option>
                    <option value="bisnis" @selected(old('cat') === 'bisnis')>Manajemen &amp; Bisnis</option>
                </select>
            </div>

            <div>
                <label for="pfJp">Durasi (JP)</label>
                <input id="pfJp" name="jp" type="number" min="1" max="1000" required value="{{ old('jp', 16) }}">
            </div>
            <div>
                <label for="pfFeeUji">Biaya Uji BNSP (IDR)</label>
                <input id="pfFeeUji" name="fee_uji" type="number" min="0" value="{{ old('fee_uji', 400000) }}">
            </div>
            <div>
                <label for="pfFeeLatih">Biaya Pelatihan (IDR)</label>
                <input id="pfFeeLatih" name="fee_latih" type="number" min="0" value="{{ old('fee_latih', 150000) }}">
            </div>

            <div>
                <label for="pfPrice">Total Biaya Publik (IDR)</label>
                <input id="pfPrice" name="price" type="number" min="0" required value="{{ old('price', 550000) }}">
            </div>
            <div>
                <label for="pfUnitGroup">Grup Unit SKKNI</label>
                <input id="pfUnitGroup" name="unit_group" type="text" class="mono" value="{{ old('unit_group', 'J.620600') }}" placeholder="J.620600">
            </div>
            <div>
                <label for="pfDelivery">Metode Pelaksanaan</label>
                <input id="pfDelivery" name="delivery" type="text" required value="{{ old('delivery', 'Tatap muka di TUK Bekasi / Zoom') }}">
            </div>

            <div>
                <label for="pfBatchLabel">Jadwal Batch Terdekat</label>
                <input id="pfBatchLabel" name="batch_label" type="text" value="{{ old('batch_label', '14-15 Feb 2027') }}">
            </div>
            <div>
                <label for="pfBatchPlace">Lokasi Batch</label>
                <input id="pfBatchPlace" name="batch_place" type="text" value="{{ old('batch_place', 'Lab TUK Bantargebang') }}">
            </div>
            <div>
                <label for="pfBatchSeats">Sisa Kursi</label>
                <input id="pfBatchSeats" name="batch_seats" type="number" min="0" value="{{ old('batch_seats', 15) }}">
                <p class="hint">Kursi yang masih bisa didaftari saat ini.</p>
            </div>
            <div class="field">
                <label for="pfBatchCapacity">Kapasitas Total Batch</label>
                <input id="pfBatchCapacity" name="batch_capacity" type="number" min="0" value="{{ old('batch_capacity') }}" placeholder="Kosongkan = pertahankan">
                <p class="hint">Total kursi batch (tidak boleh di bawah kursi yang sedang terpegang pendaftaran aktif).</p>
            </div>

            <div class="u-span-3">
                <label for="pfAudience">Target Peserta</label>
                <input id="pfAudience" name="audience" type="text" required value="{{ old('audience', 'Profesional TI, analis data, dan lulusan Vokasi/S1.') }}">
            </div>

            <div class="u-span-3">
                <label for="pfOutcome">Ringkasan Capaian Peserta</label>
                <textarea id="pfOutcome" name="outcome" rows="2" required>{{ old('outcome', 'Mampu merancang solusi kerja terstandar SKKNI BNSP.') }}</textarea>
            </div>
        </div>

        <div class="program-editor__actions" style="justify-content: space-between; margin-top: 16px;">
            <div class="u-fs-12-soft">
                Total Biaya Publik: <strong id="pfTotalPreview" style="font-size: 14px; color: var(--ink);">Rp 550.000</strong>
            </div>
            <button type="submit" id="pfSubmitBtn" class="admin-btn-accent" style="height: 40px; padding: 0 20px;">
                Simpan Program Baru
            </button>
        </div>
    </form>

    <div class="admin-program-grid">
        @foreach($programs as $p)
            @php
                $firstBatch = $p->batches->first();
                $editPayload = [
                    'id' => $p->id,
                    'reg_code' => $p->reg_code,
                    'title' => $p->title,
                    'scheme' => $p->scheme,
                    'cat' => $p->cat,
                    'price' => (int) $p->price,
                    'fee_uji' => (int) $p->fee_uji,
                    'fee_latih' => (int) $p->fee_latih,
                    'jp' => (int) $p->jp,
                    'unit_group' => (string) $p->unit_group,
                    'delivery' => (string) $p->delivery,
                    'audience' => (string) $p->audience,
                    'outcome' => (string) $p->outcome,
                    'batch_label' => (string) ($firstBatch?->label ?? ''),
                    'batch_place' => (string) ($firstBatch?->place ?? ''),
                    'batch_seats' => (int) ($firstBatch?->seats ?? 15),
                    'batch_capacity' => $firstBatch ? (int) $firstBatch->capacity : null,
                    'update_url' => route('admin.programs.update', $p->id),
                ];
            @endphp

            <article class="admin-program-card">
                <div class="admin-program-card__head">
                    <div class="u-min-w-0">
                        <div class="admin-program-card__kicker">
                            {{ $p->reg_code }} &middot; {{ strtoupper($p->scheme) }} &middot; {{ strtoupper($p->cat_label) }}
                        </div>
                        <h3 class="admin-program-card__title">{{ $p->title }}</h3>
                    </div>
                    <div class="admin-program-card__price">
                        Rp {{ number_format($p->price, 0, ',', '.') }}
                    </div>
                </div>

                @if($firstBatch)
                    <div class="admin-program-card__batch">
                        <span>{{ $firstBatch->label }} &middot; {{ $firstBatch->place }}</span>
                        <span class="admin-program-card__seats {{ $firstBatch->seats === 0 ? 'is-full' : ($firstBatch->seats <= 3 ? 'is-low' : '') }}">
                            {{ $firstBatch->seats }} kursi
                        </span>
                    </div>
                @else
                    <div class="admin-program-card__batch">
                        <span class="muted">Belum ada batch aktif</span>
                        <span class="mono muted">0 kursi</span>
                    </div>
                @endif

                <div class="admin-program-card__foot">
                    <form method="POST" action="{{ route('admin.programs.toggle', $p->id) }}">
                        @csrf
                        @method('PATCH')
                        <button type="submit"
                                class="admin-program-toggle {{ $p->active ? 'is-active' : '' }}"
                                aria-label="{{ $p->active ? 'Nonaktifkan '.$p->title : 'Aktifkan '.$p->title }}">
                            {{ $p->active ? 'Aktif di Katalog' : 'Nonaktif' }}
                        </button>
                    </form>

                    <div style="display: flex; align-items: center; gap: 8px;">
                        <button type="button"
                                class="admin-pill-btn"
                                style="height: 32px; padding: 0 12px; font-size: 12px;"
                                data-edit-program='@json($editPayload)'>
                            Edit
                        </button>

                        <form method="POST" action="{{ route('admin.programs.destroy', $p->id) }}"
                              data-confirm="Hapus program {{ $p->title }}?">
                            @csrf
                            @method('DELETE')
                            <button type="submit"
                                    class="admin-icon-btn"
                                    style="width: 32px; height: 32px; background: transparent;"
                                    aria-label="Hapus {{ $p->title }}"
                                    title="Hapus {{ $p->title }}">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                                    <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                                </svg>
                            </button>
                        </form>
                    </div>
                </div>
            </article>
        @endforeach
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-programs.js') }}?v={{ filemtime(public_path('js/admin-programs.js')) }}" defer></script>
@endpush
