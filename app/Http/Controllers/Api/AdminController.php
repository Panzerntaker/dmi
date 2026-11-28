<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Models\User;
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
        $data = $request->validate([
            'uid' => ['required', 'string', 'max:128'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'label' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $uid = trim((string) $data['uid']);

        if (Admin::query()->where('email', $email)->orWhere('uid', $uid)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Akun ini sudah terdaftar sebagai admin.',
            ]);
        }

        $admin = DB::transaction(function () use ($data, $email, $uid, $request): Admin {
            $admin = Admin::create([
                'uid' => $uid,
                'email' => $email,
                'label' => trim((string) ($data['label'] ?? '')),
                'added_by' => (string) ($request->user()->email ?: $request->user()->uid),
            ]);

            // Jika akunnya sudah ada, langsung promosikan perannya.
            $user = User::query()->where('uid', $uid)->orWhere('email', $email)->first();
            if ($user !== null) {
                $user->forceFill(['role' => User::ROLE_ADMIN])->save();
            }

            return $admin;
        });

        return response()->json(new AdminResource($admin->refresh()), 201);
    }

    /**
     * DELETE /api/admins/{uid} (admin) -> 204
     */
    public function destroy(Request $request, string $uid): JsonResponse
    {
        $current = $request->user();

        if ($current->uid === $uid) {
            throw ValidationException::withMessages([
                'uid' => 'Anda tidak dapat mencabut akses admin akun Anda sendiri.',
            ]);
        }

        $admin = Admin::query()->where('uid', $uid)->firstOrFail();

        DB::transaction(function () use ($admin, $current): void {
            $admin->delete();

            $user = User::query()->where('uid', $admin->uid)->first();
            if ($user !== null && $user->getKey() !== $current->getKey()) {
                $user->forceFill(['role' => User::ROLE_MEMBER])->save();
                // Cabut token aktif agar pencabutan akses berlaku seketika.
                $user->tokens()->delete();
            }
        });

        return response()->json(null, 204);
    }
}
