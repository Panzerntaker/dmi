@php
    /** @var \App\Models\Program $program */
    $index = $index ?? 1;
    $batches = $program->batches ?? collect();
    $nextBatch = $batches->first(fn ($b) => ! $b->isFinished()) ?? $batches->first();
    $nextFinished = $nextBatch !== null && $nextBatch->isFinished();
    $lowSeats = $nextBatch !== null && ! $nextFinished && (int) $nextBatch->seats <= 5;
    $searchText = strtolower(implode(' ', [
        $program->title,
        $program->scheme_code,
        $program->cat_label,
        $program->unit_group,
        $program->outcome,
        collect($program->units_json ?? [])->pluck('code')->implode(' '),
    ]));
@endphp
<article
    class="program"
    data-program-card
    data-id="{{ $program->id }}"
    data-scheme="{{ $program->scheme }}"
    data-cat="{{ $program->cat }}"
    data-search="{{ $searchText }}"
>
    <div class="program__top">
        <span class="program__scheme-tag {{ $program->scheme === 'bnsp' ? 'program__scheme-tag--bnsp' : '' }}">
            {{ $program->scheme === 'bnsp' ? 'Sertifikasi BNSP · SKKNI' : 'Pelatihan Mandiri · Non-BNSP' }}
        </span>
        <span class="program__index">{{ str_pad((string) $index, 2, '0', STR_PAD_LEFT) }}</span>
    </div>

    <h3><a href="{{ route('program', ['program' => $program->id]) }}">{{ $program->title }}</a></h3>
    <p class="program__sub">
        {{ $program->cat_label }} &middot;
        @if ($program->scheme === 'bnsp')
            {{ $program->unit_group }} &middot; {{ $program->jp }} JP &middot; {{ count($program->units_json ?? []) }} unit
        @else
            Workshop &middot; {{ $program->jp }} JP &middot; {{ count($program->curriculum_json ?? []) }} sesi
        @endif
    </p>

    <div class="program__bottom">
        @if ($nextBatch !== null)
            <div class="program__batch">
                <div>
                    <span class="program__batch-k">Batch terdekat</span>
                    <span class="program__batch-v">{{ $nextBatch->label }}</span>
                    <span class="program__batch-place">{{ $nextBatch->place }}</span>
                </div>
                <div>
                    <span class="program__batch-k">Kuota kursi</span>
                    <span class="program__batch-v tabular {{ $nextFinished ? '' : ($lowSeats ? 'program__batch-v--warn' : 'program__batch-v--ok') }}">
                        {{ $nextFinished ? 'Jadwal selesai' : ((int) $nextBatch->seats > 0 ? 'Tersisa '.$nextBatch->seats.' kursi' : 'Penuh') }}
                    </span>
                    <span class="program__batch-place">
                        {{ $program->scheme === 'bnsp' ? 'Online + Uji TUK' : 'Online live' }}
                    </span>
                </div>
            </div>
        @endif

        <div class="program__foot">
            <div>
                <span class="program__price tabular">Rp {{ number_format((int) $program->price, 0, ',', '.') }}</span>
                <span class="program__per">per peserta</span>
            </div>
            @if (! empty($liveDrawer))
                <button type="button" class="btn btn--soft btn--sm" data-open-syllabus="{{ $program->id }}">
                    Lihat Silabus
                </button>
            @else
                <a class="btn btn--soft btn--sm" href="{{ route('program', ['program' => $program->id]) }}">
                    Lihat Silabus
                </a>
            @endif
        </div>
    </div>
</article>
