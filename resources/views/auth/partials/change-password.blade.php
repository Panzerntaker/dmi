{{--
    Panel ganti kata sandi mandiri untuk portal akun.

    Di-include dari resources/views/auth/account.blade.php lewat
    `@includeIf('auth.partials.change-password')`. Variabel `$user` tersedia
    dari AuthController::portal().
--}}
<div class="panel" id="ubah-kata-sandi" style="margin-bottom:18px">
    @if (! empty($user->must_change_password))
        <div class="alert alert--error" role="alert" style="margin-bottom:12px">
            <strong>Wajib ganti kata sandi</strong>
            <p style="margin:4px 0 0">
                Anda masih memakai kata sandi sementara dari admin. Ganti kata sandi sekarang
                sebelum melanjutkan ke halaman lain.
            </p>
        </div>
    @endif

    <h3 class="mono" style="color:var(--ink-muted);margin-bottom:6px">Ubah Kata Sandi</h3>
    <p style="font-size:13px;color:var(--ink-soft);margin-bottom:12px;max-width:60ch">
        Gunakan minimal 10 karakter dengan kombinasi huruf dan angka. Sesi di perangkat lain
        dan token API lama akan dicabut setelah kata sandi diganti.
    </p>

    <form method="POST" action="{{ route('account.password') }}" style="display:grid;gap:12px;max-width:420px">
        @csrf
        @method('PATCH')

        <div class="field">
            <label for="changePasswordCurrent">Kata sandi saat ini</label>
            <input
                id="changePasswordCurrent"
                name="current_password"
                type="password"
                required
                maxlength="200"
                autocomplete="current-password"
                placeholder="Masukkan kata sandi saat ini"
            >
        </div>

        <div class="field">
            <label for="changePasswordNew">
                Kata sandi baru
                <span style="font-weight:400;color:var(--ink-muted)">(min. 10 karakter, huruf &amp; angka)</span>
            </label>
            <input
                id="changePasswordNew"
                name="password"
                type="password"
                required
                minlength="10"
                maxlength="200"
                autocomplete="new-password"
                placeholder="Minimal 10 karakter, kombinasi huruf dan angka"
            >
        </div>

        <div class="field">
            <label for="changePasswordConfirm">Konfirmasi kata sandi baru</label>
            <input
                id="changePasswordConfirm"
                name="password_confirmation"
                type="password"
                required
                minlength="10"
                maxlength="200"
                autocomplete="new-password"
                placeholder="Ulangi kata sandi baru"
            >
        </div>

        <div>
            <button class="btn btn--accent" type="submit">Simpan Kata Sandi</button>
        </div>
    </form>
</div>
