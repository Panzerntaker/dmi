<?php

namespace App\Services;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use Illuminate\Support\Collection;

/**
 * Helper jadwal batch, klasifikasi fase (upcoming/ongoing/past), deteksi antrean
 * lewat jadwal, serta pengelompokan roster peserta enrolled per batch.
 *
 * Semantik disamakan dengan `src/utils/batchSchedule.ts`.
 */
class BatchScheduleService
{
    private const MONTH_MAP = [
        'jan' => 1, 'januari' => 1, 'feb' => 2, 'februari' => 2, 'mar' => 3, 'maret' => 3,
        'apr' => 4, 'april' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'juni' => 6,
        'jul' => 7, 'juli' => 7, 'agu' => 8, 'agt' => 8, 'agustus' => 8, 'aug' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9, 'okt' => 10, 'oktober' => 10, 'oct' => 10,
        'nov' => 11, 'november' => 11, 'des' => 12, 'desember' => 12, 'dec' => 12,
    ];

    /**
     * @var array<string, ?array{startDate: string, endDate: string}>
     */
    private array $labelDateCache = [];

    public function todayIso(): string
    {
        return now('Asia/Jakarta')->toDateString();
    }

    public function isIsoDate(?string $value): bool
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }

    /**
     * Pisahkan awalan "Batch X" / "Gelombang Y" dari rentang tanggalnya.
     *
     * @return array{batchName: string, dateRange: string}
     */
    public function splitBatchLabel(string $label): array
    {
        $clean = preg_replace('/\s+/', ' ', trim($label)) ?? '';

        if (preg_match('/^((?:batch|gelombang)\s*[a-z0-9-]+)\s*(?:[·•|:\-–—]\s*)(.+)$/iu', $clean, $m) === 1) {
            return [
                'batchName' => trim($m[1]),
                'dateRange' => trim($m[2]),
            ];
        }

        return [
            'batchName' => '',
            'dateRange' => $clean,
        ];
    }

    /**
     * @return ?array{startDate: string, endDate: string}
     */
    public function parseBatchLabelDates(string $label): ?array
    {
        // Memo per instance (TODO100 #65/#70): fungsi murni atas label, dan
        // instance service hidup seumur satu request — halaman katalog
        // mem-parse label yang sama berulang kali (isFinished per batch +
        // klasifikasi fase). Cache tidak pernah keluar request.
        if (array_key_exists($label, $this->labelDateCache)) {
            return $this->labelDateCache[$label];
        }

        return $this->labelDateCache[$label] = $this->parseBatchLabelDatesUncached($label);
    }

    /**
     * @return ?array{startDate: string, endDate: string}
     */
    private function parseBatchLabelDatesUncached(string $label): ?array
    {
        $split = $this->splitBatchLabel($label);
        $clean = str_replace(['–', '—'], '-', $split['dateRange']);
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? '';

        if ($clean === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2})\s*-\s*(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})$/', $clean, $m) === 1) {
            $startDay = (int) $m[1];
            $endDay = (int) $m[2];
            $month = self::MONTH_MAP[strtolower($m[3])] ?? null;
            $year = (int) $m[4];

            if ($month !== null && $startDay >= 1 && $startDay <= 31 && $endDay >= 1 && $endDay <= 31) {
                return [
                    'startDate' => $this->toIsoDate($year, $month, $startDay),
                    'endDate' => $this->toIsoDate($year, $month, $endDay),
                ];
            }
        }

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s*-\s*(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})$/', $clean, $m) === 1) {
            $startDay = (int) $m[1];
            $startMonth = self::MONTH_MAP[strtolower($m[2])] ?? null;
            $endDay = (int) $m[3];
            $endMonth = self::MONTH_MAP[strtolower($m[4])] ?? null;
            $endYear = (int) $m[5];

            if ($startMonth !== null && $endMonth !== null) {
                $startYear = $startMonth > $endMonth ? $endYear - 1 : $endYear;

                return [
                    'startDate' => $this->toIsoDate($startYear, $startMonth, $startDay),
                    'endDate' => $this->toIsoDate($endYear, $endMonth, $endDay),
                ];
            }
        }

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})$/', $clean, $m) === 1) {
            $day = (int) $m[1];
            $month = self::MONTH_MAP[strtolower($m[2])] ?? null;
            $year = (int) $m[3];

            if ($month !== null && $day >= 1 && $day <= 31) {
                $iso = $this->toIsoDate($year, $month, $day);

                return ['startDate' => $iso, 'endDate' => $iso];
            }
        }

        return null;
    }

    /**
     * @return ?array{startDate: string, endDate: string}
     */
    public function resolveBatchDates(?ProgramBatch $batch): ?array
    {
        if ($batch === null) {
            return null;
        }

        if ($this->isIsoDate($batch->start_date) && $this->isIsoDate($batch->end_date)) {
            return [
                'startDate' => trim((string) $batch->start_date),
                'endDate' => trim((string) $batch->end_date),
            ];
        }

        return $this->parseBatchLabelDates((string) $batch->label);
    }

    /**
     * @return ?array{startDate: string, endDate: string}
     */
    public function resolveRegistrationBatchDates(Registration $reg): ?array
    {
        if ($this->isIsoDate($reg->batch_start_date) && $this->isIsoDate($reg->batch_end_date)) {
            return [
                'startDate' => trim((string) $reg->batch_start_date),
                'endDate' => trim((string) $reg->batch_end_date),
            ];
        }

        return $this->parseBatchLabelDates((string) $reg->batch_label);
    }

    /**
     * @param  ?array{startDate: string, endDate: string}  $dates
     */
    public function classifyBatchPhase(?array $dates, ?string $todayIso = null): string
    {
        if ($dates === null) {
            return 'upcoming';
        }

        $today = $todayIso ?? $this->todayIso();

        if ($today > $dates['endDate']) {
            return 'past';
        }

        if ($today >= $dates['startDate'] && $today <= $dates['endDate']) {
            return 'ongoing';
        }

        return 'upcoming';
    }

    public function isIntakeRegistration(Registration $reg): bool
    {
        return in_array($reg->status, [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED], true);
    }

    public function isEnrolledRegistration(Registration $reg): bool
    {
        return $reg->status === Registration::STATUS_PAID;
    }

    public function isOverdueIntake(Registration $reg, ?string $todayIso = null): bool
    {
        if (! $this->isIntakeRegistration($reg)) {
            return false;
        }

        return $this->classifyBatchPhase($this->resolveRegistrationBatchDates($reg), $todayIso) === 'past';
    }

    /**
     * Kunci kanonik per kelompok program + batch.
     */
    public function batchGroupKey(Registration $reg): string
    {
        return $reg->program_id.'__'.strtolower(trim((string) $reg->batch_label));
    }

    /**
     * Kelompokkan peserta `paid` (Enrolled) per program & batch, lalu urutkan: ongoing -> upcoming -> past.
     *
     * @param  Collection<int, Registration>  $registrations
     * @return array<int, array{
     *   key: string,
     *   programId: string,
     *   programTitle: string,
     *   scheme: string,
     *   batchLabel: string,
     *   batchPlace: string,
     *   startDate: string,
     *   endDate: string,
     *   phase: string,
     *   participants: array<int, Registration>
     * }>
     */
    public function groupEnrolledByBatch(Collection $registrations, ?string $todayIso = null): array
    {
        $today = $todayIso ?? $this->todayIso();
        $groups = [];

        foreach ($registrations as $reg) {
            if (! $this->isEnrolledRegistration($reg)) {
                continue;
            }

            $dates = $this->resolveRegistrationBatchDates($reg);
            $phase = $this->classifyBatchPhase($dates, $today);
            $key = $this->batchGroupKey($reg);

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'programId' => (string) $reg->program_id,
                    'programTitle' => (string) $reg->program_title,
                    'scheme' => (string) $reg->scheme,
                    'batchLabel' => (string) $reg->batch_label,
                    'batchPlace' => (string) $reg->batch_place,
                    'startDate' => $dates['startDate'] ?? '',
                    'endDate' => $dates['endDate'] ?? '',
                    'phase' => $phase,
                    'participants' => [],
                ];
            }

            $groups[$key]['participants'][] = $reg;
        }

        $phaseRank = ['ongoing' => 0, 'upcoming' => 1, 'past' => 2];

        $list = array_values($groups);
        usort($list, static function (array $a, array $b) use ($phaseRank): int {
            $rankDiff = ($phaseRank[$a['phase']] ?? 9) <=> ($phaseRank[$b['phase']] ?? 9);
            if ($rankDiff !== 0) {
                return $rankDiff;
            }

            if ($a['phase'] === 'past') {
                return strcmp($b['endDate'], $a['endDate']);
            }

            $aStart = $a['startDate'] !== '' ? $a['startDate'] : '9999-12-31';
            $bStart = $b['startDate'] !== '' ? $b['startDate'] : '9999-12-31';

            return strcmp($aStart, $bStart);
        });

        return $list;
    }

    public function findNextAvailableBatch(
        ?Program $program,
        string $currentBatchLabel,
        ?string $todayIso = null,
    ): ?ProgramBatch {
        if ($program === null) {
            return null;
        }

        $batches = $program->relationLoaded('batches') ? $program->batches : $program->batches()->get();
        if ($batches->isEmpty()) {
            return null;
        }

        $today = $todayIso ?? $this->todayIso();
        $currentClean = strtolower(trim($currentBatchLabel));
        $candidates = [];

        foreach ($batches as $batch) {
            if (strtolower(trim((string) $batch->label)) === $currentClean) {
                continue;
            }

            // TODO100 #81 (F-10): batch penuh bukan kandidat reschedule.
            if ((int) $batch->seats <= 0) {
                continue;
            }

            $dates = $this->resolveBatchDates($batch);
            if ($this->classifyBatchPhase($dates, $today) === 'past') {
                continue;
            }

            $candidates[] = [
                'batch' => $batch,
                'startDate' => $dates['startDate'] ?? '9999-12-31',
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static fn (array $a, array $b): int => strcmp($a['startDate'], $b['startDate']));

        return $candidates[0]['batch'];
    }

    private function toIsoDate(int $year, int $month, int $day): string
    {
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
