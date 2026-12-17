@php
    $dmi ??= config('dmi');
    $topics = $topics ?? $dmi['inquiry_topics'];
@endphp
@inject('contactToken', 'App\Support\ContactFormToken')
<div class="panel contact-form-panel" id="formulir-admisi">
    <h3 class="mono" style="margin-bottom:6px">Formulir Pesan Admisi</h3>
    <p style="font-size:13px;color:var(--ink-soft);margin-bottom:20px">
        Jelaskan kebutuhan Anda. Pesan langsung tersimpan pada panel admisi {{ $dmi['short'] }} dan ditindaklanjuti pada hari kerja.
    </p>

    @include('partials.flash')

    <form method="POST" action="{{ route('kontak.store') }}" class="contact-form">
        @csrf
        <input type="hidden" name="{{ \App\Support\ContactFormToken::INPUT }}" value="{{ $contactToken->issue() }}">
        <div aria-hidden="true" style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);">
            <label for="cfWebsite">Website</label>
            <input id="cfWebsite" name="{{ \App\Support\ContactFormToken::HONEYPOT }}" type="text" aria-hidden="true" tabindex="-1" autocomplete="off" value="">
        </div>
        <div class="field-row">
            <div class="field">
                <label for="cfName">Nama lengkap *</label>
                <input id="cfName" name="name" type="text" required minlength="2" maxlength="120" value="{{ old('name') }}" placeholder="Nama Anda atau instansi">
            </div>
            <div class="field">
                <label for="cfEmail">Email *</label>
                <input id="cfEmail" name="email" type="email" required maxlength="160" value="{{ old('email') }}" placeholder="nama@email.com">
            </div>
        </div>
        <div class="field">
            <label for="cfTopic">Kebutuhan *</label>
            <select id="cfTopic" name="topic" required aria-required="true">
                <option value="" disabled @selected(old('topic') === null || old('topic') === '')>Pilih layanan</option>
                @foreach ($topics as $topic)
                    <option value="{{ $topic }}" @selected(old('topic') === $topic)>{{ $topic }}</option>
                @endforeach
            </select>
        </div>
        <div class="field field--grow">
            <label for="cfMessage">Pesan *</label>
            <textarea id="cfMessage" name="message" required minlength="10" maxlength="5000" rows="6">{{ old('message', $dmi['default_inquiry_template']) }}</textarea>
        </div>
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:14px">
            <button class="btn btn--accent btn--lg" type="submit">
                <svg class="icon icon--sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/></svg>
                <span>Kirim</span>
            </button>
        </div>
    </form>
</div>
