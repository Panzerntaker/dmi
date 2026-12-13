<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tolak request bila token bearer aktif tidak memiliki kemampuan yang
 * disyaratkan (OPFOR120-01, TODO100 #8).
 *
 * Sebelum middleware ini, abilities Sanctum tidak pernah diperiksa di mana
 * pun: token dengan abilities kosong atau `programs:read` milik akun admin
 * diterima penuh di semua rute API admin karena satu-satunya gerbang adalah
 * peran (`EnsureAdmin`). Bearer token = akses penuh.
 *
 * Token hasil login diterbitkan per peran sejak W33: admin `['*']`,
 * member `['member']` — lihat Api\AuthController::login. Token `'*'` lama
 * (pre-W33) yang masih hidup tetap lolos, dan `PersonalAccessToken::can`
 * memperlakukan `'*'` sebagai lolos semua kemampuan, jadi token produksi
 * yang ada tetap lolos tanpa perubahan penerbitan. Yang tertutup adalah
 * token sempit (kosong/`programs:read`/apa pun selain `admin`/`*`) milik
 * akun admin, bila kelak diterbitkan atau dicuri.
 *
 * Tanpa access token (jalur stateful cookie / TransientToken, atau
 * `actingAs` di test yang memasang RequestGuard tanpa token), gerbangnya
 * tetap `auth:sanctum` + `EnsureAdmin`; abilities hanya ditegakkan terhadap
 * PersonalAccessToken yang benar-benar ada. `tokenCan()` saja tidak cukup
 * membedakan keduanya: pada model tanpa accessToken ia false, sehingga
 * menolak jalur sah non-bearer (11 test `actingAs(...,'sanctum')` lama).
 *
 * 403 (bukan 404 siluman EnsureAdmin): penolakan ini hanya mengenai pemegang
 * token yang sudah terbukti sebagai akun admin lewat EnsureAdmin; member
 * tetap 404 di lapisan role. Pesannya generik, tanpa nama kemampuan.
 */
class EnsureTokenAbility
{
    public function __construct(private readonly ?string $ability = null) {}

    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $ability ??= $this->ability ?? 'admin';

        $user = $request->user();

        if ($user === null) {
            return response()->json([
                'message' => 'Autentikasi diperlukan untuk mengakses sumber daya ini.',
            ], 401);
        }

        // Hanya PersonalAccessToken asli yang di-scope. Tanpa access token
        // (RequestGuard actingAs / TransientToken stateful), `tokenCan()`
        // false bukan berarti scope kurang — lewati gerbang abilities.
        // `currentAccessToken()` adalah getter resmi trait; properti
        // `accessToken`-nya protected dan membaca `$user->accessToken` dari
        // luar hanya menghasilkan null lewat `Model::__get`.
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        // W35-SEC-01: abilities NULL (baris warisan/manual; login tak pernah
        // menerbitkan NULL) membuat can() vendor melempar TypeError -> 500.
        // Tangkap khusus itu dan perlakukan sebagai kosong: 403 fail-closed.
        // Mock actingAs test hanya menjawab can() — jangan baca propertinya.
        $denied = false;
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            try {
                $denied = ! $token->can($ability);
            } catch (\TypeError) {
                $denied = true;
            }
        }
        if ($denied) {
            return response()->json([
                'message' => 'Token tidak memiliki izin untuk sumber daya ini.',
            ], 403);
        }

        return $next($request);
    }
}
