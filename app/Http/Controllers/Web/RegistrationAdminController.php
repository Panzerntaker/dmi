<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BatchScheduleService;
use App\Services\CertificateBundleService;
use App\Services\SeatQuotaService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin web — domain registration (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class RegistrationAdminController extends Controller
{
    public function __construct(
        private readonly BatchScheduleService $schedule,
        private readonly SeatQuotaService $seats,
        private readonly CertificateBundleService $bundles,
        private readonly AuditLogger $audit,
    ) {}

    public function registrations(Request $request): View|RedirectResponse
    {
        $rawFilter = trim((string) $request->query('filter', ''));
        $legacyStatus = trim((string) $request->query('status', ''));
        $q = trim((string) $request->query('q', ''));

        if ($rawFilter === '' && $legacyStatus !== '') {
            if ($legacyStatus === Registration::STATUS_PAID) {
                return redirect()->route('admin.enrolled', array_filter(['q' => $q !== '' ? $q : null]));
            }
            $rawFilter = $legacyStatus;
        }

        $filter = in_array($rawFilter, ['active', 'overdue', 'pending', 'confirmed', 'cancelled'], true)
            ? $rawFilter
            : 'active';

        $todayIso = $this->schedule->todayIso();
        $programs = Program::query()->with('batches')->get()->keyBy('id');

        // OPFOR81-06: kartu hitung banner tetap agregat ringan atas kolom
        // tanggal batch (tanpa memuat model pendaftaran), sedangkan daftar
        // halaman dimuat per halaman dari SQL — bukan ->get() semua baris.
        $intakeDates = Registration::query()
            ->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED])
            ->selectRaw("COALESCE(NULLIF(TRIM(batch_start_date), ''), '') AS bs, COALESCE(NULLIF(TRIM(batch_end_date), ''), '') AS be, batch_label")
            ->get();
        $activeIntakeCount = Registration::query()
            ->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED])
            ->count();
        $overdueIntakeCount = $intakeDates->filter(function ($dates) use ($todayIso): bool {
            $range = $dates->bs !== '' && $dates->be !== ''
                ? ['startDate' => $dates->bs, 'endDate' => $dates->be]
                : $this->schedule->parseBatchLabelDates((string) $dates->batch_label);

            return $this->schedule->classifyBatchPhase($range, $todayIso) === 'past';
        })->count();

        // OPFOR101-03: banner dihitung dari agregat count per grup (tanpa
        // memuat model peserta). Fase per grup ditentukan dari tanggal ISO
        // bila ada, selain itu label batch — klasifikasi per grup, bukan
        // per baris peserta.
        $activeEnrolledCount = 0;
        $enrolledGroupRows = Registration::query()
            ->where('status', Registration::STATUS_PAID)
            ->selectRaw('program_id, batch_label, batch_start_date, batch_end_date, COUNT(*) AS c')
            ->groupBy('program_id', 'batch_label', 'batch_start_date', 'batch_end_date')
            ->get();
        foreach ($enrolledGroupRows as $grow) {
            $hasIso = $this->schedule->isIsoDate($grow->batch_start_date) && $this->schedule->isIsoDate($grow->batch_end_date);
            $range = $hasIso
                ? ['startDate' => trim((string) $grow->batch_start_date), 'endDate' => trim((string) $grow->batch_end_date)]
                : $this->schedule->parseBatchLabelDates((string) $grow->batch_label);
            $phase = $this->schedule->classifyBatchPhase($range, $todayIso);
            if ($phase === 'ongoing' || $phase === 'upcoming') {
                $activeEnrolledCount += (int) $grow->c;
            }
        }

        $perPage = 50;

        $query = Registration::query();

        // Filter status & pencarian di SQL; filter fase jadwal (active/
        // overdue) disaring per potongan setelah klasifikasi batch di PHP,
        // tetapi pengambilan tetap berhalaman (lihat di bawah).
        if ($filter === 'active') {
            $query->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED]);
        } elseif (in_array($filter, ['pending', 'confirmed', 'cancelled'], true)) {
            $query->where('status', $filter);
        }

        if ($q !== '') {
            $needle = '%'.$q.'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('reg_code', 'like', $needle)
                    ->orWhere('full_name', 'like', $needle)
                    ->orWhere('email', 'like', $needle)
                    ->orWhere('program_title', 'like', $needle)
                    ->orWhere('batch_label', 'like', $needle);
            });
        }

        $page = max(1, (int) $request->query('page', 1));

        if ($filter === 'overdue') {
            // Overdue bergantung tanggal batch per baris (kolom ISO bila ada,
            // selain itu label): saring per potongan 200 sampai halaman
            // terpenuhi. OPFOR101-02: PK tabel ini `reg_code` (string), bukan
            // `id` — chunkByIdDesc('reg_code') wajib; 'id' selalu 500.
            // Urutan halaman dipertahankan DESC reg_code (deterministik).
            $filteredPage = collect();
            $offset = ($page - 1) * $perPage;
            $seen = 0;
            $overdueTotal = 0;

            $clone = (clone $query)->where('status', '!=', Registration::STATUS_PAID);
            $clone->chunkByIdDesc(200, function ($rows) use (&$filteredPage, &$seen, &$overdueTotal, $offset, $perPage, $todayIso): void {
                foreach ($rows as $r) {
                    if (! $this->schedule->isOverdueIntake($r, $todayIso)) {
                        continue;
                    }
                    $overdueTotal++;
                    if ($seen >= $offset && $filteredPage->count() < $perPage) {
                        $filteredPage->push($r);
                    }
                    $seen++;
                }
            }, 'reg_code');

            // Kembalikan paginator agar blade links() bekerja sama seperti
            // filter lain (sebelumnya Collection -> links tidak ter-render).
            $filtered = new \Illuminate\Pagination\LengthAwarePaginator(
                $filteredPage->values(),
                $overdueTotal,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            $filtered = $query->where('status', '!=', Registration::STATUS_PAID)
                ->orderByDesc('created_at')->orderByDesc('reg_code')
                ->paginate($perPage, ['*'], 'page', $page);
        }

        $pageRows = $filtered instanceof \Illuminate\Contracts\Pagination\Paginator && method_exists($filtered, 'getCollection')
            ? $filtered->getCollection()
            : $filtered;

        $rowMeta = [];
        foreach ($pageRows as $r) {
            $overdue = $this->schedule->isOverdueIntake($r, $todayIso);
            $phase = $this->schedule->classifyBatchPhase($this->schedule->resolveRegistrationBatchDates($r), $todayIso);
            $nextBatch = $overdue
                ? $this->schedule->findNextAvailableBatch($programs->get($r->program_id), (string) $r->batch_label, $todayIso)
                : null;
            $rowMeta[$r->reg_code] = [
                'overdue' => $overdue,
                'phase' => $phase,
                'nextBatch' => $nextBatch,
            ];
        }

        return view('admin.registrations', [
            'registrations' => $pageRows,
            'registrationsPaginator' => $filtered instanceof \Illuminate\Contracts\Pagination\Paginator ? $filtered : null,
            'filter' => $filter,
            'q' => $q,
            'statuses' => Registration::STATUSES,
            'activeIntakeCount' => $activeIntakeCount,
            'overdueIntakeCount' => $overdueIntakeCount,
            'activeEnrolledCount' => $activeEnrolledCount,
            'rowMeta' => $rowMeta,
        ]);
    }

    public function enrolled(Request $request): View
    {
        $rawPhase = trim((string) $request->query('phase', 'all'));
        $phase = in_array($rawPhase, ['all', 'active', 'ongoing', 'upcoming', 'past'], true) ? $rawPhase : 'all';
        $programId = trim((string) $request->query('programId', 'all')) ?: 'all';
        $q = trim((string) $request->query('q', ''));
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
                        $like = '%'.$q.'%';
                        $sub->where('reg_code', 'like', $like)
                            ->orWhere('full_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like)
                            ->orWhere('affiliation', 'like', $like);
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
        $groupPage = max(1, (int) $request->query('page', 1));
        $pageMeta = array_values(array_slice($filteredMeta, ($groupPage - 1) * $perPage, $perPage));

        $pageGroups = [];
        $loadedParticipants = 0;
        foreach ($pageMeta as $group) {
            $query = Registration::query()
                ->where('status', Registration::STATUS_PAID)
                ->where('program_id', $group['programId'])
                ->whereRaw('LOWER(TRIM(batch_label)) = ?', [strtolower(trim($group['batchLabel']))])
                ->orderByDesc('created_at')->orderByDesc('reg_code');

            if ($needle !== '' && ! $group['qGroupMatch']) {
                $query->where(function ($sub) use ($q): void {
                    $like = '%'.$q.'%';
                    $sub->where('reg_code', 'like', $like)
                        ->orWhere('full_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('affiliation', 'like', $like);
                });
            }

            $remainingCap = max(0, $participantsPerPageCap - $loadedParticipants);
            if ($group['qGroupMatch'] || $needle === '') {
                $group['participants'] = $query->limit($remainingCap)->get()->all();
            } else {
                $group['participants'] = $query->get()->all();
            }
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
            $certs = Certificate::query()
                ->where('status', Certificate::STATUS_ACTIVE)
                ->where(function ($query) use ($pageRegCodes, $pageHolderPairs): void {
                    $query->whereIn('registration_code', $pageRegCodes);
                    foreach ($pageHolderPairs as [$holderName, $holderScheme]) {
                        $query->orWhereRaw(
                            'LOWER(TRIM(holder)) = ? AND LOWER(TRIM(scheme)) = ?',
                            [$holderName, $holderScheme]
                        );
                    }
                })
                ->get(['holder', 'scheme', 'registration_code']);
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
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('admin.enrolled', [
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
        ]);
    }

    /**
     * Ekspor CSV pendaftaran sesuai filter aktif (GET /admin/pendaftaran/ekspor).
     */
    public function exportRegistrations(Request $request): StreamedResponse
    {
        $scope = trim((string) $request->query('scope', ''));
        $filter = trim((string) $request->query('filter', ''));
        $status = trim((string) $request->query('status', ''));
        $q = trim((string) $request->query('q', ''));
        $phase = trim((string) $request->query('phase', 'all'));
        $programId = trim((string) $request->query('programId', 'all'));
        $batchKey = trim((string) $request->query('batchKey', ''));

        $todayIso = $this->schedule->todayIso();
        $rows = $this->filteredRegistrations($status, $q)->orderByDesc('created_at')->get();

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
            })->values();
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
            })->values();
            $filenamePrefix = 'antrean-pendaftaran-dmi';
        } else {
            $filenamePrefix = 'pendaftaran';
        }

        $filename = $filenamePrefix.'-'.now()->format('Ymd-His').'.csv';

        Log::info('registration.exported', [
            'uid' => (string) $request->user()?->uid,
            'ip' => $request->ip(),
            'scope' => $scope !== '' ? $scope : 'all',
            'filter' => $filter,
            'batchKey' => $batchKey,
            'count' => $rows->count(),
            'filename' => $filename,
        ]);

        $this->audit->record('registration.exported', 'registration', null, [], [], [
            'scope' => $scope !== '' ? $scope : 'all',
            'filter' => $filter,
            'batchKey' => $batchKey,
            'rows' => $rows->count(),
            'filename' => $filename,
        ]);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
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

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Registration>
     */
    private function filteredRegistrations(string $status, string $q): \Illuminate\Database\Eloquent\Builder
    {
        $query = Registration::query();

        if (in_array($status, Registration::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($q !== '') {
            $needle = '%'.$q.'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('reg_code', 'like', $needle)
                    ->orWhere('full_name', 'like', $needle)
                    ->orWhere('email', 'like', $needle)
                    ->orWhere('program_title', 'like', $needle);
            });
        }

        return $query;
    }

    public function updateRegistration(Request $request, string $regCode): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Registration::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        $previousStatus = '';
        $previousNote = '';
        $registration = DB::transaction(function () use ($regCode, $data, &$previousStatus, &$previousNote): Registration {
            $registration = Registration::query()->whereKey($regCode)->lockForUpdate()->firstOrFail();
            $previousStatus = $registration->status;
            $previousNote = (string) $registration->admin_note;

            $registration->status = $data['status'];
            $registration->admin_note = trim((string) ($data['admin_note'] ?? ''));
            $registration->save();

            // Menyamakan perilaku panel web dengan API: cancel mengembalikan kursi, reaktivasi mengklaim ulang.
            $this->seats->syncForStatusTransition(
                $registration->program_id,
                $registration->batch_label,
                $previousStatus,
                $registration->status,
            );

            return $registration;
        });

        $this->audit->record(
            'registration.status_changed',
            'registration',
            $registration->reg_code,
            ['status' => $previousStatus, 'admin_note' => $previousNote],
            ['status' => $registration->status, 'admin_note' => (string) $registration->admin_note],
        );

        if ($data['status'] === Registration::STATUS_PAID && $previousStatus !== Registration::STATUS_PAID) {
            return back()->with('status', $registration->full_name.' ditandai Lunas dan dipindahkan ke Peserta Enrolled ('.$registration->batch_label.').');
        }

        if ($previousStatus === Registration::STATUS_PAID && $data['status'] !== Registration::STATUS_PAID) {
            return back()->with('status', $registration->full_name.' dikembalikan ke Antrean Pendaftaran.');
        }

        return back()->with('status', 'Pendaftaran '.$registration->reg_code.' diperbarui menjadi '.$data['status'].'.');
    }

    public function rescheduleRegistration(Request $request, string $regCode): RedirectResponse
    {
        $request->validate([
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        $todayIso = $this->schedule->todayIso();
        $movedToLabel = null;
        $participantName = '';

        DB::transaction(function () use ($request, $regCode, $todayIso, &$movedToLabel, &$participantName): void {
            $registration = Registration::query()->whereKey($regCode)->lockForUpdate()->firstOrFail();
            $participantName = $registration->full_name;
            $program = Program::query()->with('batches')->find($registration->program_id);
            $nextBatch = $this->schedule->findNextAvailableBatch($program, (string) $registration->batch_label, $todayIso);

            if ($nextBatch === null) {
                throw ValidationException::withMessages([
                    'reschedule' => 'Belum ada batch aktif berikutnya pada program ini. Tambahkan batch baru di Katalog & Batch.',
                ]);
            }

            $oldLabel = $registration->batch_label;

            // Hanya baris yang benar-benar MEMEGANG kursi (pending/confirmed/
            // paid) yang boleh memindahkan kursi. Dulu kondisinya
            // `!= CANCELLED`, sehingga baris `expired` — yang kursinya sudah
            // dikembalikan scheduler — ikut mengklaim kursi batch baru dan
            // melepas kursi batch lama untuk kedua kalinya (kursi hantu).
            if (in_array($registration->status, Registration::HOLDING_STATUSES, true)) {
                $this->seats->claimSeat($nextBatch);
                $this->seats->releaseSeats($registration->program_id, $oldLabel);
            }

            $nextDates = $this->schedule->resolveBatchDates($nextBatch);
            $existingNote = trim((string) ($request->input('admin_note') ?? $registration->admin_note));
            $suffix = 'Reschedule dari '.$oldLabel.' ke '.$nextBatch->label;
            $updatedNote = $existingNote !== ''
                ? (str_contains($existingNote, $suffix) ? $existingNote : $existingNote.' | '.$suffix)
                : $suffix;

            $registration->batch_label = $nextBatch->label;
            $registration->batch_place = $nextBatch->place;
            $registration->batch_start_date = $nextDates['startDate'] ?? null;
            $registration->batch_end_date = $nextDates['endDate'] ?? null;
            $registration->admin_note = $updatedNote;
            $registration->save();

            $movedToLabel = $nextBatch->label;
        });

        return back()->with('status', $participantName.' dipindahkan ke batch '.$movedToLabel.'.');
    }

}
