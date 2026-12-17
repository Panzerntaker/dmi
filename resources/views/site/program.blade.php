@extends('layouts.site')

@section('title', $program->title.' · PT Dharma Masagi Indonesia')
@section('description', \Illuminate\Support\Str::limit($program->outcome, 150))

@section('og_type', 'article')

@section('ldjson')
@php
    $ldProvider = [
        '@type' => 'Organization',
        'name' => config('dmi.name'),
        'url' => rtrim((string) config('app.url'), '/').'/',
    ];
    $ldCourse = [
        '@context' => 'https://schema.org',
        '@type' => 'Course',
        'name' => $program->title,
        'description' => \Illuminate\Support\Str::limit($program->outcome, 300),
        'provider' => $ldProvider,
        'educationalCredentialAwarded' => $program->scheme_label,
        'inLanguage' => 'id-ID',
    ];
    $ldJson = json_encode($ldCourse, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
@endphp
@if($ldJson !== false)
<script type="application/ld+json" nonce="@cspNonce">{!! $ldJson !!}</script>
@endif
@endsection

@section('content')
<section class="section section--plain">
    <div class="wrap">
        <p class="mono" style="margin-bottom:14px">
            <a href="{{ route('katalog') }}">Katalog</a> / {{ $program->cat_label }} / {{ $program->title }}
        </p>

        <div class="contact-grid" style="align-items:start;gap:32px">
            <div>
                <span class="chip {{ $program->scheme === 'bnsp' ? 'chip--accent' : '' }}">{{ $program->scheme_label }}</span>
                <h1 style="font-size:clamp(26px,3.4vw,38px);margin-top:14px">{{ $program->title }}</h1>
                <p style="font-family:var(--font-mono);font-size:12px;color:var(--ink-muted);margin-top:8px">{{ $program->scheme_code }}</p>

                <p style="margin-top:18px;font-size:15px;color:var(--ink-soft)">{{ $program->outcome }}</p>

                <div class="meta-strip" style="margin-top:22px">
                    <span>Durasi <b>{{ $program->jp }} JP</b></span>
                    <span>Kelompok unit <b>{{ $program->unit_group ?: '—' }}</b></span>
                    <span>Kode registrasi <b>{{ $program->reg_code }}</b></span>
                </div>

                <h3 style="font-size:18px;margin-top:28px">Untuk siapa</h3>
                <p style="font-size:14px;color:var(--ink-soft);margin-top:8px">{{ $program->audience }}</p>

                <h3 style="font-size:18px;margin-top:24px">Persyaratan</h3>
                <ul class="detail-list u-mt-10" >
                    @forelse (($program->requirements_json ?? []) as $requirement)
                        <li><span>{{ $requirement }}</span></li>
                    @empty
                        <li><span>Daftar persyaratan sedang diperbarui oleh admisi TUK.</span></li>
                    @endforelse
                </ul>

                <h3 style="font-size:18px;margin-top:24px">Unit kompetensi ({{ count($program->units_json ?? []) }})</h3>
                @if (!empty($program->units_json))
                <div class="table-wrap u-mt-10" >
                    <table class="data">
                        <thead>
                            <tr><th>Kode unit</th><th>Judul unit</th><th>Jenis</th></tr>
                        </thead>
                        <tbody>
                            @foreach (($program->units_json ?? []) as $unit)
                                <tr>
                                    <td style="font-family:var(--font-mono);font-size:11px">{{ $unit['code'] ?? '' }}</td>
                                    <td>{{ $unit['title'] ?? '' }}</td>
                                    <td><span class="badge">{{ $unit['type'] ?? 'Unit' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @else
                    <p style="font-size:14px;color:var(--ink-soft);margin-top:10px">Daftar unit kompetensi SKKNI sedang diperbarui oleh admisi TUK. Hubungi admisi bila membutuhkan rincian skema.</p>
                @endif

                <h3 style="font-size:18px;margin-top:28px">Kurikulum</h3>
                <div style="display:grid;gap:14px;margin-top:12px">
                    @forelse (($program->curriculum_json ?? []) as $session)
                        <div class="panel">
                            <span class="mono">{{ $session['day'] ?? 'Sesi' }}</span>
                            <ul class="detail-list u-mt-10" >
                                @foreach (($session['items'] ?? []) as $item)
                                    <li><span>{{ $item }}</span></li>
                                @endforeach
                            </ul>
                        </div>
                    @empty
                        <p style="font-size:14px;color:var(--ink-soft)">Kurikulum sesi sedang disusun oleh admisi TUK.</p>
                    @endforelse
                </div>

                <h3 style="font-size:18px;margin-top:28px">Metode pelaksanaan</h3>
                <p style="font-size:14px;color:var(--ink-soft);margin-top:8px">{{ $program->delivery }}</p>
            </div>

            <aside style="display:grid;gap:16px;position:sticky;top:88px">
                <div class="panel panel--accent">
                    <span class="mono">biaya pendaftaran</span>
                    <p style="font-family:var(--font-display);font-size:32px;font-weight:800;margin-top:6px">
                        Rp {{ number_format($totalPrice, 0, ',', '.') }}
                    </p>
                    @if ($program->fee_uji > 0 || $program->fee_latih > 0)
                        <p style="font-size:12px;color:var(--ink-muted);margin-top:4px">
                            Uji Rp {{ number_format($program->fee_uji, 0, ',', '.') }} ·
                            Pelatihan Rp {{ number_format($program->fee_latih, 0, ',', '.') }}
                        </p>
                    @endif
                </div>

                <div class="panel">
                    <span class="mono">jadwal tersedia</span>
                    @if ($program->batches->isEmpty())
                        <p style="font-size:14px;margin-top:8px;color:var(--ink-soft)">Jadwal menyusul. Hubungi admisi untuk penjadwalan.</p>
                    @else
                        <ul style="list-style:none;padding:0;margin:10px 0 0;display:grid;gap:10px">
                            @foreach ($program->batches as $batch)
                                <li style="border-bottom:1px solid var(--line);padding-bottom:8px">
                                    <strong style="font-size:14px">{{ $batch->label }}</strong>@if ($batch->isFinished())<span class="mono" style="font-size:10.5px;color:var(--ink-muted)"> · sudah selesai</span>@endif<br>
                                    <span style="font-size:12px;color:var(--ink-muted)">{{ $batch->mode }} · {{ $batch->place }} · sisa {{ $batch->seats }} kursi</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                @php
                    // Jadwal default = batch terbuka PERTAMA. Sebelumnya opsi
                    // indeks 0 selalu terpilih, padahal di semua program seed
                    // batch 0 sudah selesai — formulir menawarkan jadwal yang
                    // pasti ditolak server.
                    $openBatchIndex = $program->batches->search(fn ($b) => ! $b->isFinished());
                    $openBatchIndex = $openBatchIndex === false ? null : (int) $openBatchIndex;
                    $selectedBatchIndex = (string) old('batchIndex', $openBatchIndex ?? 0);
                    $allBatchesFinished = $openBatchIndex === null && $program->batches->isNotEmpty();
                @endphp

                <div class="panel" id="daftar">
                    <h3 style="font-size:18px">Formulir pendaftaran</h3>
                    <p style="font-size:13px;color:var(--ink-soft);margin:6px 0 16px">
                        Kode pendaftaran diterbitkan langsung setelah formulir dikirim. Admisi menghubungi Anda pada hari kerja.
                    </p>

                    @include('partials.flash')

                    @guest
                        {{-- Wave-26: pendaftaran wajib akun — tamu melihat CTA, bukan form. --}}
                        <p style="font-size:14px;line-height:1.6;margin:0 0 14px">
                            Pendaftaran program membutuhkan akun. Masuk dengan akun Anda, atau buat akun
                            terlebih dahulu — formulir akan memakai email akun Anda secara otomatis.
                        </p>
                        <div style="display:flex;gap:10px;flex-wrap:wrap">
                            <a class="btn btn--ghost" href="{{ route('register') }}">Buat Akun</a>
                            <a class="btn btn--accent" href="{{ route('login') }}">Masuk</a>
                        </div>
                    @endguest

                    @auth
                    <form method="POST" action="{{ route('daftar.store') }}">
                        @csrf
                        <input type="hidden" name="programId" value="{{ $program->id }}">

                        <div class="field">
                            <label for="regBatch">Jadwal</label>
                            <select id="regBatch" name="batchIndex">
                                @forelse ($program->batches as $i => $batch)
                                    @php $finished = $batch->isFinished(); @endphp
                                    <option value="{{ $i }}" @selected($selectedBatchIndex === (string) $i) @disabled($finished)>
                                        {{ $batch->label }} — {{ $batch->place }}@if ($finished) (sudah selesai)@endif
                                    </option>
                                @empty
                                    <option value="0">Jadwal menyusul</option>
                                @endforelse
                            </select>
                            @if ($allBatchesFinished)
                                <p style="font-size:12.5px;color:var(--ink-soft);margin-top:6px">
                                    Semua jadwal pada program ini sudah selesai. Hubungi admisi untuk jadwal berikutnya.
                                </p>
                            @endif
                        </div>

                        <div class="field">
                            <label for="regName">Nama lengkap *</label>
                            <input id="regName" name="name" type="text" required minlength="3" maxlength="120" value="{{ old('name', auth()->user()?->display_name) }}">
                        </div>

                        <div class="field">
                            <label for="regEmail">Email *</label>
                            <input id="regEmail" name="email" type="email" required maxlength="160" value="{{ auth()->user()?->email }}" readonly>
                        </div>

                        <div class="field">
                            <label for="regPhone">Nomor WhatsApp *</label>
                            <input id="regPhone" name="phone" type="tel" required minlength="8" maxlength="20" value="{{ old('phone') }}" placeholder="08xxxxxxxxxx">
                        </div>

                        <div class="field">
                            <label for="regAffiliation">Afiliasi *</label>
                            <select id="regAffiliation" name="affiliation" required>
                                @foreach ($affiliations as $affiliation)
                                    <option value="{{ $affiliation }}" @selected(old('affiliation') === $affiliation)>{{ $affiliation }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label class="check">
                                <input type="checkbox" name="consent" value="1" @checked(old('consent'))>
                                <span>Saya menyetujui data ini diproses untuk keperluan pendaftaran dan penerbitan sertifikat.</span>
                            </label>
                            <p class="legal-note">Sesuai <a href="{{ route('privasi') }}" target="_blank" rel="noopener noreferrer">Kebijakan Privasi</a> dan <a href="{{ route('ketentuan') }}" target="_blank" rel="noopener noreferrer">Syarat &amp; Ketentuan</a> kami.</p>
                        </div>

                        @if (!empty($regCaptcha) && ($regCaptcha['mode'] ?? '') === 'pow')
                            <div class="field" data-reg-pow-box data-reg-pow-mode="pow"
                                 data-reg-pow-challenge="{{ $regCaptcha['challenge'] }}"
                                 data-reg-pow-difficulty="{{ $regCaptcha['difficulty'] }}">
                                <label data-reg-pow-prompt>{{ $regCaptcha['prompt'] }}</label>
                                <span data-reg-pow-status style="display:block;font-size:12px;color:var(--ink-muted)">Menghitung verifikasi…</span>
                                <button type="button" class="btn btn--ghost" data-reg-pow-refresh style="margin-top:8px">Muat ulang CAPTCHA</button>
                                <input type="hidden" name="_challenge_token" value="{{ $regCaptcha['token'] }}">
                                <input type="hidden" name="_challenge_answer" value="" data-reg-pow-answer>
                            </div>
                        @elseif (!empty($regCaptcha) && ($regCaptcha['mode'] ?? '') === 'turnstile')
                            <div class="field" data-reg-pow-box data-reg-pow-mode="turnstile">
                                <span data-reg-pow-status style="display:block;font-size:12px;color:var(--ink-muted)">Menunggu verifikasi keamanan…</span>
                                <button type="button" class="btn btn--ghost" data-reg-pow-refresh style="margin-top:8px">Muat ulang CAPTCHA</button>
                                <div class="cf-turnstile" data-sitekey="{{ $regCaptcha['siteKey'] }}" data-theme="auto"></div>
                                <script nonce="@cspNonce" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                            </div>
                        @endif
                        @error('_challenge')<p data-reg-pow-error style="color:var(--danger, #b42318);font-size:13px">{{ $message }}</p>@enderror

                        <button class="btn btn--accent" type="submit" style="width:100%" @disabled($allBatchesFinished)>Kirim pendaftaran</button>
                    </form>
                    @endauth
                </div>
            </aside>
        </div>
    </div>
</section>
@endsection

@push('scripts')
    <script src="{{ asset('js/pow-solver.js') }}?v={{ filemtime(public_path('js/pow-solver.js')) }}" data-worker-v="{{ filemtime(public_path('js/pow-worker.js')) }}" defer></script>
    <script src="{{ asset('js/reg-pow-boot.js') }}?v={{ filemtime(public_path('js/reg-pow-boot.js')) }}" defer></script>
@endpush
