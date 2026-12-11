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
        if (! $request->hasSession() || $request->user() === null) {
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

            // Cookie remember-me menyimpan `hashPasswordForCookie()` — HMAC-SHA256
            // dari hash kata sandi — BUKAN hash kata sandinya. Membandingkannya
            // dengan hash mentah tidak pernah bisa cocok, sehingga remember-me
            // SELALU di-logout di sini (bug pra-eksis sejak 8577cf4).
            //
            // Vendor sudah memvalidasi token DB + HMAC sebelum `viaRemember()`
            // bernilai true, jadi kecocokan di sini hanya memastikan kuncinya
            // masih sama dengan kata sandi sekarang. Setelah reset, remember_token
            // diputar dan cookie lama tidak lagi cocok -> tetap ditolak.
            if ($hashFromCookie === null || ! $this->matchesRememberCookie($request, $hashFromCookie)) {
                $this->logout($request);
            }

            // Cookie lolos verifikasi. Tulis cap kata sandi untuk sesi ini
            // SEBELUM blok hasStoredLogin di bawah.
            //
            // Wajib: guard baru saja membuat sesi ini pada request yang sama —
            // `user()` -> `userFromRecaller()` -> `updateSession()` menulis KUNCI
            // LOGIN saja, tidak menulis cap `password_hash_web` milik aplikasi.
            // Tanpa cap di sini, sesi hasil recaller selalu terlihat sebagai
            // "sesi tersimpan tanpa cap" dan ditolak cabang hasStoredLogin —
            // itulah sebab remember-me SELALU 302 walau HMAC-nya sudah cocok.
            $this->store($request, (string) $request->user()->getKey());

            // Putar token remember-me (OPFOR120-05): vendor hanya memvalidasi
            // token DB + HMAC saat recaller dipakai, tidak pernah memutarnya
            // (rotasi bawaan hanya di logout). Nilai cookie yang sama karena
            // itu bisa direplay dari jar segar sampai kata sandi berganti.
            // Di sini — satu-satunya titik yang membedakan jalur recaller —
            // token DB diganti dan cookie recaller respons membawa token baru,
            // persis format `SessionGuard::queueRecallerCookie()`; cookie
            // lama tidak lagi cocok dengan DB pada replay berikutnya.
            $this->rotateRememberToken($request, $guard);
        }

        $uid = (string) $request->user()->getKey();
        $sessionUid = (string) $request->session()->get('password_uid_web', '');
        $sessionHash = $request->session()->get('password_hash_web');

        // Cap hash ADA dan tidak menunjuk user lain. Cap yang belum punya uid
        // (sesi yang dibuat sebelum uid ikut disimpan) tetap diterima selama
        // hash-nya cocok: kecocokan hash sudah membuktikan sesi itu dibuat
        // dengan kata sandi akun ini.
        if (is_string($sessionHash) && $sessionHash !== '' && ($sessionUid === '' || $sessionUid === $uid)) {
            if (! $this->matches($this->currentHash($request), $sessionHash)) {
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
     * Putar `remember_token` pada hop recaller dan antrekan cookie baru.
     *
     * Hanya dijalankan dari blok `viaRemember()` yang sudah lolos verifikasi
     * token DB + HMAC kata sandi, jadi cookie lama yang direplay setelah
     * rotasi tidak akan pernah sampai ke sini: `retrieveByToken()` gagal
     * mencocokkan token basi dan `viaRemember()` tetap false.
     *
     * Nilai cookie meniru persis `SessionGuard::queueRecallerCookie()`:
     * `id|token|hashPasswordForCookie(passwordHash)` — metodenya publik di
     * vendor — dan durasi memakai `session.lifetime`, sumber kalibrasi yang
     * sama dengan konstruktor guard. Enkripsi cookie tetap urusan middleware
     * `EncryptCookies` grup web saat respons keluar.
     */
    private function rotateRememberToken(Request $request, mixed $guard): void
    {
        $user = $request->user();

        if ($user === null || ! method_exists($guard, 'hashPasswordForCookie')) {
            return;
        }

        $token = \Illuminate\Support\Str::random(60);
        $user->setRememberToken($token);
        $user->save();

        $value = implode('|', [
            (string) $user->getAuthIdentifier(),
            $token,
            (string) $guard->hashPasswordForCookie($this->currentHash($request)),
        ]);

        // Durasi meniru default vendor (`SessionGuard::$rememberDuration` =
        // 576000 menit ≈ 400 hari) — BUKAN session.lifetime, yang hanya
        // mengatur cookie sesi. Tidak ada `setRememberDuration()` di aplikasi.
        \Illuminate\Support\Facades\Cookie::queue(
            $guard->getRecallerName(),
            $value,
            576000,
            null,
            null,
            (bool) config('session.secure'),
            true,
            false,
            null
        );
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

    /**
     * Hash kata sandi akun ini, dibaca SEGAR dari database.
     *
     * `$request->user()` bisa berupa instance User yang sudah termuat sebelum
     * kata sandi diubah — terjadi di test, ketika satu instance aplikasi
     * melayani beberapa request berurutan dan guard menyimpan modelnya. Hash
     * basi membuat sesi yang seharusnya mati tetap lolos, dan sebaliknya.
     * Satu query ber-indeks per request web terautentikasi adalah harga yang
     * wajar untuk perbandingan yang benar.
     */
    /**
     * Cocokkan hash di cookie remember-me dengan kata sandi sekarang.
     *
     * Nilai cookie adalah HMAC-SHA256 dari hash kata sandi (dihitung
     * `SessionGuard::hashPasswordForCookie()`), jadi perbandingan harus lewat
     * fungsi yang sama. `matches()` juga menerima bentuk mentah demi
     * kompatibilitas sesi lama.
     */
    private function matchesRememberCookie(Request $request, string $hashFromCookie): bool
    {
        // Guard SESSION eksplisit. `$this->auth->guard()` bisa menunjuk RequestGuard
        // (mis. saat actingAs), yang tidak punya `hashPasswordForCookie()`.
        $guard = $this->auth->guard('web');
        $current = $this->currentHash($request);

        if ($current === '') {
            return false;
        }

        if (method_exists($guard, 'hashPasswordForCookie')
            && hash_equals((string) $guard->hashPasswordForCookie($current), $hashFromCookie)) {
            return true;
        }

        return $this->matches($current, $hashFromCookie);
    }

    private function currentHash(Request $request): string
    {
        $user = $request->user();

        if ($user === null) {
            return '';
        }

        // Memo per REQUEST, disimpan pada objek Request.
        //
        // Tanpa memo, satu request web terautentikasi memanggil fungsi ini tiga
        // kali (cocokkan cap, store, tap sesudah respons) — terukur pwQ 1 -> 3,
        // yaitu +2 query di SETIAP request terautentikasi, dan 5 query pada hop
        // recaller. Disimpan di Request (bukan properti middleware) supaya
        // otomatis hilang saat request selesai: middleware bisa dipakai ulang
        // antar-request dalam satu proses (mis. pada test).
        $cacheKey = 'dmi.password_hash.'.$user->getKey();

        if ($request->attributes->has($cacheKey)) {
            return (string) $request->attributes->get($cacheKey);
        }

        $fresh = $user->newQuery()->whereKey($user->getKey())->value('password');
        $hash = (string) ($fresh ?? $user->getAuthPassword());

        $request->attributes->set($cacheKey, $hash);

        return $hash;
    }

    /**
     * Buang memo hash untuk request ini.
     *
     * Dipakai setelah kata sandi benar-benar berubah di tengah request (reset),
     * supaya cap yang ditulis adalah hash BARU, bukan nilai yang di-memo
     * sebelum perubahan. Statik seperti `stamp()` supaya bisa dipanggil
     * controller SEBELUM/AKSES middleware jalan — controller hanya punya
     * Request, bukan instance middleware.
     *
     * `$userKey` = pemilik kata sandi yang baru diganti (bisa beda dari user
     * yang login, mis. admin menyetel sandi pengguna lain, atau tamu me-reset
     * sandi sendiri saat sesi tamu milik orang lain). Memo user yang sedang
     * login ikut dibuang: store() sesudahnya akan membaca ulang segar dari
     * DB (satu query), bukan memercayai memo.
     */
    public static function forgetCurrentHash(Request $request, mixed $userKey = null): void
    {
        $keys = [];

        if ($userKey !== null && $userKey !== '') {
            $keys[] = (string) $userKey;
        }

        $current = $request->user()?->getKey();

        if ($current !== null && $current !== '') {
            $keys[] = (string) $current;
        }

        foreach (array_unique($keys) as $key) {
            $request->attributes->remove('dmi.password_hash.'.$key);
        }
    }

    private function store(Request $request, string $uid): void
    {
        // Hash SEGAR dari database, bukan dari instance User yang di-cache guard.
        // Instance itu bisa memegang hash sebelum perubahan, sehingga cap yang
        // ditulis tidak cocok dengan kenyataan dan pengguna ter-logout palsu
        // pada request berikutnya (W3A9-STORE-CAP-INSTANCE-HASH).
        $request->session()->put([
            'password_uid_web' => $uid,
            'password_hash_web' => $this->currentHash($request),
        ]);
    }

    private function matches(string $currentHash, string $storedHash): bool
    {
        return hash_equals($currentHash, $storedHash);
    }

    private function logout(Request $request): never
    {
        $this->auth->guard()->logout();
        // wave-17 H1-T4: invalidate() merotasi session ID (fixation defense).
        $request->session()->invalidate();

        throw new AuthenticationException('Unauthenticated.', [$this->auth->getDefaultDriver()], '/masuk');
    }
}
