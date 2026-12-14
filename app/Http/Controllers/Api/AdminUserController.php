<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Services\AccountLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manajemen akun peserta untuk API admin (`/api/users`).
 */
class AdminUserController extends Controller
{
    public function __construct(
        private readonly AccountLifecycleService $lifecycle,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rawStatus = trim(is_string($request->query('status')) ? (string) $request->query('status') : '');
        $status = in_array($rawStatus, ['all', 'active', 'disabled'], true) ? $rawStatus : 'all';
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');

        $users = $this->lifecycle
            ->queryUsersForAdmin($status, $q)
            ->paginate(25);

        return response()->json([
            'data' => AdminUserResource::collection($users->items()),
            'meta' => [
                'currentPage' => $users->currentPage(),
                'lastPage' => $users->lastPage(),
                'perPage' => $users->perPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    public function disable(Request $request, string $uid): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $target = User::query()->where('uid', $uid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->lifecycle->disable($target, $actor, (string) ($data['reason'] ?? ''), $request);

        return response()->json([
            'user' => new AdminUserResource($updated),
        ]);
    }

    public function enable(Request $request, string $uid): JsonResponse
    {
        $target = User::query()->where('uid', $uid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $updated = $this->lifecycle->enable($target, $actor);

        return response()->json([
            'user' => new AdminUserResource($updated),
        ]);
    }

    public function destroy(Request $request, string $uid): JsonResponse
    {
        $target = User::query()->where('uid', $uid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $summary = $this->lifecycle->deleteOrAnonymize($target, $actor, 'admin');

        return response()->json([
            'message' => 'Akun berhasil dihapus dan riwayat non-lunas dianonimkan.',
            'summary' => $summary,
        ]);
    }
}
