@extends('layouts.site')

@section('title', 'Portal Akun & Pendaftaran · PT Dharma Masagi Indonesia')

@section('robots', 'noindex, nofollow')

@section('content')
@php
    // Label status portal peserta (bukan status mentah berbahasa Inggris).
    $portalStatusLabels = [
        'pending' => 'Menunggu Pembayaran',
        'confirmed' => 'Dikonfirmasi',
        'paid' => 'Lunas / Terdaftar',
        'cancelled' => 'Dibatalkan',
        'expired' => 'Kedaluwarsa',
    ];
    // HOLDING_STATUSES mencakup pending + confirmed; backend hanya menolak `paid`.
    $portalActionStatuses = ['pending', 'confirmed'];
@endphp
<section class="section section--plain">
    <div class="wrap" style="max-width:760px">
        <div class="section__head" style="margin-bottom:24px;padding-bottom:18px">
            <div>
                <span class="mono">portal peserta &middot; {{ config('dmi.short') }}</span>
                <h2 style="font-size:26px">Portal Akun &amp; Pendaftaran</h2>
                <p style="font-size:13.5px;margin-top:4px">
                    Kelola riwayat pendaftaran pelatihan dan akses admisi {{ config('dmi.tuk') }}.
                </p>
            </div>
        </div>

        @include('partials.flash')

        <div class="panel" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px;margin-bottom:18px">
            <div class="u-min-w-0">
                <div style="font-family:var(--font-display);font-size:17px;font-weight:700;color:var(--ink)">
                    {{ $user->display_name ?: $user->email }}
                </div>
                <div style="font-size:13px;color:var(--ink-muted)">{{ $user->email }}</div>
                <div class="mono" style="margin-top:6px;font-size:12px">
                    {{ $isAdmin ? 'Administrator '.config('dmi.tuk') : ($user->hasVerifiedEmail() ? 'Akun Peserta Terverifikasi' : 'Akun Peserta · Email Belum Terverifikasi') }}
                </div>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                @if ($isAdmin)
                    <a class="btn" href="{{ route('admin.dashboard') }}">Buka Panel Admin TUK</a>
                @endif
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn--ghost" type="submit">Keluar</button>
                </form>
            </div>
        </div>

        @includeIf('auth.partials.change-password')

        <div class="panel" style="margin-bottom:18px">
            <h3 class="mono" style="color:var(--ink-muted);margin-bottom:6px">Tautkan Pendaftaran Tamu</h3>
            <p style="font-size:13px;color:var(--ink-soft);margin-bottom:12px;max-width:60ch">
                Dulu mendaftar tanpa akun? Masukkan kode pendaftaran yang Anda terima saat itu
                (contoh: <code style="font-family:var(--font-mono)">DMI-REG-202612-AD-1233</code>)
                untuk menautkannya ke akun ini.
            </p>
            <form method="POST" action="{{ route('account.link') }}" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">
                @csrf
                <div style="flex:1 1 240px;min-width:200px">
                    <label for="linkRegCode" style="display:block;font-size:12px;font-weight:600;color:var(--ink-soft);margin-bottom:4px">Kode pendaftaran</label>
                    <input id="linkRegCode" name="regCode" type="text" required maxlength="64" autocomplete="off"
                           value="{{ old('regCode') }}" placeholder="DMI-REG-202612-AD-1233"
                           style="width:100%;height:40px;padding:0 12px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink)">
                </div>
                <button class="btn btn--accent" type="submit">Tautkan</button>
            </form>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
            <h3 class="mono" style="color:var(--ink-muted)">Riwayat Pendaftaran Saya ({{ $registrations->total() }})</h3>
            <a href="{{ route('home') }}#katalog" style="font-size:12.5px;font-weight:600;color:var(--accent-strong)">+ Daftar skema lain</a>
        </div>

        @if ($registrations->isEmpty())
            <div class="empty">
                <p style="font-weight:600;color:var(--ink)">Belum ada pendaftaran tertaut</p>
                <p style="font-size:13.5px;color:var(--ink-soft);max-width:44ch;margin:6px auto 16px">
                    Belum ada pendaftaran yang tertaut dengan akun ini. Pilih skema pada katalog untuk mendaftar.
                </p>
                <a class="btn btn--accent" href="{{ route('home') }}#katalog">Jelajahi Katalog</a>
            </div>
        @else
            <div style="display:grid;gap:12px">
                @foreach ($registrations as $reg)
                    <article class="panel panel--sm u-grid-8" >
                        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">
                            <code style="font-family:var(--font-mono);font-size:12.5px;font-weight:700;color:var(--accent-strong)">{{ $reg->reg_code }}</code>
                            <span class="badge badge--{{ $reg->status }}">{{ $portalStatusLabels[$reg->status] ?? 'Status Tidak Dikenal' }}</span>
                        </div>
                        <div style="font-family:var(--font-display);font-size:16px;font-weight:600;color:var(--ink)">
                            {{ $reg->program_title }}
                        </div>
                        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;font-size:12.5px;color:var(--ink-muted)">
                            <span>{{ $reg->batch_label }} &middot; {{ $reg->batch_place }}</span>
                            <strong class="tabular" style="color:var(--ink)">Rp {{ number_format((int) $reg->total_price, 0, ',', '.') }}</strong>
                        </div>
                        {{-- `admin_note` sengaja TIDAK dirender di sini. API sudah
                             punya tes test_member_never_receives_internal_admin_note
                             yang menjamin peserta tidak menerima memo internal
                             admisi; menampilkannya di portal web membatalkan
                             jaminan itu lewat pintu lain. --}}
                        @if (in_array($reg->status, $portalActionStatuses, true))
                            <div style="display:flex;flex-wrap:wrap;gap:8px;padding-top:4px">
                                <a href="{{ app(\App\Services\WhatsAppService::class)->buildRegistrationUrl($reg) }}"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="btn btn--ghost btn--sm">
                                    Kirim Ping ke WA Admisi
                                </a>
                                <form method="POST" action="{{ route('account.cancel', ['regCode' => $reg->reg_code]) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="btn btn--ghost btn--sm" style="color:var(--danger);border-color:color-mix(in srgb, var(--danger) 35%, transparent)">
                                        Batalkan pendaftaran
                                    </button>
                                </form>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
            @if ($registrations->hasPages())
                <div style="margin-top:16px">{{ $registrations->links() }}</div>
            @endif
        @endif

        <div class="panel" style="margin-top:24px;border-color:color-mix(in srgb, var(--danger) 30%, var(--line))">
            <h3 class="mono" style="color:var(--danger);margin-bottom:6px">Hapus Akun &amp; Data Pribadi (UU PDP)</h3>
            <p style="font-size:13px;color:var(--ink-soft);margin-bottom:12px;max-width:64ch;line-height:1.58">
                Sesuai Undang-Undang Pelindungan Data Pribadi, Anda dapat menghapus akun peserta secara permanen. Pendaftaran yang masih menunggu pembayaran otomatis dibatalkan dan kursinya dilepas kembali; riwayat pendaftaran lama akan dianonimkan.
            </p>
            @if ($isProtectedAdmin)
                <p style="font-size:13px;color:var(--ink-muted)">
                    Akun administrator aktif tidak dapat dihapus mandiri. Cabut hak akses administrator terlebih dahulu melalui panel akses admin.
                </p>
            @elseif ($paidCount > 0)
                <p style="font-size:13px;color:var(--ink-muted)">
                    Akun ini memiliki {{ $paidCount }} pendaftaran berstatus Lunas (<em>Enrolled</em>) yang tunduk pada kewajiban arsip pelatihan &amp; sertifikasi BNSP/LSP, sehingga tidak dapat dihapus mandiri. Hubungi admisi resmi kami bila membutuhkan peninjauan khusus.
                </p>
            @else
                <form method="POST" action="{{ route('account.destroy') }}" data-confirm="Hapus permanen akun Anda? Pendaftaran unpaid akan dibatalkan dan riwayat dianonimkan." style="display:grid;gap:12px;max-width:440px">
                    @csrf
                    @method('DELETE')
                    <div>
                        <label for="deleteAccountPassword" style="display:block;font-size:12px;font-weight:600;color:var(--ink-soft);margin-bottom:4px">Konfirmasi kata sandi saat ini</label>
                        <input id="deleteAccountPassword" name="current_password" type="password" required autocomplete="current-password"
                               placeholder="Masukkan kata sandi Anda"
                               style="width:100%;height:40px;padding:0 12px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink)">
                    </div>
                    <label class="check" style="align-items:flex-start;gap:8px;font-size:12.5px;color:var(--ink-soft)">
                        <input type="checkbox" name="confirm_delete" value="1" required>
                        <span>Saya memahami penghapusan akun bersifat permanen dan tidak dapat dibatalkan.</span>
                    </label>
                    <div>
                        <button type="submit" class="btn btn--ghost" style="color:var(--danger);border-color:color-mix(in srgb, var(--danger) 45%, transparent)">
                            Hapus Akun Saya Permanen
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </div>
</section>
@endsection
