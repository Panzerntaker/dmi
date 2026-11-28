@php
    /** @var \App\Models\Program $program */
    $price = (int) $program->price;
@endphp
<article class="program">
    <div class="program__top">
        <span class="chip {{ $program->scheme === 'bnsp' ? 'chip--accent' : '' }}">{{ $program->scheme_label }}</span>
        <span class="mono">{{ $program->jp }} JP</span>
    </div>
    <h3><a href="{{ route('program', ['program' => $program->id]) }}">{{ $program->title }}</a></h3>
    <p class="program__scheme">{{ $program->scheme_code }}</p>
    <p style="font-size:13px;color:var(--ink-soft)">{{ \Illuminate\Support\Str::limit($program->outcome, 130) }}</p>
    <div class="program__meta">
        <span>Biaya <b>Rp {{ number_format($price, 0, ',', '.') }}</b></span>
        @if ($program->batches->isNotEmpty())
            <span>{{ $program->batches->count() }} jadwal</span>
        @endif
    </div>
    <a class="program__link" href="{{ route('program', ['program' => $program->id]) }}">Detail &amp; daftar →</a>
</article>
