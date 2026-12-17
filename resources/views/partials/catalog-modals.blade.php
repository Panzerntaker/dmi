@php
    $affiliations = \App\Models\Registration::AFFILIATIONS;
    $programsPayload = $programs->map(function ($p) {
        return [
            'id' => $p->id,
            'title' => $p->title,
            'scheme' => $p->scheme,
            'schemeLabel' => $p->scheme_label,
            'catLabel' => $p->cat_label,
            'unitGroup' => $p->unit_group,
            'jp' => (int) $p->jp,
            'price' => (int) $p->price,
            'feeUji' => (int) $p->fee_uji,
            'feeLatih' => (int) $p->fee_latih,
            'outcome' => $p->outcome,
            'audience' => $p->audience,
            'units' => $p->units_json ?? [],
            'curriculum' => $p->curriculum_json ?? [],
            'batches' => $p->batches->map(fn ($b) => [
                'label' => $b->label,
                'mode' => $b->mode,
                'place' => $b->place,
                'seats' => (int) $b->seats,
                // Tanpa penanda ini, drawer dan modal daftar tidak bisa tahu
                // jadwal mana yang sudah selesai dan selalu memilih indeks 0.
                'closed' => $b->isFinished(),
            ])->values()->all(),
            'url' => route('program', ['program' => $p->id], false),
        ];
    })->values();
@endphp

<script type="application/json" nonce="@cspNonce" id="dmi-programs-data">{!! $programsPayload->toJson(JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}</script>

<div id="syllabusDrawer" class="backdrop backdrop--drawer" role="dialog" aria-modal="true" aria-labelledby="drawerTitle">
    <div class="drawer">
        <div class="dialog__head">
            <div>
                <span class="mono" data-drawer-scheme style="display:block;margin-bottom:4px"></span>
                <h2 id="drawerTitle" data-drawer-title style="font-size:20px"></h2>
                <p data-drawer-sub style="font-size:12px;color:var(--ink-muted);margin-top:2px"></p>
            </div>
            <button type="button" class="dialog__close" data-close-drawer aria-label="Tutup detail silabus">
                <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>

        <div class="dialog__body">
            <div class="spec-grid-6" data-drawer-specs></div>

            <div>
                <h3 class="mono" style="color:var(--ink-muted);margin-bottom:6px">Ringkasan Capaian</h3>
                <p data-drawer-outcome style="color:var(--ink-strong);line-height:1.6"></p>
            </div>

            <div>
                <h3 class="mono" style="color:var(--ink-muted);margin-bottom:6px">Peserta yang Disasar</h3>
                <p data-drawer-audience style="color:var(--ink-strong);line-height:1.6"></p>
            </div>

            <div data-drawer-units></div>

            <div>
                <h3 class="mono" style="color:var(--ink-muted);margin-bottom:8px">Kurikulum (<span data-drawer-curr-count>0</span> sesi)</h3>
                <div data-drawer-curriculum style="display:grid;gap:10px"></div>
            </div>

            <div>
                <h3 class="mono" style="color:var(--ink-muted);margin-bottom:8px">Pilih Batch Pelaksanaan</h3>
                <div data-drawer-batches style="display:grid;gap:8px"></div>
                <p style="margin-top:10px;font-size:12px">
                    <a data-drawer-full-link href="#" style="color:var(--accent-strong);font-weight:600">Buka halaman detail penuh program →</a>
                </p>
            </div>
        </div>

        <div class="dialog__foot">
            <div>
                <div data-drawer-price class="tabular" style="font-size:18px;font-weight:700;color:var(--ink)"></div>
                <div data-drawer-price-note class="u-price-note"></div>
            </div>
            <button type="button" class="btn btn--accent btn--lg" data-drawer-register>
                Daftar Batch Ini
            </button>
        </div>
    </div>
</div>

<div id="registerModal" class="backdrop backdrop--modal" role="dialog" aria-modal="true" aria-labelledby="regModalTitle">
    <div class="modal-card">
        <div class="dialog__head">
            <div>
                <h2 id="regModalTitle" style="font-size:18px">Formulir Pendaftaran</h2>
                <p data-reg-subtitle style="font-size:12px;color:var(--ink-muted);margin-top:2px"></p>
            </div>
            <button type="button" class="dialog__close" data-close-reg aria-label="Tutup formulir pendaftaran">
                <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>

        @guest
            {{-- Wave-26: pendaftaran wajib akun — tamu melihat ajakan, bukan form. --}}
            <div class="dialog__body" style="gap:14px">
                <p style="margin:0;font-size:14px;line-height:1.6">
                    Pendaftaran program membutuhkan akun. Masuk dengan akun Anda, atau buat akun
                    terlebih dahulu — pendaftaran berikutnya memakai email akun Anda secara otomatis.
                </p>
                <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:10px;border-top:1px solid var(--line)">
                    <a class="btn btn--ghost" href="{{ route('register') }}">Buat Akun</a>
                    <a class="btn btn--accent" href="{{ route('login') }}">Masuk</a>
                </div>
            </div>
        @endguest

        @auth
        <form method="POST" action="{{ route('daftar.store') }}" class="dialog__body" style="gap:14px">
            @csrf
            <input type="hidden" name="programId" value="" data-reg-program-id>

            <div class="field" style="margin-bottom:0">
                <label for="modalBatch">Batch *</label>
                <select id="modalBatch" name="batchIndex" data-reg-batch></select>
            </div>

            <div class="field" style="margin-bottom:0">
                <label for="modalName">Nama lengkap *</label>
                <input id="modalName" name="name" type="text" required minlength="3" maxlength="120" value="{{ auth()->user()?->display_name }}" placeholder="Sesuai kartu identitas">
            </div>

            <div class="field-row">
                <div class="field" style="margin-bottom:0">
                    <label for="modalEmail">Email *</label>
                    <input id="modalEmail" name="email" type="email" required maxlength="160" value="{{ auth()->user()?->email }}" placeholder="nama@email.com" readonly>
                </div>
                <div class="field" style="margin-bottom:0">
                    <label for="modalPhone">Nomor WhatsApp *</label>
                    <input id="modalPhone" name="phone" type="tel" required minlength="8" maxlength="20" placeholder="08xxxxxxxxxx">
                </div>
            </div>

            <div class="field" style="margin-bottom:0">
                <label for="modalAffil">Afiliasi</label>
                <select id="modalAffil" name="affiliation" required>
                    @foreach ($affiliations as $affiliation)
                        <option value="{{ $affiliation }}" @selected($affiliation === 'Umum')>{{ $affiliation }}</option>
                    @endforeach
                </select>
            </div>

            <div class="curriculum-box tabular" data-reg-fees style="display:grid;gap:6px;font-size:13px"></div>

            @if (!empty($regCaptcha) && ($regCaptcha['mode'] ?? '') === 'pow')
                <div class="field" style="margin-bottom:0" data-reg-pow-box data-reg-pow-mode="pow"
                     data-reg-pow-challenge="{{ $regCaptcha['challenge'] }}"
                     data-reg-pow-difficulty="{{ $regCaptcha['difficulty'] }}">
                    <label data-reg-pow-prompt>{{ $regCaptcha['prompt'] }}</label>
                    <span data-reg-pow-status style="display:block;font-size:12px;color:var(--ink-muted)">Menghitung verifikasi…</span>
                    <button type="button" class="btn btn--ghost" data-reg-pow-refresh style="margin-top:8px">Muat ulang CAPTCHA</button>
                    <input type="hidden" name="_challenge_token" value="{{ $regCaptcha['token'] }}">
                    <input type="hidden" name="_challenge_answer" value="" data-reg-pow-answer>
                </div>
            @elseif (!empty($regCaptcha) && ($regCaptcha['mode'] ?? '') === 'turnstile')
                <div class="field" style="margin-bottom:0" data-reg-pow-box data-reg-pow-mode="turnstile">
                    <span data-reg-pow-status style="display:block;font-size:12px;color:var(--ink-muted)">Menunggu verifikasi keamanan…</span>
                    <button type="button" class="btn btn--ghost" data-reg-pow-refresh style="margin-top:8px">Muat ulang CAPTCHA</button>
                    <div class="cf-turnstile" data-sitekey="{{ $regCaptcha['siteKey'] }}" data-theme="auto"></div>
                    <script nonce="@cspNonce" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                </div>
            @endif
            @error('_challenge')<p data-reg-pow-error style="color:var(--danger, #b42318);font-size:13px">{{ $message }}</p>@enderror

            <label class="check">
                <input type="checkbox" name="consent" value="1" required>
                <span>Saya menyetujui data di atas digunakan untuk proses pendaftaran dan komunikasi terkait program ini.</span>
            </label>
            <p class="legal-note">Sesuai <a href="{{ route('privasi') }}" target="_blank" rel="noopener noreferrer">Kebijakan Privasi</a> dan <a href="{{ route('ketentuan') }}" target="_blank" rel="noopener noreferrer">Syarat &amp; Ketentuan</a> kami.</p>

            <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:10px;border-top:1px solid var(--line)">
                <button type="button" class="btn btn--ghost" data-close-reg>Batal</button>
                <button type="submit" class="btn btn--accent">Kirim Pendaftaran</button>
            </div>
        </form>
        @endauth
    </div>
</div>
