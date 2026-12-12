<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\Registration;

/**
 * Agregasi grup peserta enrolled untuk panel admin (ekstraksi verbatim dari
 * RegistrationAdminController::enrolled, wave-12 lane 6 — nol perubahan
 * perilaku: query, urutan sortir SQL-tanpa-ORDER-BY, cap 500, dan lookup
 * sertifikat satu-query dipertahankan persis).
 */
class EnrolledGroupService
{
    public function __construct(private readonly BatchScheduleService $schedule)
    {
    }


    private function likeNeedle(string $q): string
    {
        // wave-13: escape wildcard LIKE (! = escape char, ESCAPE '!' portable)
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
    }

    /**
     * @param  array<string, mixed>  $query  query string request (untuk paginator links)
     * @return array<string, mixed> seluruh kunci view admin.enrolled
     */
    public function enrolledPage(string $phase, string $programId, string $q, int $page, string $url, array $query): array
    {
        $todayIso = $this->schedule->todayIso();

        $programs = Program::query()->orderBy('title')->get();
        $programUnits = $programs->pluck('unit_group', 'id')->all();

        // OPFOR101-03: metadata grup dari agregat SQL per (program, batch,
        // fase-tanggal) — TIDAK memuat model peserta. Fase per grup dari
        // tanggal ISO bila valid, selain itu label batch (klasifikasi per
        // grup, identik groupEnrolledByBatch). Grouping kunci kanonik lama:
        // program_id + strtolower(trim(batch_label)).
        $groupRows = Registration::query()
            ->where('status', Registration::STATUS_PAID)
            ->selectRaw('program_id, program_title, scheme, batch_label, batch_place, batch_start_date, batch_end_date, COUNT(*) AS c')
            ->groupBy('program_id', 'program_title', 'scheme', 'batch_label', 'batch_place', 'batch_start_date', 'batch_end_date')
            ->get();

        $totalEnrolled = 0;
        $ongoingCount = 0;
        $upcomingCount = 0;
        $pastCount = 0;
        $programOptions = [];
        foreach ($programs as $p) {
            $programOptions[$p->id] = [
                'id' => $p->id,
                'code' => $p->reg_code,
                'title' => $p->title,
                'count' => 0,
            ];
        }

        // Tahap 1: daftar grup kanonik (satu baris per kunci lama).
        $canonical = [];
        foreach ($groupRows as $row) {
            $countRow = (int) $row->c;
            $totalEnrolled += $countRow;
            if (isset($programOptions[$row->program_id])) {
                $programOptions[$row->program_id]['count'] += $countRow;
            } else {
                $programOptions[$row->program_id] = [
                    'id' => $row->program_id,
                    'code' => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $row->program_title) ?: 'PRG', 0, 2)),
                    'title' => $row->program_title,
                    'count' => $countRow,
                ];
            }
            $hasIso = $this->schedule->isIsoDate($row->batch_start_date) && $this->schedule->isIsoDate($row->batch_end_date);
            $range = $hasIso
                ? ['startDate' => trim((string) $row->batch_start_date), 'endDate' => trim((string) $row->batch_end_date)]
                : $this->schedule->parseBatchLabelDates((string) $row->batch_label);
            $rowPhase = $this->schedule->classifyBatchPhase($range, $todayIso);

            if ($rowPhase === 'ongoing') {
                $ongoingCount += $countRow;
            } elseif ($rowPhase === 'upcoming') {
                $upcomingCount += $countRow;
            } else {
                $pastCount += $countRow;
            }

            $key = (string) $row->program_id.'__'.strtolower(trim((string) $row->batch_label));
            if (! isset($canonical[$key])) {
                $canonical[$key] = [
                    'key' => $key,
                    'programId' => (string) $row->program_id,
                    'programTitle' => (string) $row->program_title,
                    'scheme' => (string) $row->scheme,
                    'batchLabel' => (string) $row->batch_label,
                    'batchPlace' => (string) $row->batch_place,
                    'startDate' => $range['startDate'] ?? '',
                    'endDate' => $range['endDate'] ?? '',
                    'phase' => $rowPhase,
                    'count' => 0,
                    // Variasi tanggal dalam satu label: peserta tetap harus
                    // dimuat per varian saat grup tampil (lihat tahap 3).
                    'variants' => [],
                ];
            }
            $canonical[$key]['count'] += $countRow;
            $canonical[$key]['variants'][] = [
                'batch_start_date' => $row->batch_start_date,
                'batch_end_date' => $row->batch_end_date,
            ];
        }

        $allGroups = array_values($canonical);
        $phaseRank = ['ongoing' => 0, 'upcoming' => 1, 'past' => 2];
        usort($allGroups, static function (array $a, array $b) use ($phaseRank): int {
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

        $needle = strtolower($q);

        // Tahap 2: filter fase/program/q atas metadata GRUP (ringan).
        // q terhadap grup (judul/label/tempat) cocok -> semua peserta grup;
        // selain itu peserta hanya yang cocok q (dihitung query tahap 3).
        $filteredMeta = [];
        $visibleCount = 0;
        foreach ($allGroups as $group) {
            if ($programId !== 'all' && $group['programId'] !== $programId) {
                continue;
            }
            if ($phase === 'active' && ! in_array($group['phase'], ['ongoing', 'upcoming'], true)) {
                continue;
            }
            if (! in_array($phase, ['all', 'active'], true) && $group['phase'] !== $phase) {
                continue;
            }

            $groupMatches = true;
            if ($needle !== '') {
                $groupHaystack = strtolower($group['programTitle'].' '.$group['batchLabel'].' '.$group['batchPlace']);
                $groupMatches = str_contains($groupHaystack, $needle);
            }
            $group['qGroupMatch'] = $groupMatches;
            if ($groupMatches) {
                $visibleCount += $group['count'];
            }
            $filteredMeta[] = $group;
        }

        // Tahap 3a: bila q hanya cocok peserta (bukan grup), hitung peserta
        // cocok per grup untuk visibleCount & untuk membuang grup kosong.
        // Query agregat per grup — tetap tanpa memuat model.
        $qCounts = [];
        if ($needle !== '' && $filteredMeta !== []) {
            $onlyParticipantMatch = array_filter($filteredMeta, static fn (array $g): bool => ! $g['qGroupMatch']);
            if ($onlyParticipantMatch !== []) {
                $qRows = Registration::query()
                    ->where('status', Registration::STATUS_PAID)
                    ->where(function ($sub) use ($q): void {
                        $like = $this->likeNeedle($q);
                        $sub->whereRaw("reg_code LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("full_name LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("email LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("affiliation LIKE ? ESCAPE '!'", [$like]);
                    })
                    ->selectRaw('program_id, batch_label, COUNT(*) AS c')
                    ->groupBy('program_id', 'batch_label')
                    ->get();
                foreach ($qRows as $r) {
                    $qCounts[(string) $r->program_id.'__'.strtolower(trim((string) $r->batch_label))] = (int) $r->c;
                }
            }
        }

        $filteredMeta = array_values(array_filter($filteredMeta, function (array $g) use ($needle, $qCounts, &$visibleCount): bool {
            if ($needle === '' || $g['qGroupMatch']) {
                return true;
            }
            $c = $qCounts[$g['key']] ?? 0;
            if ($c === 0) {
                return false;
            }
            $visibleCount += $c;

            return true;
        }));

        // Paginasi grup SEBENARNYA: potong daftar grup dulu, peserta hanya
        // dimuat untuk irisan halaman ini. Cap peserta per halaman menjaga
        // HTML <5MB pada 20k (grup raksasa dipotong antar-halaman; urutan
        // peserta created_at DESC, reg_code DESC seperti sebelumnya).
        $perPage = 20;
        $participantsPerPageCap = 500;
        $totalGroups = count($filteredMeta);
        $groupPage = max(1, $page);
        $pageMeta = array_values(array_slice($filteredMeta, ($groupPage - 1) * $perPage, $perPage));

        $pageGroups = [];
        $loadedParticipants = 0;
        foreach ($pageMeta as $group) {
            $queryBuilder = Registration::query()
                ->where('status', Registration::STATUS_PAID)
                ->where('program_id', $group['programId'])
                ->whereRaw('TRIM(batch_label) = ?', [trim((string) $group['batchLabel'])]) // MARIA-P2-12: LOWER redundan di kolasi ci; TRIM() tetap untuk SQLite
                ->orderByDesc('created_at')->orderByDesc('reg_code');

            if ($needle !== '' && ! $group['qGroupMatch']) {
                $queryBuilder->where(function ($sub) use ($q): void {
                    $like = $this->likeNeedle($q);
                    $sub->whereRaw("reg_code LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("full_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("email LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("affiliation LIKE ? ESCAPE '!'", [$like]);
                });
            }

            $remainingCap = max(0, $participantsPerPageCap - $loadedParticipants);
            $group['participants'] = $queryBuilder->limit($remainingCap)->get()->all();
            $loadedParticipants += count($group['participants']);
            $group['split'] = $this->schedule->splitBatchLabel($group['batchLabel']);
            unset($group['qGroupMatch'], $group['variants'], $group['count']);
            $pageGroups[] = $group;
        }

        // TODO100 #16 (OPFOR101-03 residual): cert lookup di-scope ke peserta
        // halaman ini saja (<= peserta ter-load). Sebelumnya seluruh registry
        // sertifikat aktif dimuat tiap load. Pasangan holder/scheme ikut
        // di-scope karena key issuedCertKeys masih dipakai blade sebagai
        // fallback bila registration_code pada cert kosong.
        $issuedCertKeys = [];
        $issuedCertRegCodes = [];
        $pageRegCodes = [];
        $pageHolderPairs = [];
        foreach ($pageGroups as $group) {
            foreach ($group['participants'] ?? [] as $participant) {
                $pageRegCodes[] = strtoupper(trim((string) $participant->reg_code));
                $pageHolderPairs[] = [
                    strtolower(trim((string) $participant->full_name)),
                    strtolower(trim((string) $participant->program_title)),
                ];
            }
        }
        if ($pageRegCodes !== []) {
            // wave-13: chunk lookup agar bindings < batas driver (500 pasang
            // x2 + IN 500 bisa menembus 999 di SQLite lama).
            $certs = collect();
            foreach (array_chunk($pageHolderPairs, 200) as $chunkPairs) {
                $certs = $certs->merge(Certificate::query()
                    ->where('status', Certificate::STATUS_ACTIVE)
                    ->where(function ($query) use ($pageRegCodes, $chunkPairs): void {
                        $query->whereIn('registration_code', $pageRegCodes);
                        foreach ($chunkPairs as [$holderName, $holderScheme]) {
                            $query->orWhereRaw(
                                'LOWER(TRIM(holder)) = ? AND LOWER(TRIM(scheme)) = ?',
                                [$holderName, $holderScheme]
                            );
                        }
                    })
                    ->get(['holder', 'scheme', 'registration_code']));
            }
            foreach ($certs as $cert) {
                $issuedCertKeys[strtolower(trim((string) $cert->holder)).'__'.strtolower(trim((string) $cert->scheme))] = true;
                if (! empty($cert->registration_code)) {
                    $issuedCertRegCodes[strtoupper(trim((string) $cert->registration_code))] = true;
                }
            }
        }

        $groupsPaginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $pageGroups,
            $totalGroups,
            $perPage,
            $groupPage,
            ['path' => $url, 'query' => $query]
        );

        return [
            'groups' => $pageGroups,
            'groupsPaginator' => $groupsPaginator,
            'phase' => $phase,
            'programId' => $programId,
            'q' => $q,
            'totalEnrolled' => $totalEnrolled,
            'activeEnrolledCount' => $ongoingCount + $upcomingCount,
            'ongoingCount' => $ongoingCount,
            'upcomingCount' => $upcomingCount,
            'pastCount' => $pastCount,
            'programOptions' => array_values($programOptions),
            'visibleCount' => $visibleCount,
            'programUnits' => $programUnits,
            'issuedCertKeys' => $issuedCertKeys,
            'issuedCertRegCodes' => $issuedCertRegCodes,
        ];
    }
}
