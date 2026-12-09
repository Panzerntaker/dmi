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

        if (! is_string($sessionHash) || $sessionHash === '' || $sessionUid !== $uid) {
            $this->store($request, $uid);

            return tap($next($request), fn () => $this->storeIfAuthenticated($request, $uid));
        }

        if (! $this->matches((string) $request->user()->getAuthPassword(), $sessionHash)) {
            $this->logout($request);
        }

        return tap($next($request), fn () => $this->storeIfAuthenticated($request, $uid));
    }

    private function storeIfAuthenticated(Request $request, string $uid): void
    {
        if ($request->user() !== null) {
            $this->store($request, $uid);
        }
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
