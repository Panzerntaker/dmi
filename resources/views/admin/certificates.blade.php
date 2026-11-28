@extends('admin.layout')

@section('title', 'Sertifikat')

@section('content')
<div class="admin-head">
    <div>
        <span class="mono">sertifikat</span>
        <h1>Penerbitan &amp; status sertifikat</h1>
    </div>
    <form class="inline-form" method="GET" action="{{ route('admin.certificates') }}">
        <input type="search" name="q" value="{{ $q }}" placeholder="ID, pemegang, skema">
        <button class="btn btn--sm" type="submit">Cari</button>
    </form>
</div>

<div class="grid-2" style="align-items:start;gap:20px">
    <div>
        <h2 style="font-size:17px;margin-bottom:12px">Terbit / perbarui sertifikat</h2>
        <form class="panel" method="POST" action="{{ route('admin.certificates.store') }}">
            @csrf
            <div class="field">
                <label for="certId">ID sertifikat *</label>
                <input id="certId" name="certId" type="text" required maxlength="32" placeholder="DMI-BNSP-2026-BI-0001" value="{{ old('certId') }}">
                <p class="hint">Format: DMI-BNSP-YYYY-XX-NNNN.</p>
            </div>
            <div class="field">
                <label for="holder">Nama pemegang *</label>
                <input id="holder" name="holder" type="text" required maxlength="120" value="{{ old('holder') }}">
            </div>
            <div class="field">
                <label for="scheme">Skema *</label>
                <input id="scheme" name="scheme" type="text" required maxlength="140" list="scheme-list" value="{{ old('scheme') }}">
                <datalist id="scheme-list">
                    @foreach ($programs as $program)
                        <option value="{{ $program->scheme_code }} {{ $program->title }}"></option>
                    @endforeach
                </datalist>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="unitGroup">Kelompok unit</label>
                    <input id="unitGroup" name="unitGroup" type="text" maxlength="40" value="{{ old('unitGroup') }}">
                </div>
                <div class="field">
                    <label for="issued">Tanggal terbit *</label>
                    <input id="issued" name="issued" type="date" required value="{{ old('issued', now()->format('Y-m-d')) }}">
                </div>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="assessor">Asesor *</label>
                    <input id="assessor" name="assessor" type="text" required maxlength="120" value="{{ old('assessor') }}">
                </div>
                <div class="field">
                    <label for="regBnsp">Registrasi BNSP *</label>
                    <input id="regBnsp" name="regBnsp" type="text" required maxlength="60" value="{{ old('regBnsp') }}">
                </div>
            </div>
            <button class="btn" type="submit">Simpan sertifikat</button>
        </form>
    </div>

    <div>
        <h2 style="font-size:17px;margin-bottom:12px">Sertifikat terdaftar</h2>
        <div class="table-wrap">
            <table class="data">
                <thead><tr><th>ID</th><th>Pemegang</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($certificates as $certificate)
                        <tr>
                            <td style="font-family:var(--font-mono);font-size:11px">
                                {{ $certificate->cert_id }}
                                <span class="sub">{{ $certificate->issued_label }}</span>
                            </td>
                            <td>
                                {{ $certificate->holder }}
                                <span class="sub">{{ \Illuminate\Support\Str::limit($certificate->scheme, 46) }}</span>
                            </td>
                            <td>
                                <form class="inline-form" method="POST" action="{{ route('admin.certificates.update', ['certId' => $certificate->cert_id]) }}">
                                    @csrf
                                    @method('PATCH')
                                    <select name="status" aria-label="Status sertifikat">
                                        <option value="active" @selected($certificate->status === 'active')>active</option>
                                        <option value="revoked" @selected($certificate->status === 'revoked')>revoked</option>
                                    </select>
                                    <button class="btn btn--sm" type="submit">Ubah</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3" style="color:var(--ink-muted)">Belum ada sertifikat.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $certificates->links('partials.pagination') }}
    </div>
</div>
@endsection
