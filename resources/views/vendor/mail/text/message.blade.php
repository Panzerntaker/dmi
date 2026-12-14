@php
    $brandName = (string) config('dmi.name', config('app.name', 'PT. Dharma Masagi Indonesia'));
    $contactEmail = (string) config('dmi.contact.email', 'dharmamasagi@gmail.com');
    $appUrl = (string) config('app.url', '');
    $headerUrl = \App\Support\PasswordResetAvailability::isPublicUrl($appUrl) ? $appUrl : '';
@endphp
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
@if ($headerUrl !== '')
<x-mail::header :url="$headerUrl">
{{ $brandName }}
</x-mail::header>
@else
{{ $brandName }}
@endif
</x-slot:header>

{{-- Body --}}
{{ $slot }}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{{ $subcopy }}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $brandName }}. Hak cipta dilindungi.
Pertanyaan? Hubungi admisi kami di {{ $contactEmail }}.
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
