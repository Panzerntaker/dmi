@php($dmi ??= config('dmi'))
<div class="contact-stack">
    <div class="panel panel--sm contact-stack__card">
        <div>
            <h3 class="contact-card__title">
                <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--accent-strong)" aria-hidden="true"><path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/></svg>
                <span>Kantor Administrasi</span>
            </h3>
            <p style="font-size:13.5px;line-height:1.58;color:var(--ink);margin-bottom:6px">{{ $dmi['contact']['office'] }}</p>
            <p style="font-size:12.5px;color:var(--ink-muted)">{{ $dmi['contact']['office_note'] }}</p>
        </div>
        <a class="contact-card__link" href="{{ $dmi['contact']['office_maps'] }}" target="_blank" rel="noopener noreferrer">
            <span>Buka peta kantor</span>
            <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>
        </a>
    </div>

    <div class="panel panel--sm contact-stack__card">
        <div>
            <h3 class="contact-card__title">
                <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--accent-strong)" aria-hidden="true"><path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/></svg>
                <span>Laboratorium Uji TUK</span>
            </h3>
            <p style="font-size:13.5px;line-height:1.58;color:var(--ink);margin-bottom:6px">{{ $dmi['contact']['lab'] }}</p>
            <p style="font-size:12.5px;color:var(--ink-muted)">{{ $dmi['contact']['lab_note'] }}</p>
        </div>
        <a class="contact-card__link" href="{{ $dmi['contact']['lab_maps'] }}" target="_blank" rel="noopener noreferrer">
            <span>Buka peta laboratorium</span>
            <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>
        </a>
    </div>

    <div class="panel panel--sm contact-stack__card">
        <div>
            <h3 class="contact-card__title">
                <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--accent-strong)" aria-hidden="true"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg>
                <span>Kontak Langsung</span>
            </h3>
            <div style="font-size:14px;font-weight:500;color:var(--ink);margin-bottom:8px">
                <a href="tel:{{ $dmi['contact']['whatsapp'] }}" style="display:block">{{ $dmi['contact']['whatsapp_label'] }}</a>
                <a href="mailto:{{ $dmi['contact']['email'] }}" style="display:block">{{ $dmi['contact']['email'] }}</a>
            </div>
            <p style="font-size:12.5px;color:var(--ink-muted)">WhatsApp aktif pada jam kerja. Sertakan nama program pada pesan pertama.</p>
        </div>
        <a class="contact-card__link" href="https://wa.me/{{ ltrim($dmi['contact']['whatsapp'], '+') }}" target="_blank" rel="noopener noreferrer">
            <span>Buka WhatsApp</span>
            <svg class="icon icon--xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>
        </a>
    </div>
</div>
