<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\User;
use App\Services\AccountLifecycleService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Manajemen akun peserta di panel admin: daftar, nonaktifkan, aktifkan, hapus/anonimisasi.
 */
class AdminUserController extends Controller
{
    public function __construct(
        private readonly AccountLifecycleService $lifecycle,
    ) {}

    public function users(Request $request): View
    {
        $rawStatus = trim(is_string($request->query('status')) ? (string) $request->query('status') : '');
        $status = in_array($rawStatus, ['all', 'active', 'disabled'], true) ? $rawStatus : 'all';
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');

        $users = $this->lifecycle
            ->queryUsersForAdmin($status, $q)
            ->paginate(20)
            ->withQueryString();

        $totalCount = User::query()->count();
        $disabledCount = User::query()->whereNotNull('disabled_at')->count();
        $activeCount = max(0, $totalCount - $disabledCount);
        $pageUids = $users->getCollection()->pluck('uid')->filter()->all();
        $adminUids = $pageUids === [] ? [] : array_flip(Admin::query()->whereIn('uid', $pageUids)->pluck('uid')->all());

        return view('admin.users', [
            'users' => $users,
            'status' => $status,
            'q' => $q,
            'totalCount' => $totalCount,
            'activeCount' => $activeCount,
            'disabledCount' => $disabledCount,
            'adminUids' => $adminUids,
        ]);
    }

    public function disable(Request $request, string $uid): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            'current_password' => ['required', 'string', 'max:200'],
        ], $this->stepUpMessages());

        $this->assertCurrentPassword($request, (string) $data['current_password']);

        $target = User::query()->where('uid', $uid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $this->lifecycle->disable($target, $actor, (string) ($data['reason'] ?? ''), $request);

        return back()->with('status', 'Akun '.$target->email.' telah dinonaktifkan dan semua sesinya dicabut.');
    }

    public function enable(Request $request, string $uid): RedirectResponse
    {
        $target = User::query()->where('uid', $uid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $this->lifecycle->enable($target, $actor);

        return back()->with('status', 'Akun '.$target->email.' telah diaktifkan kembali.');
    }

    public function destroy(Request $request, string $uid): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
        ], $this->stepUpMessages());

        $this->assertCurrentPassword($request, (string) $data['current_password']);

        $target = User::query()->where('uid', $uid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->lifecycle->deleteOrAnonymize($target, $actor, 'admin');

        return back()->with(
            'status',
            'Akun ('.$result['uid'].') berhasil dihapus. '
            .$result['cancelledHolds'].' kursi hold dilepas & '
            .$result['anonymizedRegistrations'].' riwayat dianonimkan.'
        );
    }

    /**
     * Pesan validasi step-up untuk aksi destruktif lewat panel admin.
     *
     * @return array<string, string>
     */
    private function stepUpMessages(): array
    {
        return [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini untuk mengonfirmasi aksi ini.',
            'current_password.string' => 'Kata sandi saat ini tidak valid.',
            'current_password.max' => 'Kata sandi saat ini terlalu panjang.',
        ];
    }

    /**
     * Konfirmasi ulang kata sandi admin yang sedang login (step-up auth).
     */
    private function assertCurrentPassword(Request $request, string $password): void
    {
        /** @var User|null $actor */
        $actor = $request->user();

        if ($actor === null || ! Hash::check($password, (string) $actor->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak cocok.',
            ]);
        }
    }
}
