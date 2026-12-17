<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Models\User;
use App\Support\DbRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Allowlist akses Panel Admin.
 *
 * Keamanan: `addedBy` SELALU dari admin yang login, bukan dari body.
 * Admin tidak dapat mencabut aksesnya sendiri (mencegah lockout).
 */
class AdminController extends Controller
{
    /**
     * GET /api/admins (admin) -> AdminRecord[]
     */
    public function index(): JsonResponse
    {
        $admins = Admin::query()->orderBy('created_at')->get();

        return response()->json(AdminResource::collection($admins));
    }

    /**
     * POST /api/admins (admin) -> AdminRecord
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request->user());

        $data = $request->validate([
            'uid' => ['required', 'string', 'max:128'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_super_admin' => ['sometimes', 'boolean'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $uid = trim((string) $data['uid']);

        if (Admin::query()->where('uid', $uid)->exists()) {
            throw ValidationException::withMessages([
                'uid' => 'UID ini sudah terdaftar sebagai admin.',
            ]);
        }

        // Akun HARUS sudah ada dan dicocokkan lewat uid — bukan email.
        //
        // Versi lama memakai `where('uid', $uid)->orWhere('email', $email)`
        // saat mempromosikan: baris allowlist untuk uid X + email milik akun Y
        // menaikkan role akun Y menjadi admin TANPA baris allowlist yang
        // menunjuk uid-nya. Itu membuka jalur promosi lewat email yang sudah
        // ditutup di jalur register dan login. Jalur web
        // (Web\AdminAccessController::storeAdmin) memang sudah mewajibkan akun ada.
        $user = User::query()->where('uid', $uid)->first();

        if ($user === null) {
            throw ValidationException::withMessages([
                'uid' => 'UID tidak dikenal. Minta pengguna mendaftar lebih dulu, atau kirim uid akun yang sudah ada.',
            ]);
        }

        // wave-17 H7-01: email allowlist selalu dari akun terpromosi,
        // bukan body mentah — paritas web (lookup by-email) dan tidak
        // bisa memblokir promosi sah berikutnya lewat email silang.
        $email = strtolower(trim((string) $user->email));
        $isSuper = (bool) ($data['is_super_admin'] ?? false);

        try {
            $admin = DbRetry::run(fn (): Admin => DB::transaction(function () use ($data, $email, $uid, $request, $user, $isSuper): Admin {
                $admin = Admin::create([
                    'uid' => $uid,
                    'email' => $email,
                    'label' => trim(strip_tags((string) ($data['label'] ?? ''))),
                    'added_by' => (string) ($request->user()->email ?: $request->user()->uid),
                    'is_super_admin' => $isSuper,
                ]);

                // Promosi member -> admin: matikan remember-me lama agar
                // tidak menghidupkan sesi admin persisten (S-02).
                $user->forceFill([
                    'role' => User::ROLE_ADMIN,
                    'remember_token' => null,
                ])->save();

                return $admin;
            }));
        } catch (\Illuminate\Database\QueryException $e) {
            // wave-17 H7-01: race exists()->create ditahan unique index;
            // jawab 422 seperti cek awal, bukan 500.
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                throw ValidationException::withMessages([
                    'uid' => 'UID ini sudah terdaftar sebagai admin.',
                ]);
            }
            throw $e;
        }

        return response()->json(new AdminResource($admin->refresh()), 201);
    }

    /**
     * DELETE /api/admins/{uid} (admin) -> 204
     */
    public function destroy(Request $request, string $uid): JsonResponse
    {
        $current = $request->user();
        $this->authorizeSuperAdmin($current);

        // wave-18: cek param ternormalisasi dulu (SQLite '=' case-
        // sensitive -> varian kapital 404 sebelum lookup; lihat web).
        $paramUid = mb_strtolower(trim($uid), 'UTF-8');
        if ($paramUid === 'super-admin-bootstrap'
            || mb_strtolower(trim((string) $current->uid), 'UTF-8') === $paramUid) {
            throw ValidationException::withMessages([
                'uid' => 'Anda tidak dapat mencabut akses administrator utama atau akun Anda sendiri.',
            ]);
        }

        $admin = Admin::query()->where('uid', $uid)->firstOrFail();

        // wave-18 L3-TERBUKTI-1: guard membaca uid DB (bukan param).
        // Kolasi _ci: varian kapital lolos === pada param tetapi
        // where() tetap menemukan barisnya.
        if ((string) $current->uid === (string) $admin->uid) {
            throw ValidationException::withMessages([
                'uid' => 'Anda tidak dapat mencabut akses admin akun Anda sendiri.',
            ]);
        }

        // OPFOR101-04: konsisten web — baris allowlist yatim
        // `super-admin-bootstrap` tidak bisa dicabut via API juga.
        // Sebelumnya DELETE /api/admins/super-admin-bootstrap -> 204.
        if ((string) $admin->uid === 'super-admin-bootstrap') {
            throw ValidationException::withMessages([
                'uid' => 'Anda tidak dapat mencabut akses administrator utama.',
            ]);
        }

        if (Admin::isExplicitSuperAdminRow($admin)) {
            throw ValidationException::withMessages([
                'uid' => 'Super Admin tidak dapat dicabut dari panel ini; turunkan lewat jalur pemulihan server (config/database).',
            ]);
        }

        DbRetry::run(fn () => DB::transaction(function () use ($admin, $current): void {
            $admin->delete();

            $user = User::query()->where('uid', $admin->uid)->first();
            if ($user !== null && $user->getKey() !== $current->getKey()) {
                $user->forceFill(['role' => User::ROLE_MEMBER])->save();
                // Cabut token aktif agar pencabutan akses berlaku seketika.
                $user->tokens()->delete();
            }
        }));

        return response()->json(null, 204);
    }

    /**
     * S-01: hanya Super Admin yang boleh mengubah allowlist lewat API.
     *
     * @throws ValidationException
     */
    private function authorizeSuperAdmin(?User $actor): void
    {
        if (! Admin::isSuperAdmin($actor)) {
            throw ValidationException::withMessages([
                'uid' => 'Hanya Super Admin yang dapat mengelola allowlist administrator.',
            ]);
        }
    }
}
