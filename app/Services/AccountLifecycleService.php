<?php

namespace App\Services;

use App\Http\Middleware\BindSessionToPassword;
use App\Models\Admin;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use App\Support\DbRetry;
use App\Support\LoginLockout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Penonaktifan, pengaktifan kembali, dan penghapusan/anonimisasi akun UU PDP.
 *
 * Seluruh mutasi berjalan transaksional dengan retry deadlock (`DbRetry`) dan
 * mempertahankan urutan kunci InnoDB (MARIA-P1-5):
 *   program_batches -> registrations -> users
 * sehingga tidak pernah beradu balik dengan RegistrationIntakeService.
 */
final class AccountLifecycleService
{
    public function __construct(
        private readonly SeatQuotaService $seats,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Kueri pengguna untuk panel admin web & API (pencarian LIKE ter-escape
     * dan pengurutan deterministik dengan tie-breaker PK).
     *
     * @return Builder<User>
     */
    public function queryUsersForAdmin(string $statusFilter = 'all', string $q = ''): Builder
    {
        $query = User::query()
            ->withCount([
                'registrations',
                'registrations as paid_registrations_count' => static fn (Builder $sub) => $sub->where('status', Registration::STATUS_PAID),
                'registrations as holding_registrations_count' => static fn (Builder $sub) => $sub->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED]),
            ]);

        if ($statusFilter === 'disabled') {
            $query->whereNotNull('disabled_at');
        } elseif ($statusFilter === 'active') {
            $query->whereNull('disabled_at');
        }

        $q = trim($q);
        if ($q !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
            $needle = '%'.$escaped.'%';
            $query->where(static function (Builder $sub) use ($needle): void {
                $sub->whereRaw("email LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("display_name LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("uid LIKE ? ESCAPE '!'", [$needle]);
            });
        }

        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    public function isProtectedAdminAccount(User $target): bool
    {
        $uid = trim((string) $target->uid);

        // S-01: Super Admin (flag admins.is_super_admin / config / bootstrap)
        // selalu terlindungi. Semua akun admin tetap dilindungi seperti
        // sebelumnya, jadi guard ini adalah superset perilaku lama.
        return $uid === 'super-admin-bootstrap'
            || Admin::isSuperAdmin($target)
            || $target->isAdmin()
            || ($uid !== '' && Admin::query()->where('uid', $uid)->exists());
    }

    /**
     * Nonaktifkan akun peserta dan cabut seluruh sesi + token API seketika.
     *
     * @throws ValidationException
     */
    public function disable(User $target, User $actor, string $reason = '', ?Request $request = null): User
    {
        $cleanReason = Str::limit(trim(strip_tags($reason)), 255, '');

        $updated = DbRetry::run(fn (): User => DB::transaction(function () use ($target, $actor, $cleanReason): User {
            /** @var User $locked */
            $locked = User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            $this->guardAdminAction($locked, $actor, 'menonaktifkan');

            $locked->forceFill([
                'disabled_at' => now(),
                'disabled_reason' => $cleanReason,
                'disabled_by_uid' => (string) $actor->uid,
                'remember_token' => Str::random(60),
            ])->save();

            $this->purgeCredentials($locked);

            return $locked;
        }));

        if ($request !== null) {
            BindSessionToPassword::forgetCurrentHash($request, $updated->getKey());
        }

        $this->audit->record('user.disabled', 'user', (string) $updated->uid, [], [
            'reason' => $cleanReason,
            'by' => (string) $actor->uid,
        ]);

        return $updated;
    }

    /**
     * Aktifkan kembali akun peserta yang pernah dinonaktifkan.
     *
     * @throws ValidationException
     */
    public function enable(User $target, User $actor): User
    {
        $updated = DbRetry::run(fn (): User => DB::transaction(function () use ($target, $actor): User {
            /** @var User $locked */
            $locked = User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            $lockedUid = trim((string) $locked->uid);
            if ($lockedUid === 'super-admin-bootstrap'
                || Admin::isSuperAdmin($locked)
                || $lockedUid === trim((string) $actor->uid)) {
                throw ValidationException::withMessages([
                    'account' => 'Akun ini tidak dapat diubah melalui aksi ini.',
                ]);
            }

            $locked->forceFill([
                'disabled_at' => null,
                'disabled_reason' => '',
                'disabled_by_uid' => null,
            ])->save();

            return $locked;
        }));

        LoginLockout::clear((string) $updated->email);

        $this->audit->record('user.enabled', 'user', (string) $updated->uid, [], [
            'by' => (string) $actor->uid,
        ]);

        return $updated;
    }

    /**
     * Hapus akun dan anonimkan riwayat pendaftaran non-lunas sesuai UU PDP.
     *
     * Pendaftaran berstatus `pending`/`confirmed` otomatis dibatalkan dan kursinya
     * dilepas ke batch; pendaftaran `paid` (Enrolled) menolak penghapusan demi
     * menjaga kewajiban arsip pelatihan & sertifikasi BNSP/LSP.
     *
     * @return array{uid: string, emailHash: string, cancelledHolds: int, anonymizedRegistrations: int}
     *
     * @throws ValidationException
     */
    public function deleteOrAnonymize(User $target, ?User $actor = null, string $mode = 'admin'): array
    {
        $summary = DbRetry::run(fn (): array => DB::transaction(function () use ($target, $actor, $mode): array {
            $uid = (string) $target->uid;

            // Urutan kunci kanonik MARIA-P1-5: batch dahulu, lalu registrations,
            // lalu user — sama dengan jalur intake (batch -> program -> user).
            $batchPairs = DB::table('registrations')
                ->select('program_id', 'batch_label')
                ->where('user_uid', $uid)
                ->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED])
                ->distinct()
                ->orderBy('program_id')
                ->orderBy('batch_label')
                ->get();

            foreach ($batchPairs as $pair) {
                $this->seats->lockBatchByLabel((string) $pair->program_id, (string) $pair->batch_label);
            }

            $registrations = Registration::query()
                ->where('user_uid', $uid)
                ->orderBy('reg_code')
                ->lockForUpdate()
                ->get();

            /** @var User $locked */
            $locked = User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            // Intake memeriksa ulang user setelah lock; bila ia sempat commit
            // registrasi baru sebelum kita mendapatkan lock user, baca ulang
            // daftar registrasi (current read) agar baris itu ikut dianonimkan.
            $registrations = Registration::query()
                ->where('user_uid', $uid)
                ->orderBy('reg_code')
                ->lockForUpdate()
                ->get();

            if ($mode === 'self') {
                if ($this->isProtectedAdminAccount($locked)) {
                    throw ValidationException::withMessages([
                        'account' => 'Akun administrator aktif tidak dapat dihapus mandiri. Cabut hak akses administrator terlebih dahulu.',
                    ]);
                }
            } else {
                if ($actor === null) {
                    throw new \InvalidArgumentException('Actor admin wajib ada pada mode penghapusan admin.');
                }
                $this->guardAdminAction($locked, $actor, 'menghapus');
            }

            $hasPaid = $registrations->contains(
                static fn (Registration $reg): bool => $reg->status === Registration::STATUS_PAID
            );
            if ($hasPaid) {
                throw ValidationException::withMessages([
                    'account' => 'Akun masih memiliki pendaftaran berstatus Lunas (Enrolled) yang tunduk pada kewajiban arsip pelatihan & sertifikasi BNSP/LSP. Gunakan nonaktifkan akun, atau batalkan pendaftaran terkait terlebih dahulu.',
                ]);
            }

            $cancelledHolds = 0;
            $anonymizedRegistrations = 0;

            foreach ($registrations as $reg) {
                $wasHold = in_array($reg->status, [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED], true);
                if ($wasHold) {
                    $this->seats->syncForStatusTransition(
                        (string) $reg->program_id,
                        (string) $reg->batch_label,
                        (string) $reg->status,
                        Registration::STATUS_CANCELLED,
                    );
                    $cancelledHolds++;
                }

                $anonEmail = 'deleted-'.substr(sha1($locked->uid.'|'.$reg->reg_code.'|'.Str::random(12)), 0, 16).'@deleted.invalid';

                $reg->forceFill([
                    'user_uid' => '',
                    'full_name' => 'Pengguna Dihapus',
                    'email' => $anonEmail,
                    'phone' => '0000000000',
                    'phone_norm' => '',
                    'affiliation' => 'Umum',
                    'status' => $wasHold ? Registration::STATUS_CANCELLED : $reg->status,
                    'hold_expires_at' => null,
                    'consent_ip_hash' => '',
                    'admin_note' => '',
                ])->save();

                $anonymizedRegistrations++;
            }

            $email = (string) $locked->email;
            $lockedUid = (string) $locked->uid;

            $this->purgeCredentials($locked);
            $locked->delete();

            return [
                'uid' => $lockedUid,
                'email' => $email,
                'emailHash' => sha1(strtolower(trim($email))),
                'cancelledHolds' => $cancelledHolds,
                'anonymizedRegistrations' => $anonymizedRegistrations,
            ];
        }));

        LoginLockout::clear($summary['email']);

        $action = $mode === 'self' ? 'user.self_deleted' : 'user.deleted';
        $this->audit->record($action, 'user', $summary['uid'], [
            'email_hash' => $summary['emailHash'],
        ], [
            'cancelled_holds' => $summary['cancelledHolds'],
            'anonymized_registrations' => $summary['anonymizedRegistrations'],
            'mode' => $mode,
        ]);

        return [
            'uid' => $summary['uid'],
            'emailHash' => $summary['emailHash'],
            'cancelledHolds' => $summary['cancelledHolds'],
            'anonymizedRegistrations' => $summary['anonymizedRegistrations'],
        ];
    }

    private function guardAdminAction(User $locked, User $actor, string $verb): void
    {
        // S-01: perlindungan administrator utama tidak lagi hanya literal
        // 'super-admin-bootstrap'; Super Admin eksplisit (flag/config) dan
        // bootstrap sama-sama ditolak. Semua admin lain tetap tertahan oleh
        // isProtectedAdminAccount() di bawah (perilaku lama dipertahankan).
        if ((string) $locked->uid === 'super-admin-bootstrap' || Admin::isSuperAdmin($locked)) {
            throw ValidationException::withMessages([
                'account' => 'Tidak dapat '.$verb.' akun administrator utama.',
            ]);
        }

        if ((string) $locked->uid === (string) $actor->uid || (int) $locked->getKey() === (int) $actor->getKey()) {
            throw ValidationException::withMessages([
                'account' => 'Anda tidak dapat '.$verb.' akun Anda sendiri lewat panel admin.',
            ]);
        }

        if ($this->isProtectedAdminAccount($locked)) {
            throw ValidationException::withMessages([
                'account' => 'Cabut hak akses administrator di tab Pesan & Akses terlebih dahulu sebelum '.$verb.' akun ini.',
            ]);
        }
    }

    private function purgeCredentials(User $user): void
    {
        $user->tokens()->delete();

        $email = strtolower(trim((string) $user->email));
        if ($email !== '' && Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
        }
    }
}
