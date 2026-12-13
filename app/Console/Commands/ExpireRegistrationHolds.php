<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Registration;
use App\Services\SeatQuotaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lepaskan kursi yang hold-nya kedaluwarsa.
 *
 * Pendaftaran berstatus `pending` memegang kursi sampai `hold_expires_at`.
 * Kalau peserta tidak menyelesaikan pembayaran/konfirmasi dalam masa tenggang,
 * kursi harus kembali ke kuota batch — kalau tidak, pendaftar anonim dengan
 * email palsu bisa menghabiskan kuota secara permanen.
 */
class ExpireRegistrationHolds extends Command
{
    protected $signature = 'registrations:expire-holds {--dry-run : Tampilkan tanpa mengubah data}';

    protected $description = 'Tandai pendaftaran pending yang hold kursinya kedaluwarsa dan kembalikan kursinya';

    public function handle(SeatQuotaService $seats): int
    {
        $now = now();

        $dryRun = $this->option('dry-run');
        $released = 0;
        $scanned = 0;

        // TODO100 #53 (C-11/104-06): proses per batch 500 kunci — memori
        // datar berapa pun backlog-nya. Baris yang berubah status keluar
        // dari query batch berikutnya dengan sendirinya.
        do {
            $batch = Registration::query()
                ->where('status', Registration::STATUS_PENDING)
                ->whereNotNull('hold_expires_at')
                ->where('hold_expires_at', '<', $now)
                ->orderBy('reg_code')
                ->limit(500)
                ->get(['reg_code', 'program_id', 'batch_label']);

            if ($batch->isEmpty()) {
                break;
            }

            $scanned += $batch->count();

            if ($dryRun) {
                foreach ($batch as $row) {
                    $this->line('  '.$row->reg_code.' · '.$row->program_id.' · '.$row->batch_label);
                }
                break;
            }

            foreach ($batch as $row) {
                $didExpire = \App\Support\DbRetry::run(function () use ($row, $seats): bool {
                    return DB::transaction(function () use ($row, $seats): bool {
                    // MARIA-P1-5: batch dulu (kanonik), baru registrasi.
                    $seats->lockBatchByLabel($row->program_id, $row->batch_label);
                    // Kunci baris supaya tidak balapan dengan pembayaran yang masuk
                    // pada detik yang sama: kalau status sudah berubah, jangan sentuh.
                    $locked = Registration::query()
                        ->whereKey($row->reg_code)
                        ->lockForUpdate()
                        ->first();

                    if ($locked === null
                        || $locked->status !== Registration::STATUS_PENDING
                        || $locked->hold_expires_at === null
                        || $locked->hold_expires_at->isFuture()) {
                        return false;
                    }

                    $locked->forceFill(['status' => Registration::STATUS_EXPIRED])->save();
                    $seats->releaseSeats($locked->program_id, $locked->batch_label);

                    return true;
                    });
                });

                if ($didExpire) {
                    // W29-BE-04: counter hanya di jalur commit sukses — retry
                    // deadlock tidak lagi menggelembungkan audit count.
                    $released++;
                    Log::info('registration.hold_expired', [
                        'reg_code' => $row->reg_code,
                        'program_id' => $row->program_id,
                        'batch_label' => $row->batch_label,
                    ]);
                }
            }
        } while (! $dryRun && $batch->count() === 500);

        if ($scanned === 0) {
            $this->info('Tidak ada hold yang kedaluwarsa.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn($scanned.' pendaftaran akan dikedaluwarsakan (hanya batch pertama yang ditampilkan).');

            return self::SUCCESS;
        }

        // OPFOR101-06: 1 ringkasan audit per run (bukan per baris) — command
        // jalan tiap 5 menit via scheduler, jadi audit per baris akan
        // membanjiri audit_logs. Hanya bila ada yang benar-benar kedaluwarsa.
        if ($released > 0) {
            AuditLog::create([
                'actor_uid' => 'system',
                'actor_email' => 'system',
                'ip' => null,
                'user_agent' => 'registrations:expire-holds',
                'action' => 'registration.holds_expired',
                'target_type' => 'registration',
                'target_id' => null,
                'before' => null,
                'after' => ['status' => Registration::STATUS_EXPIRED, 'count' => $released],
                'meta' => ['source' => 'registrations:expire-holds', 'released' => $released],
            ]);
            Log::info('registration.holds_expired', ['released' => $released]);
        }

        $this->info("{$released} hold kedaluwarsa; kursi dikembalikan ke kuota.");

        return self::SUCCESS;
    }
}
