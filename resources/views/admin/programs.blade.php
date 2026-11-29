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
            </div>

            <div style="grid-column: span 3;">
                <label for="pfAudience">Target Peserta</label>
                <input id="pfAudience" name="audience" type="text" required value="{{ old('audience', 'Profesional TI, analis data, dan lulusan Vokasi/S1.') }}">
            </div>

            <div style="grid-column: span 3;">
                <label for="pfOutcome">Ringkasan Capaian Peserta</label>
                <textarea id="pfOutcome" name="outcome" rows="2" required>{{ old('outcome', 'Mampu merancang solusi kerja terstandar SKKNI BNSP.') }}</textarea>
            </div>
        </div>

        <div class="program-editor__actions" style="justify-content: space-between; margin-top: 16px;">
            <div style="font-size: 12px; color: var(--ink-soft);">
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
                    'update_url' => route('admin.programs.update', $p->id),
                ];
            @endphp

            <article class="admin-program-card">
                <div class="admin-program-card__head">
                    <div style="min-width: 0;">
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
                              data-confirm="Hapus program {{ addslashes($p->title) }}?">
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
    <script nonce="@cspNonce">
        (function () {
            var panel = document.getElementById('programEditorPanel');
            var toggleBtn = document.getElementById('toggleNewProgramBtn');
            var closeBtn = document.getElementById('closeProgramEditorBtn');
            var heading = document.getElementById('programEditorHeading');
            var methodInput = document.getElementById('programFormMethod');
            var modeInput = document.getElementById('programFormMode');
            var submitBtn = document.getElementById('pfSubmitBtn');
            var idWrap = document.getElementById('pfIdWrap');

            var fTitle = document.getElementById('pfTitle');
            var fReg = document.getElementById('pfRegCode');
            var fId = document.getElementById('pfId');
            var fScheme = document.getElementById('pfScheme');
            var fCat = document.getElementById('pfCat');
            var fJp = document.getElementById('pfJp');
            var fFeeUji = document.getElementById('pfFeeUji');
            var fFeeLatih = document.getElementById('pfFeeLatih');
            var fPrice = document.getElementById('pfPrice');
            var fUnit = document.getElementById('pfUnitGroup');
            var fDelivery = document.getElementById('pfDelivery');
            var fBLabel = document.getElementById('pfBatchLabel');
            var fBPlace = document.getElementById('pfBatchPlace');
            var fBSeats = document.getElementById('pfBatchSeats');
            var fAudience = document.getElementById('pfAudience');
            var fOutcome = document.getElementById('pfOutcome');
            var totalPreview = document.getElementById('pfTotalPreview');

            function syncTotal() {
                if (!totalPreview || !fPrice) return;
                var val = Number(fPrice.value || 0);
                totalPreview.textContent = 'Rp ' + val.toLocaleString('id-ID');
            }

            function recalcPrice() {
                var lat = Number(fFeeLatih.value || 0);
                var uji = fScheme.value === 'bnsp' ? Number(fFeeUji.value || 0) : 0;
                fPrice.value = lat + uji;
                syncTotal();
            }

            if (fFeeUji) fFeeUji.addEventListener('input', recalcPrice);
            if (fFeeLatih) fFeeLatih.addEventListener('input', recalcPrice);
            if (fScheme) fScheme.addEventListener('change', recalcPrice);
            if (fPrice) fPrice.addEventListener('input', syncTotal);

            if (fTitle && fId) {
                fTitle.addEventListener('input', function () {
                    if (modeInput.value === 'create' && !fId.dataset.touched) {
                        fId.value = fTitle.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60);
                    }
                });
                fId.addEventListener('input', function () { fId.dataset.touched = '1'; });
            }

            function openCreate() {
                panel.action = panel.getAttribute('data-store-url');
                methodInput.value = 'POST';
                modeInput.value = 'create';
                heading.textContent = 'Tambah Program Baru';
                submitBtn.textContent = 'Simpan Program Baru';
                if (idWrap) idWrap.style.display = 'block';
                fId.required = true;
                fId.disabled = false;
                fId.value = '';
                delete fId.dataset.touched;
                fTitle.value = '';
                fReg.value = 'CL';
                fScheme.value = 'bnsp';
                fCat.value = 'rpl';
                fJp.value = 16;
                fFeeUji.value = 400000;
                fFeeLatih.value = 150000;
                fPrice.value = 550000;
                fUnit.value = 'J.620600';
                fDelivery.value = 'Tatap muka di TUK Bekasi / Zoom';
                fBLabel.value = '14-15 Feb 2027';
                fBPlace.value = 'Lab TUK Bantargebang';
                fBSeats.value = 15;
                fAudience.value = 'Profesional TI, analis data, dan lulusan Vokasi/S1.';
                fOutcome.value = 'Mampu merancang solusi kerja terstandar SKKNI BNSP.';
                syncTotal();
                panel.style.display = 'block';
                panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }

            if (toggleBtn) {
                toggleBtn.addEventListener('click', function () {
                    if (panel.style.display === 'block' && modeInput.value === 'create') {
                        panel.style.display = 'none';
                    } else {
                        openCreate();
                    }
                });
            }

            if (closeBtn) {
                closeBtn.addEventListener('click', function () {
                    panel.style.display = 'none';
                });
            }

            document.querySelectorAll('[data-edit-program]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var p = JSON.parse(btn.getAttribute('data-edit-program'));
                    panel.action = p.update_url;
                    methodInput.value = 'PATCH';
                    modeInput.value = 'edit';
                    heading.textContent = 'Ubah Program & Batch Terdekat';
                    submitBtn.textContent = 'Simpan Perubahan';
                    if (idWrap) idWrap.style.display = 'none';
                    fId.required = false;
                    fId.disabled = true;
                    fTitle.value = p.title;
                    fReg.value = p.reg_code;
                    fScheme.value = p.scheme;
                    fCat.value = p.cat;
                    fJp.value = p.jp;
                    fFeeUji.value = p.fee_uji;
                    fFeeLatih.value = p.fee_latih;
                    fPrice.value = p.price;
                    fUnit.value = p.unit_group || '';
                    fDelivery.value = p.delivery;
                    fAudience.value = p.audience;
                    fOutcome.value = p.outcome;
                    fBLabel.value = p.batch_label || '';
                    fBPlace.value = p.batch_place || '';
                    fBSeats.value = p.batch_seats;
                    syncTotal();
                    panel.style.display = 'block';
                    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            });

            syncTotal();
        })();
    </script>
@endpush
