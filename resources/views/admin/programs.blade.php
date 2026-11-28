@extends('admin.layout')

@section('title', 'Program')

@section('content')
<div class="admin-head">
    <div>
        <span class="mono">program</span>
        <h1>Katalog &amp; harga program</h1>
    </div>
    <a class="btn btn--ghost btn--sm" href="{{ route('katalog') }}">Lihat di situs →</a>
</div>

<div class="table-wrap">
    <table class="data">
        <thead>
            <tr><th>Program</th><th>Jadwal</th><th>Harga &amp; status</th></tr>
        </thead>
        <tbody>
            @foreach ($programs as $program)
                <tr>
                    <td>
                        {{ $program->title }}
                        <span class="sub">{{ $program->scheme_label }} · {{ $program->cat_label }}</span>
                        <span class="sub">{{ $program->id }} · {{ $program->jp }} JP · {{ $program->batches_count }} jadwal</span>
                    </td>
                    <td style="font-size:12px">
                        @if ($program->batches->isEmpty())
                            <span class="sub">Belum ada jadwal</span>
                        @endif
                    </td>
                    <td style="min-width:330px">
                        <form class="inline-form" method="POST" action="{{ route('admin.programs.update', ['id' => $program->id]) }}">
                            @csrf
                            @method('PATCH')
                            <label for="price-{{ $program->id }}" style="font-size:11px;margin:0">Harga</label>
                            <input id="price-{{ $program->id }}" type="number" name="price" value="{{ $program->price }}" min="0" style="width:110px">
                            <label for="fu-{{ $program->id }}" style="font-size:11px;margin:0">Uji</label>
                            <input id="fu-{{ $program->id }}" type="number" name="fee_uji" value="{{ $program->fee_uji }}" min="0" style="width:100px">
                            <label for="fl-{{ $program->id }}" style="font-size:11px;margin:0">Latih</label>
                            <input id="fl-{{ $program->id }}" type="number" name="fee_latih" value="{{ $program->fee_latih }}" min="0" style="width:100px">
                            <label class="check" style="font-size:11px;margin:0">
                                <input type="checkbox" name="active" value="1" @checked($program->active)> aktif
                            </label>
                            <button class="btn btn--sm" type="submit">Simpan</button>
                        </form>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
