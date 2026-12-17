@php
    $isLengthAware = $paginator instanceof \Illuminate\Pagination\LengthAwarePaginator;
@endphp

@if ($paginator->hasPages())
    <nav class="dmi-pagination" role="navigation" aria-label="Navigasi halaman">
        <div class="dmi-pagination__info">
            @if ($isLengthAware && $paginator->total() > 0)
                Menampilkan {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} dari {{ $paginator->total() }} hasil
            @elseif ($isLengthAware)
                0 hasil
            @else
                Halaman {{ $paginator->currentPage() }}
            @endif
        </div>

        <div class="dmi-pagination__links">
            @if ($paginator->onFirstPage())
                <span class="dmi-pagination__item dmi-pagination__item--disabled" aria-disabled="true">‹ Sebelumnya</span>
            @else
                <a class="dmi-pagination__item dmi-pagination__item--btn" href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="Halaman sebelumnya">‹ Sebelumnya</a>
            @endif

            @if ($isLengthAware && isset($elements))
                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span class="dmi-pagination__item dmi-pagination__item--ellipsis" aria-hidden="true">{{ $element }}</span>
                    @endif

                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span class="dmi-pagination__item dmi-pagination__item--active" aria-current="page">{{ $page }}</span>
                            @else
                                <a class="dmi-pagination__item dmi-pagination__item--btn" href="{{ $url }}" aria-label="Halaman {{ $page }}">{{ $page }}</a>
                            @endif
                        @endforeach
                    @endif
                @endforeach
            @else
                <span class="dmi-pagination__item dmi-pagination__item--active" aria-current="page">{{ $paginator->currentPage() }}</span>
            @endif

            @if ($paginator->hasMorePages())
                <a class="dmi-pagination__item dmi-pagination__item--btn" href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="Halaman berikutnya">Berikutnya ›</a>
            @else
                <span class="dmi-pagination__item dmi-pagination__item--disabled" aria-disabled="true">Berikutnya ›</span>
            @endif
        </div>
    </nav>
@endif
