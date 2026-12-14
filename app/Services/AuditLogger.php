<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Pencatat jejak audit aksi administrator.
 *
 * Prinsip: pencatatan TIDAK BOLEH menggagalkan aksi bisnis. Semua error di sini
 * ditelan dan dilaporkan, bukan dilempar ke pengguna.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $meta
     */
    public function record(
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        array $before = [],
        array $after = [],
        array $meta = [],
    ): void {
        try {
            /** @var Request|null $request */
            $request = app()->bound('request') ? request() : null;
            $user = Auth::user();

            AuditLog::create([
                'actor_uid' => $user?->uid,
                'actor_email' => $action === 'user.self_deleted' ? '[deleted-uu-pdp]' : $user?->email,
                'ip' => $request?->ip(),
                'user_agent' => Str::limit((string) $request?->userAgent(), 250, ''),
                'action' => Str::limit($action, 80, ''),
                'target_type' => $targetType !== null ? Str::limit($targetType, 40, '') : null,
                'target_id' => $targetId !== null ? Str::limit($targetId, 120, '') : null,
                'before' => $before === [] ? null : $this->clean($before),
                'after' => $after === [] ? null : $this->clean($after),
                'meta' => $meta === [] ? null : $this->clean($meta),
                'created_at' => now(),
            ]);

            // TODO100 #20/#28 (OPFOR121): tandai request ini sudah tercatat
            // eksplisit agar AuditAdminAction melewatkan baris generik kedua.
            $request?->attributes->set(\App\Http\Middleware\AuditAdminAction::EXPLICIT_AUDIT_ATTRIBUTE, true);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Bersihkan input permintaan sebelum disimpan: buang token/kata sandi,
     * ringkas data URL, dan batasi ukuran nilai.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function sanitizeInput(array $input): array
    {
        $drop = ['_token', '_method', 'password', 'password_confirmation', 'current_password'];
        $clean = [];

        foreach ($input as $key => $value) {
            if (in_array($key, $drop, true) || is_array($value) && $key === 'logoFile') {
                continue;
            }

            if ($value instanceof UploadedFile) {
                $clean[$key] = '[file] '.$value->getClientOriginalName().' ('.$value->getSize().' B)';
                continue;
            }

            if (is_string($value)) {
                if (str_starts_with($value, 'data:')) {
                    $clean[$key] = '[data-url '.strlen($value).' B]';
                    continue;
                }
                $clean[$key] = Str::limit($value, 300, '…');
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
                continue;
            }

            // Array bersarang: batasi kedalaman/ukuran agar log tidak membengkak.
            $encoded = json_encode($value);
            $clean[$key] = $encoded !== false && strlen($encoded) > 300
                ? '[array '.strlen($encoded).' B]'
                : $value;
        }

        return array_slice($clean, 0, 20, true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($value) && strlen($value) > 300) {
                $out[$key] = Str::limit($value, 300, '…');
            } elseif (is_array($value)) {
                $out[$key] = $this->clean($value);
            } elseif ($value instanceof \DateTimeInterface) {
                $out[$key] = $value->format(DATE_ATOM);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            } else {
                $out[$key] = '[object]';
            }
        }

        return $out;
    }
}
