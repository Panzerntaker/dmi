<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sesi web diikat ke hash kata sandi akun — versi sendiri, bukan
 * `Illuminate\Session\Middleware\AuthenticateSession` bawaan.
 *
 * Kenapa tidak memakai bawaan: middleware itu membandingkan hash di sesi
 * dengan hash user TANPA menyimpan milik siapa hash itu. Akibatnya, satu sesi
 * yang berpindah user (skenario tes `actingAs`, tetapi juga mungkin terjadi
 * nyata saat sesi dipakai ulang) langsung dianggap "kata sandi berubah" dan
 * pengguna baru dipaksa keluar. Yang kita inginkan hanya satu hal: kata sandi
 * berganti -> sesi lama mati.
 *
 * Jadi hash disimpan bersama uid pemiliknya:
 *   - belum ada hash, atau uid-nya beda  -> sesi baru untuk user ini, simpan
 *     hash sekarang (bukan logout);
 *   - uid sama tetapi hash beda          -> kata sandi akun ini sudah berganti,
 *     sesi lama tidak boleh dipakai lagi.
 *
 * Cookie remember-me juga diperiksa: cookie yang dibuat sebelum kata sandi
 * berganti membawa hash lama, jadi tidak boleh menghidupkan sesi baru.
 */
class BindSessionToPassword
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || $request->user() === null || ! $request->user()->getAuthPassword()) {
            return $next($request);
        }

        $guard = $this->auth->guard();

        // remember-me: hash di cookie harus cocok dengan kata sandi sekarang.
        //
        // Hanya guard session yang punya `viaRemember()`/`getRecallerName()`.
        // Di test, `actingAs()` memasang RequestGuard yang tidak punya keduanya;
        // memanggilnya buta membuat 500 di seluruh rute web (pernah terjadi).
        if (method_exists($guard, 'viaRemember') && $guard->viaRemember()) {
            $parts = explode('|', (string) $request->cookies->get($guard->getRecallerName()));
            $hashFromCookie = $parts[2] ?? null;

            if ($hashFromCookie === null || ! $this->matches((string) $request->user()->getAuthPassword(), $hashFromCookie)) {
                $this->logout($request);
            }
        }

        $uid = (string) $request->user()->getKey();
        $sessionUid = (string) $request->session()->get('password_uid_web', '');
        $sessionHash = $request->session()->get('password_hash_web');

        // Cap hash ADA dan tidak menunjuk user lain. Cap yang belum punya uid
        // (sesi yang dibuat sebelum uid ikut disimpan) tetap diterima selama
        // hash-nya cocok: kecocokan hash sudah membuktikan sesi itu dibuat
        // dengan kata sandi akun ini.
        if (is_string($sessionHash) && $sessionHash !== '' && ($sessionUid === '' || $sessionUid === $uid)) {
            if (! $this->matches((string) $request->user()->getAuthPassword(), $sessionHash)) {
                $this->logout($request);
            }

            $this->store($request, $uid);

            return tap($next($request), fn () => $this->storeIfAuthenticated($request, $uid));
        }

        // Tidak ada cap yang bisa dipercaya (belum ada, atau milik user lain
        // pada sesi yang sama). Bedakan dua situasi lewat KUNCI LOGIN:
        //
        //  (a) sesi peramban tersimpan (Auth::attempt menulis kunci login) ->
        //      cap seharusnya ditulis saat login. Kalau tidak ada, sesi ini
        //      berasal dari sebelum middleware dipasang. Kata sandinya bisa
        //      saja sudah berganti, jadi JANGAN dipercaya. (Terbukti dengan
        //      probe: 200 di /akun sesudah sandi diganti.)
        //
        //  (b) tidak ada kunci login -> bukan sesi tersimpan, mis. `actingAs()`
        //      di test, atau sesi yang berpindah user dalam satu request.
        //      Tidak ada sesi nyata yang dilindungi; cukup ditandai.
        $sessionLoginKey = $this->sessionLoginKey();
        $hasStoredLogin = $sessionLoginKey !== null && $request->session()->has($sessionLoginKey);

        // Cap milik uid LAIN pada sesi yang sama = sesi berpindah user. Login
        // nyata selalu meregenerasi sesi, jadi keadaan ini hanya muncul saat
        // user dipaksa berganti pada satu sesi (actingAs di test). Cap lama
        // tidak bisa dipakai memverifikasi user baru, jadi ditandai ulang.
        if (is_string($sessionHash) && $sessionHash !== '' && $sessionUid !== $uid) {
            $this->store($request, $uid);

            return tap($next($request), fn () => $this->storeIfAuthenticated($request, $uid));
        }

        // Tidak ada cap sama sekali. Sesi peramban tersimpan tanpa cap berarti
        // dibuat sebelum middleware ini dipasang: kata sandi bisa saja sudah
        // berganti, jadi TIDAK dipercaya. (Probe sebelum fix: 200 di /akun
        // sesudah sandi diganti.)
        if ($hasStoredLogin) {
            $this->logout($request);
        }

        $this->store($request, $uid);

        return tap($next($request), fn () => $this->storeIfAuthenticated($request, $uid));
    }

    /**
     * Nama kunci sesi yang menyimpan id user login (`login_web_<sha1>`).
     */
    private function sessionLoginKey(): ?string
    {
        if (! $this->auth->guard() instanceof \Illuminate\Auth\SessionGuard) {
            return null;
        }

        return $this->auth->guard()->getName();
    }

    private function storeIfAuthenticated(Request $request, string $uid): void
    {
        if ($request->user() !== null) {
            $this->store($request, $uid);
        }
    }

    /**
     * Tulis cap kata sandi ke sesi. Dipanggil middleware, DAN dipanggil
     * controller tepat setelah login berhasil — tanpa itu, sesi hasil login
     * sah akan terlihat seperti "sesi tanpa cap" pada request berikutnya.
     */
    public static function stamp(Request $request): void
    {
        $user = $request->user();

        if ($user === null) {
            return;
        }

        $request->session()->put([
            'password_uid_web' => (string) $user->getKey(),
            'password_hash_web' => (string) $user->getAuthPassword(),
        ]);
    }

    private function store(Request $request, string $uid): void
    {
        $request->session()->put([
            'password_uid_web' => $uid,
            'password_hash_web' => (string) $request->user()?->getAuthPassword(),
        ]);
    }

    private function matches(string $currentHash, string $storedHash): bool
    {
        return hash_equals($currentHash, $storedHash);
    }

    private function logout(Request $request): never
    {
        $this->auth->guard()->logout();
        $request->session()->flush();

        throw new AuthenticationException('Unauthenticated.', [$this->auth->getDefaultDriver()], '/masuk');
    }
}
