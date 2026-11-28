@php
    $dmi = config('dmi');
    $topics = $topics ?? $dmi['inquiry_topics'];
@endphp
<div class="panel" id="formulir-admisi">
    <h3 style="font-size:19px;margin-bottom:6px">Formulir pesan admisi</h3>
    <p style="font-size:13px;color:var(--ink-soft);margin-bottom:18px">
        Jelaskan kebutuhan Anda. Pesan langsung tersimpan pada panel admisi {{ $dmi['tuk'] }} dan ditindaklanjuti pada hari kerja.
    </p>

    @include('partials.flash')

    <form method="POST" action="{{ route('kontak.store') }}">
        @csrf
        <div class="field-row">
            <div class="field">
                <label for="cfName">Nama lengkap *</label>
                <input id="cfName" name="name" type="text" required minlength="2" maxlength="120" value="{{ old('name') }}">
            </div>
            <div class="field">
                <label for="cfEmail">Email *</label>
                <input id="cfEmail" name="email" type="email" required maxlength="160" value="{{ old('email') }}">
            </div>
        </div>
        <div class="field">
            <label for="cfTopic">Kebutuhan (opsional)</label>
            <select id="cfTopic" name="topic">
                <option value="">Pilih layanan</option>
                @foreach ($topics as $topic)
                    <option value="{{ $topic }}" @selected(old('topic') === $topic)>{{ $topic }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="cfMessage">Pesan *</label>
            <textarea id="cfMessage" name="message" required minlength="10" maxlength="5000">{{ old('message') }}</textarea>
        </div>
        <button class="btn" type="submit">Kirim pesan</button>
        <p class="hint">atau langsung ke WhatsApp {{ $dmi['contact']['whatsapp_label'] }}</p>
    </form>
</div>
