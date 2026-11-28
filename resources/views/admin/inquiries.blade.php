@extends('admin.layout')

@section('title', 'Pesan Admisi')

@section('content')
<div class="admin-head">
    <div>
        <span class="mono">pesan admisi</span>
        <h1>Kotak masuk formulir kontak</h1>
    </div>
    <form class="inline-form" method="GET" action="{{ route('admin.inquiries') }}">
        <select name="status">
            <option value="">Semua status</option>
            @foreach ($statuses as $s)
                <option value="{{ $s }}" @selected($status === $s)>{{ $s }}</option>
            @endforeach
        </select>
        <button class="btn btn--sm" type="submit">Filter</button>
    </form>
</div>

@forelse ($inquiries as $inquiry)
    <article class="panel" style="margin-bottom:12px">
        <div style="display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap;align-items:flex-start">
            <div>
                <strong>{{ $inquiry->full_name }}</strong>
                <p class="mono" style="margin-top:2px">{{ $inquiry->email }} · {{ $inquiry->created_at?->format('d/m/Y H:i') }}</p>
            </div>
            <span class="badge badge--{{ $inquiry->status }}">{{ $inquiry->status }}</span>
        </div>
        @if ($inquiry->topic)
            <p class="mono" style="margin-top:10px">topik: {{ $inquiry->topic }}</p>
        @endif
        <p style="margin-top:10px;font-size:14px;color:var(--ink-soft);white-space:pre-line">{{ $inquiry->message }}</p>
        <form class="inline-form" method="POST" action="{{ route('admin.inquiries.update', ['id' => $inquiry->id]) }}" style="margin-top:12px">
            @csrf
            @method('PATCH')
            <select name="status" aria-label="Status pesan">
                @foreach ($statuses as $s)
                    <option value="{{ $s }}" @selected($inquiry->status === $s)>{{ $s }}</option>
                @endforeach
            </select>
            <button class="btn btn--sm" type="submit">Perbarui</button>
            <a class="btn btn--ghost btn--sm" href="mailto:{{ $inquiry->email }}?subject=Balasan%20TUK-2121-067">Balas email</a>
        </form>
    </article>
@empty
    <div class="empty">Belum ada pesan pada filter ini.</div>
@endforelse

{{ $inquiries->links('partials.pagination') }}
@endsection
