@extends('admin.layout')

@section('title', 'Program')

@section('content')
<div class="admin-head">
    <div>
        <span class="mono">program</span>
        <h1>Katalog &amp; harga program</h1>
    </div>
    <div class="toolbar">
        <a class="btn btn--ghost btn--sm" href="{{ route('katalog') }}" target="_blank" rel="noopener">
            <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 4h6v6"/><path d="M20 4 10 14"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>
            Lihat di situs
        </a>
    </div>
</div>

{{-- Tambah program baru --}}
<details class="program-editor">
    <summary>
        <span>
            <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-3px;margin-right:6px"><path d="M12 5v14M5 12h14"/></svg>
            Tambah Program Baru
        </span>
        <span class="mono">form lengkap</span>
    </summary>
    <div class="program-editor__body">
        <form method="POST" action="{{ route('admin.programs.store') }}">
            @csrf
            <div class="program-editor__grid">
                <div class="field">
                    <label for="new-id">ID program (slug)</label>
                    <input id="new-id" type="text" name="id" value="{{ old('id') }}" placeholder="mis. cyber-security" pattern="[a-z0-9][a-z0-9-]*" required maxlength="64">
                    <p class="hint">Huruf kecil, angka, dan tanda hubung.</p>
                </div>
                <div class="field">
                    <label for="new-regcode">Kode registrasi</label>
                    <input id="new-regcode" type="text" name="reg_code" value="{{ old('reg_code') }}" placeholder="mis. CS" required maxlength="6">
                </div>
                <div class="field">
                    <label for="new-title">Judul program</label>
                    <input id="new-title" type="text" name="title" value="{{ old('title') }}" required maxlength="140">
                </div>
                <div class="field">
                    <label for="new-scheme">Skema</label>
                    <select id="new-scheme" name="scheme" required>
                        <option value="bnsp" @selected(old('scheme') === 'bnsp')>BNSP (SKKNI)</option>
                        <option value="mandiri" @selected(old('scheme') === 'mandiri')>Pelatihan mandiri</option>
                    </select>
                </div>
                <div class="field">
                    <label for="new-cat">Kategori</label>
                    <select id="new-cat" name="cat" required>
                        <option value="data" @selected(old('cat') === 'data')>Data &amp; BI</option>
                        <option value="rpl" @selected(old('cat') === 'rpl')>Rekayasa Perangkat Lunak</option>
                        <option value="bisnis" @selected(old('cat') === 'bisnis')>Bisnis &amp; Manajemen</option>
                    </select>
                </div>
                <div class="field">
                    <label for="new-jp">Jam pelatihan (JP)</label>
                    <input id="new-jp" type="number" name="jp" value="{{ old('jp', 16) }}" min="1" max="1000" required>
                </div>
                <div class="field">
                    <label for="new-price">Harga total (Rp)</label>
                    <input id="new-price" type="number" name="price" value="{{ old('price', 0) }}" min="0" required>
                </div>
                <div class="field">
                    <label for="new-feeuji">Biaya uji (Rp)</label>
                    <input id="new-feeuji" type="number" name="fee_uji" value="{{ old('fee_uji', 0) }}" min="0">
                </div>
                <div class="field">
                    <label for="new-feelatih">Biaya latihan (Rp)</label>
                    <input id="new-feelatih" type="number" name="fee_latih" value="{{ old('fee_latih', 0) }}" min="0">
                </div>
            </div>

            <div class="field-row" style="margin-top:14px">
                <div class="field">
                    <label for="new-unitgroup">Kelompok unit (mis. J.620100)</label>
                    <input id="new-unitgroup" type="text" name="unit_group" value="{{ old('unit_group') }}" maxlength="40">
                </div>
            </div>

            <div class="field">
                <label for="new-audience">Target peserta</label>
                <textarea id="new-audience" name="audience" required maxlength="2000">{{ old('audience') }}</textarea>
            </div>
            <div class="field">
                <label for="new-outcome">Capaian pembelajaran</label>
                <textarea id="new-outcome" name="outcome" required maxlength="2000">{{ old('outcome') }}</textarea>
            </div>
            <div class="field">
                <label for="new-delivery">Metode pelaksanaan</label>
                <input id="new-delivery" type="text" name="delivery" value="{{ old('delivery') }}" placeholder="Teori online + uji tatap muka di lab TUK" required maxlength="400">
            </div>

            <label class="check">
                <input type="checkbox" name="active" value="1" @checked(old('active', true))>
                <span>Tayangkan program ini di katalog publik</span>
            </label>

            <div class="program-editor__actions">
                <button class="btn btn--accent" type="submit">
                    <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    Simpan Program
                </button>
            </div>
        </form>
    </div>
</details>

{{-- Daftar program --}}
<div class="table-wrap" style="margin-top:20px">
    <table class="data">
        <thead>
            <tr>
                <th>Program</th>
                <th>Jadwal</th>
                <th>Harga &amp; komponen</th>
                <th>Status</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($programs as $program)
                <tr>
                    <td>
                        <strong>{{ $program->title }}</strong>
                        <span class="sub">{{ $program->scheme_label }} · {{ $program->cat_label }}</span>
                        <span class="sub">{{ $program->id }} · {{ $program->jp }} JP · kelompok unit {{ $program->unit_group ?: '—' }}</span>
                    </td>
                    <td style="font-size:12px;white-space:nowrap">
                        {{ $program->batches_count }} jadwal
                        @if ($program->soldSeats ?? false)
                            <span class="sub">{{ $program->soldSeats }} kursi terisi</span>
                        @endif
                    </td>
                    <td class="tabular" style="white-space:nowrap">
                        <strong>Rp {{ number_format($program->price, 0, ',', '.') }}</strong>
                        <span class="sub">Uji Rp {{ number_format($program->fee_uji, 0, ',', '.') }} · Latih Rp {{ number_format($program->fee_latih, 0, ',', '.') }}</span>
                    </td>
                    <td>
                        <span class="badge {{ $program->active ? 'badge--active' : 'badge--off' }}">
                            {{ $program->active ? 'Aktif' : 'Nonaktif' }}
                        </span>
                    </td>
                    <td style="white-space:nowrap">
                        <form method="POST" action="{{ route('admin.programs.toggle', ['id' => $program->id]) }}" style="display:inline">
                            @csrf
                            @method('PATCH')
                            <button class="btn btn--ghost btn--sm" type="submit">
                                {{ $program->active ? 'Nonaktifkan' : 'Aktifkan' }}
                            </button>
                        </form>
                    </td>
                </tr>
                <tr>
                    <td colspan="5" style="padding-top:0;border-bottom:1px solid var(--line)">
                        <details class="program-editor" style="margin-top:0">
                            <summary>
                                <span>Edit {{ $program->title }}</span>
                                <span class="mono">harga · status · detail</span>
                            </summary>
                            <div class="program-editor__body">
                                {{-- Form cepat: harga & komponen saja --}}
                                <form class="inline-form" method="POST" action="{{ route('admin.programs.update', ['id' => $program->id]) }}">
                                    @csrf
                                    @method('PATCH')
                                    <label for="price-{{ $program->id }}" style="font-size:11px;margin:0">Harga</label>
                                    <input id="price-{{ $program->id }}" type="number" name="price" value="{{ $program->price }}" min="0" style="width:120px" required>
                                    <label for="fu-{{ $program->id }}" style="font-size:11px;margin:0">Uji</label>
                                    <input id="fu-{{ $program->id }}" type="number" name="fee_uji" value="{{ $program->fee_uji }}" min="0" style="width:110px" required>
                                    <label for="fl-{{ $program->id }}" style="font-size:11px;margin:0">Latih</label>
                                    <input id="fl-{{ $program->id }}" type="number" name="fee_latih" value="{{ $program->fee_latih }}" min="0" style="width:110px" required>
                                    <label class="check" style="font-size:11px;margin:0">
                                        <input type="checkbox" name="active" value="1" @checked($program->active)> aktif
                                    </label>
                                    <button class="btn btn--sm" type="submit">Simpan cepat</button>
                                </form>

                                {{-- Form lengkap --}}
                                <details style="margin-top:18px">
                                    <summary style="cursor:pointer;font-size:12.5px;font-weight:600;color:var(--accent-strong)">Ubah detail lengkap program</summary>
                                    <form method="POST" action="{{ route('admin.programs.update', ['id' => $program->id]) }}" style="margin-top:14px">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="full" value="1">
                                        <div class="program-editor__grid">
                                            <div class="field">
                                                <label for="t-{{ $program->id }}">Judul</label>
                                                <input id="t-{{ $program->id }}" type="text" name="title" value="{{ $program->title }}" required maxlength="140">
                                            </div>
                                            <div class="field">
                                                <label for="rc-{{ $program->id }}">Kode registrasi</label>
                                                <input id="rc-{{ $program->id }}" type="text" name="reg_code" value="{{ $program->reg_code }}" required maxlength="6">
                                            </div>
                                            <div class="field">
                                                <label for="jp-{{ $program->id }}">JP</label>
                                                <input id="jp-{{ $program->id }}" type="number" name="jp" value="{{ $program->jp }}" min="1" max="1000" required>
                                            </div>
                                            <div class="field">
                                                <label for="sc-{{ $program->id }}">Skema</label>
                                                <select id="sc-{{ $program->id }}" name="scheme" required>
                                                    <option value="bnsp" @selected($program->scheme === 'bnsp')>BNSP (SKKNI)</option>
                                                    <option value="mandiri" @selected($program->scheme === 'mandiri')>Pelatihan mandiri</option>
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label for="ct-{{ $program->id }}">Kategori</label>
                                                <select id="ct-{{ $program->id }}" name="cat" required>
                                                    <option value="data" @selected($program->cat === 'data')>Data &amp; BI</option>
                                                    <option value="rpl" @selected($program->cat === 'rpl')>Rekayasa Perangkat Lunak</option>
                                                    <option value="bisnis" @selected($program->cat === 'bisnis')>Bisnis &amp; Manajemen</option>
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label for="ug-{{ $program->id }}">Kelompok unit</label>
                                                <input id="ug-{{ $program->id }}" type="text" name="unit_group" value="{{ $program->unit_group }}" maxlength="40">
                                            </div>
                                        </div>
                                        <div class="field-row" style="margin-top:12px">
                                            <div class="field">
                                                <label for="au-{{ $program->id }}">Target peserta</label>
                                                <textarea id="au-{{ $program->id }}" name="audience" required maxlength="2000">{{ $program->audience }}</textarea>
                                            </div>
                                            <div class="field">
                                                <label for="oc-{{ $program->id }}">Capaian</label>
                                                <textarea id="oc-{{ $program->id }}" name="outcome" required maxlength="2000">{{ $program->outcome }}</textarea>
                                            </div>
                                        </div>
                                        <div class="field">
                                            <label for="dv-{{ $program->id }}">Metode pelaksanaan</label>
                                            <input id="dv-{{ $program->id }}" type="text" name="delivery" value="{{ $program->delivery }}" required maxlength="400">
                                        </div>
                                        <input type="hidden" name="price" value="{{ $program->price }}">
                                        <input type="hidden" name="fee_uji" value="{{ $program->fee_uji }}">
                                        <input type="hidden" name="fee_latih" value="{{ $program->fee_latih }}">
                                        <label class="check">
                                            <input type="checkbox" name="active" value="1" @checked($program->active)>
                                            <span>Tayangkan di katalog publik</span>
                                        </label>
                                        <div class="program-editor__actions">
                                            <button class="btn btn--accent btn--sm" type="submit">Simpan detail</button>
                                        </div>
                                    </form>
                                </details>
                            </div>
                        </details>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" style="color:var(--ink-muted)">Belum ada program. Tambahkan melalui formulir di atas.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
