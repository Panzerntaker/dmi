<?php

namespace App\Services;

use App\Models\Registration;

/**
 * Ekspor CSV pendaftaran untuk panel admin (ekstraksi verbatim dari
 * RegistrationAdminController, wave-12 lane 6). Controller hanya membaca
 * parameter request, mencatat log+audit SEBELUM stream berjalan, dan
 * membungkus writer ini dalam response()->streamDownload (fopen/fclose
 * tetap di controller; output streaming dipertahankan persis).
 */
class RegistrationExportService
{
    public function __construct(
        private readonly BatchScheduleService $schedule,
        private readonly CertificateBundleService $bundles,
    ) {
    }

    /**
     * Baris ekspor + prefix nama file sesuai scope/filter aktif.
     *
     * @return array{rows: \Illuminate\Support\LazyCollection<int, Registration>, filenamePrefix: string}
     */
    public function exportRows(string $scope, string $filter, string $status, string $q, string $phase, string $programId, string $batchKey): array
    {
        $todayIso = $this->schedule->todayIso();
        // wave-13: lazy streaming, bukan get() load-all. Filter fase tetap
        // per-baris di PHP tetapi memori datar berapa pun barisnya.
        $rows = $this->filteredRegistrations($status, $q)->orderByDesc('created_at')->orderByDesc('reg_code')->lazy();

        if ($scope === 'enrolled') {
            $rows = $rows->filter(function (Registration $r) use ($phase, $programId, $batchKey, $todayIso): bool {
                if (! $this->schedule->isEnrolledRegistration($r)) {
                    return false;
                }
                if ($programId !== '' && $programId !== 'all' && $r->program_id !== $programId) {
                    return false;
                }
                if ($batchKey !== '' && $this->schedule->batchGroupKey($r) !== $batchKey) {
                    return false;
                }
                $rowPhase = $this->schedule->classifyBatchPhase($this->schedule->resolveRegistrationBatchDates($r), $todayIso);
                if ($phase === 'active') {
                    return $rowPhase === 'ongoing' || $rowPhase === 'upcoming';
                }
                if ($phase !== '' && $phase !== 'all') {
                    return $rowPhase === $phase;
                }

                return true;
            });
            $filenamePrefix = $batchKey !== '' ? 'roster-batch' : 'peserta-enrolled-'.$phase;
        } elseif ($filter !== '') {
            $rows = $rows->filter(function (Registration $r) use ($filter, $todayIso): bool {
                if ($this->schedule->isEnrolledRegistration($r)) {
                    return false;
                }
                if ($filter === 'active') {
                    return $this->schedule->isIntakeRegistration($r);
                }
                if ($filter === 'overdue') {
                    return $this->schedule->isOverdueIntake($r, $todayIso);
                }

                return $r->status === $filter;
            });
            $filenamePrefix = 'antrean-pendaftaran-dmi';
        } else {
            $filenamePrefix = 'pendaftaran';
        }

        return ['rows' => $rows, 'filenamePrefix' => $filenamePrefix];
    }

    /**
     * Tulis BOM + header + baris CSV ke handle terbuka (fopen/fclose urusan
     * pemanggil). Setiap sel melewati CertificateBundleService::csvCell
     * (netralisasi formula injection) persis seperti sebelumnya.
     *
     * @param  resource  $out
     * @param  iterable<Registration>  $rows
     */
    public function writeCsv($out, iterable $rows): void
    {
        // BOM agar Excel membaca UTF-8 (huruf beraksen & tanda rupiah) dengan benar.
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, [
            'Kode Registrasi', 'Tanggal Daftar', 'Nama Peserta', 'Email', 'WhatsApp',
            'Afiliasi', 'Program', 'Skema', 'Batch', 'Lokasi', 'Biaya (IDR)',
            'Status', 'Catatan Admin', 'User UID',
        ]);

        foreach ($rows as $registration) {
            fputcsv($out, array_map($this->bundles->csvCell(...), [
                $registration->reg_code,
                $registration->created_at?->format('Y-m-d H:i'),
                $registration->full_name,
                $registration->email,
                $registration->phone,
                $registration->affiliation,
                $registration->program_title,
                strtoupper((string) $registration->scheme),
                $registration->batch_label,
                $registration->batch_place,
                (int) $registration->total_price,
                $registration->status,
                $registration->admin_note,
                $registration->user_uid,
            ]));
        }
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Registration>
     */
    public function filteredRegistrations(string $status, string $q): \Illuminate\Database\Eloquent\Builder
    {
        $query = Registration::query();

        if (in_array($status, Registration::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($q !== '') {
            $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->whereRaw("reg_code LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("full_name LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("program_title LIKE ? ESCAPE '!'", [$needle]);
            });
        }

        return $query;
    }
}
