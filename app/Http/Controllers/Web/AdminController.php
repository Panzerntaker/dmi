<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Inquiry;
use App\Models\Partner;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BatchScheduleService;
use App\Services\CertificateBundleService;
use App\Services\IdentifierService;
use App\Services\PartnerLogoStorageService;
use App\Services\ProgramDeletionGuard;
use App\Services\SeatQuotaService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin berbasis form POST/PATCH + session, bukan fetch JSON.
 * Setiap aksi mengembalikan redirect dengan flash status agar aman dari
 * pengiriman ganda (POST/Redirect/GET).
 */
class AdminController extends Controller
{
    public function __construct(
        private readonly IdentifierService $ids,
        private readonly BatchScheduleService $schedule,
        private readonly SeatQuotaService $seats,
        private readonly PartnerLogoStorageService $logoStorage,
        private readonly CertificateBundleService $bundles,
        private readonly AuditLogger $audit,
    ) {}

    public function dashboard(): View
    {
        return view('admin.dashboard', [
            'counts' => [
                'registrations' => Registration::query()->count(),
                'pending' => Registration::query()->where('status', Registration::STATUS_PENDING)->count(),
                'certificates' => Certificate::query()->where('status', Certificate::STATUS_ACTIVE)->count(),
                'certificates_total' => Certificate::query()->count(),
                'inquiries' => Inquiry::query()->where('status', Inquiry::STATUS_NEW)->count(),
                'programs' => Program::query()->where('active', true)->count(),
            ],
            'revenue' => (int) Registration::query()
                ->where('status', Registration::STATUS_PAID)
                ->sum('total_price'),
            'latestRegistrations' => Registration::query()->latest('created_at')->limit(6)->get(),
            'latestInquiries' => Inquiry::query()->latest('created_at')->limit(5)->get(),
        ]);
    }

    public function auditLog(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $action = trim((string) $request->query('action', ''));

        $logs = AuditLog::query()
            ->when($q !== '', function ($query) use ($q): void {
                $needle = '%'.$q.'%';
                $query->where(function ($sub) use ($needle): void {
                    $sub->where('actor_email', 'like', $needle)
                        ->orWhere('target_id', 'like', $needle)
                        ->orWhere('action', 'like', $needle);
                });
            })
            ->when($action !== '', fn ($query) => $query->where('action', $action))
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $actions = AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        return view('admin.audit', [
            'logs' => $logs,
            'q' => $q,
            'action' => $action,
            'actions' => $actions,
        ]);
    }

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

    public function certificates(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $batchFilter = trim((string) $request->query('batch', 'all')) ?: 'all';
        $programs = Program::query()->orderBy('title')->get();
        $programBatches = ProgramBatch::query()
            ->with('program:id,title')
            ->orderBy('program_id')
            ->orderBy('sort_order')
            ->get();

        $prefillRegCode = strtoupper(trim((string) $request->query('regCode', '')));
        $matchedReg = $prefillRegCode !== ''
            ? Registration::query()->whereKey($prefillRegCode)->first()
            : null;

        $prefillHolder = trim((string) $request->query('holder', $matchedReg?->full_name ?? ''));
        $prefillScheme = trim((string) $request->query('scheme', $matchedReg?->program_title ?? ''));
        $prefillUnitGroup = trim((string) $request->query('unitGroup', ''));
        $prefillBatchLabel = trim((string) $request->query('batchLabel', $matchedReg?->batch_label ?? ''));
        $prefillBatchId = $request->query('batchId') !== null
            ? (int) $request->query('batchId')
            : null;

        if ($prefillBatchId === null && $prefillBatchLabel !== '') {
            $prefillProg = $matchedReg?->program_id
                ?? $programs->firstWhere('title', $prefillScheme)?->id;
            if ($prefillProg) {
                $prefillBatchId = ProgramBatch::query()
                    ->where('program_id', $prefillProg)
                    ->where('label', $prefillBatchLabel)
                    ->value('id');
            }
        }

        $defaultProgram = $programs->firstWhere('title', $prefillScheme)
            ?? $programs->firstWhere('scheme', 'bnsp')
            ?? $programs->first();

        $schemeValue = $prefillScheme !== '' ? $prefillScheme : (string) ($defaultProgram?->title ?? 'Business Intelligence Analyst');
        $unitGroupValue = $prefillUnitGroup !== '' ? $prefillUnitGroup : (string) ($defaultProgram?->unit_group ?? 'J.62DMI00');
        $regCode = (string) ($defaultProgram?->reg_code ?? 'BI');

        $suggestedCertId = $this->ids->makeCertificateId(
            $regCode,
            null,
            Certificate::query()->count() + 1,
        );

        // TODO100 #95: dulu membaca config('dmi.team') yang tidak ada di
        // config/dmi.php (selalu []) — cabang mati. Opsi asesor murni DB.
        $dbAssessors = Certificate::query()
            ->select('assessor')
            ->distinct()
            ->pluck('assessor');

        $assessorOptions = $dbAssessors
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $query = $this->filteredCertificatesQuery($batchFilter, $q);

        return view('admin.certificates', [
            'certificates' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'programs' => $programs,
            'programBatches' => $programBatches,
            'batchFilterOptions' => $this->certificateBatchFilterOptions($programBatches),
            'batchFilter' => $batchFilter,
            'q' => $q,
            'suggestedCertId' => $suggestedCertId,
            'prefill' => [
                'holder' => $prefillHolder,
                'scheme' => $schemeValue,
                'unitGroup' => $unitGroupValue,
                'issued' => now()->toDateString(),
                'regBnsp' => 'MET.000.002121.2023',
                'batchId' => $prefillBatchId,
                'batchLabel' => $prefillBatchLabel,
                'registrationCode' => $prefillRegCode,
            ],
            'assessorOptions' => $assessorOptions,
        ]);
    }

    public function exportCertificateBundle(Request $request): BinaryFileResponse
    {
        $batchFilter = trim((string) $request->query('batch', 'all')) ?: 'all';
        $q = trim((string) $request->query('q', ''));

        $rows = $this->filteredCertificatesQuery($batchFilter, $q)
            ->orderByDesc('issued')
            ->orderByDesc('created_at')
            ->get();

        $uid = (string) $request->user()?->uid;
        $bundle = $this->bundles->buildZipBundle($rows, $batchFilter, $q, $uid);

        Log::info('certificate.exported', [
            'uid' => $uid,
            'ip' => $request->ip(),
            'batch' => $batchFilter,
            'q' => $q,
            'count' => $rows->count(),
            'filename' => $bundle['filename'],
        ]);

        $this->audit->record('certificate.exported', 'certificate', null, [], [], [
            'batch' => $batchFilter,
            'q' => $q,
            'rows' => $rows->count(),
            'filename' => $bundle['filename'],
        ]);

        return response()
            ->download($bundle['path'], $bundle['filename'], ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    /**
     * Pratinjau cap integritas untuk formulir admin.
     *
     * Cap v2 = HMAC dengan kunci server atas payload yang memuat nama pemegang,
     * masa berlaku, dan status, sehingga tidak bisa dihitung di peramban.
     * Formulir meminta nilainya ke sini agar yang ditampilkan benar-benar sama
     * dengan yang nanti tercetak.
     */
    public function previewCertificateDigest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'certId' => ['required', 'string', 'max:64'],
            'holder' => ['required', 'string', 'max:160'],
            'scheme' => ['nullable', 'string', 'max:160'],
            'unitGroup' => ['nullable', 'string', 'max:64'],
            'issued' => ['required', 'date'],
            'validLabel' => ['nullable', 'string', 'max:64'],
            'regBnsp' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'in:active,revoked'],
        ]);

        $certificate = new Certificate([
            'cert_id' => (string) $data['certId'],
            'holder' => (string) $data['holder'],
            'scheme' => (string) ($data['scheme'] ?? ''),
            'unit_group' => (string) ($data['unitGroup'] ?? ''),
            'valid_label' => (string) ($data['validLabel'] ?? ''),
            'reg_bnsp' => (string) ($data['regBnsp'] ?? ''),
            'status' => (string) ($data['status'] ?? Certificate::STATUS_ACTIVE),
        ]);
        $certificate->issued = Carbon::parse((string) $data['issued'])->toDateString();

        /** @var \App\Services\VerificationSecurityService $security */
        $security = app(\App\Services\VerificationSecurityService::class);
        $hex = $security->certificateDigestHex($certificate);

        return response()->json([
            'digest' => $hex,
            'grouped' => $security->formatGroupedDigest($hex),
            'version' => \App\Services\VerificationSecurityService::DIGEST_VERSION,
        ]);
    }

    public function storeCertificate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'certId' => ['required', 'string', 'max:32'],
            'holder' => ['required', 'string', 'min:2', 'max:120'],
            'scheme' => ['required', 'string', 'max:140'],
            'unitGroup' => ['nullable', 'string', 'max:40'],
            'issued' => ['required', 'date_format:Y-m-d'],
            'assessor' => ['required', 'string', 'max:120'],
            'regBnsp' => ['required', 'string', 'max:60'],
            'batchId' => ['nullable', 'integer', 'exists:program_batches,id'],
            'batchLabel' => ['nullable', 'string', 'max:100'],
            'registrationCode' => ['nullable', 'string', 'max:40'],
        ]);

        $certId = strtoupper(trim($data['certId']));

        $validator = Validator::make(['certId' => $certId], [
            'certId' => ['regex:'.$this->ids->certificateIdPattern()],
        ], [
            'certId.regex' => 'Format ID sertifikat harus DMI-BNSP-YYYY-XX-NNNN-XXXXXXXX.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $meta = $this->bundles->resolveIssueMetadata(
            isset($data['batchId']) && $data['batchId'] !== '' ? (int) $data['batchId'] : null,
            $data['batchLabel'] ?? null,
            $data['registrationCode'] ?? null,
        );

        $existing = Certificate::query()->find($certId);

        $payload = [
            'holder' => trim($data['holder']),
            'scheme' => trim($data['scheme']),
            'unit_group' => trim((string) ($data['unitGroup'] ?? '')),
            'issued' => $data['issued'],
            'issued_label' => $this->ids->formatIndonesianDate($data['issued']),
            'valid_label' => $this->ids->formatIndonesianDate($this->ids->addYearsIso($data['issued'], 3)),
            'assessor' => trim($data['assessor']),
            'reg_bnsp' => trim($data['regBnsp']),
            'tuk' => Certificate::DEFAULT_TUK,
            'lsp' => Certificate::DEFAULT_LSP,
        ] + $meta;

        if ($existing !== null) {
            $existing->fill($payload)->save();

            return back()->with('status', 'Sertifikat '.$certId.' diperbarui.');
        }

        Certificate::create($payload + [
            'cert_id' => $certId,
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => (string) $request->user()?->uid,
        ]);

        return back()->with('status', 'Sertifikat '.$certId.' diterbitkan.');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Certificate>
     */
    private function filteredCertificatesQuery(string $batchFilter, string $q): \Illuminate\Database\Eloquent\Builder
    {
        $query = Certificate::query();

        if ($batchFilter === 'none') {
            $query->whereNull('batch_id')->where(function ($sub): void {
                $sub->whereNull('batch_label')->orWhere('batch_label', '');
            });
        } elseif (str_starts_with($batchFilter, 'batch:')) {
            $batchId = (int) substr($batchFilter, 6);
            if ($batchId > 0) {
                $query->where('batch_id', $batchId);
            }
        } elseif (str_starts_with($batchFilter, 'label:')) {
            $label = substr($batchFilter, 6);
            if ($label !== '') {
                $query->where('batch_label', $label);
            }
        }

        if ($q !== '') {
            $needle = '%'.$q.'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('cert_id', 'like', $needle)
                    ->orWhere('holder', 'like', $needle)
                    ->orWhere('scheme', 'like', $needle)
                    ->orWhere('batch_label', 'like', $needle)
                    ->orWhere('registration_code', 'like', $needle);
            });
        }

        return $query;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProgramBatch>  $programBatches
     * @return list<array{key: string, label: string}>
     */
    private function certificateBatchFilterOptions(\Illuminate\Support\Collection $programBatches): array
    {
        $options = [];
        $seenLabels = [];

        foreach ($programBatches as $batch) {
            $progTitle = $batch->program?->title ?? $batch->program_id;
            $options[] = [
                'key' => 'batch:'.$batch->id,
                'label' => $progTitle.' — '.$batch->label,
            ];
            $seenLabels[strtolower(trim((string) $batch->label))] = true;
        }

        $legacyLabels = Certificate::query()
            ->whereNotNull('batch_label')
            ->where('batch_label', '!=', '')
            ->distinct()
            ->orderBy('batch_label')
            ->pluck('batch_label');

        foreach ($legacyLabels as $label) {
            $clean = trim((string) $label);
            if ($clean === '' || isset($seenLabels[strtolower($clean)])) {
                continue;
            }
            $options[] = [
                'key' => 'label:'.$clean,
                'label' => $clean,
            ];
        }

        $hasUntagged = Certificate::query()
            ->whereNull('batch_id')
            ->where(function ($sub): void {
                $sub->whereNull('batch_label')->orWhere('batch_label', '');
            })
            ->exists();

        if ($hasUntagged) {
            $options[] = [
                'key' => 'none',
                'label' => 'Tanpa Batch / Arsip Lama (—)',
            ];
        }

        return $options;
    }

    public function updateCertificate(Request $request, string $certId): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Certificate::STATUSES)],
        ]);

        $certificate = Certificate::query()->findOrFail(strtoupper($certId));
        $certificate->status = $data['status'];
        $certificate->save();

        return back()->with('status', 'Status sertifikat '.$certificate->cert_id.' menjadi '.$data['status'].'.');
    }

    /**
     * Path admin yang tidak dikenal.
     *
     * Dipakai catch-all agar tamu selalu mendapat 302 ke halaman masuk dan
     * pengguna login non-admin selalu 404 — sama seperti path yang benar-benar
     * ada. Dengan begitu keberadaan route admin tidak bisa dipetakan.
     */
    public function notFound(): never
    {
        abort(404);
    }

    public function inquiries(Request $request): View
    {
        $status = trim((string) $request->query('status', ''));
        $query = Inquiry::query();

        if (in_array($status, Inquiry::STATUSES, true)) {
            $query->where('status', $status);
        }

        $inquiryStatusCounts = Inquiry::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return view('admin.inquiries', [
            'inquiries' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'statuses' => Inquiry::STATUSES,
            'status' => $status,
            'inquiryCounts' => [
                'all' => array_sum($inquiryStatusCounts),
                'new' => (int) ($inquiryStatusCounts[Inquiry::STATUS_NEW] ?? 0),
                'in_progress' => (int) ($inquiryStatusCounts[Inquiry::STATUS_IN_PROGRESS] ?? 0),
                'resolved' => (int) ($inquiryStatusCounts[Inquiry::STATUS_RESOLVED] ?? 0),
            ],
            'admins' => Admin::query()->orderBy('created_at')->get(),
        ]);
    }

    public function updateInquiry(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Inquiry::STATUSES)],
        ]);

        $inquiry = Inquiry::query()->findOrFail($id);
        $inquiry->status = $data['status'];
        $inquiry->save();

        return back()->with('status', 'Pesan '.$inquiry->id.' ditandai '.$data['status'].'.');
    }

    public function storeAdmin(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'label' => ['required', 'string', 'max:120'],
            'uid' => ['nullable', 'string', 'max:128'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null && empty(trim((string) ($data['uid'] ?? '')))) {
            throw ValidationException::withMessages([
                'email' => 'Email belum terdaftar sebagai akun pengguna. Minta pengguna mendaftar di /masuk terlebih dahulu atau isi UID.',
            ]);
        }

        $uid = $user?->uid ?: trim((string) $data['uid']);

        if (Admin::query()->where('email', $email)->orWhere('uid', $uid)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Akun ini sudah terdaftar dalam allowlist administrator.',
            ]);
        }

        DB::transaction(function () use ($uid, $email, $data, $request, $user): void {
            Admin::create([
                'uid' => $uid,
                'email' => $email,
                'label' => trim((string) $data['label']),
                'added_by' => (string) ($request->user()?->email ?: $request->user()?->uid),
            ]);

            if ($user !== null) {
                $user->forceFill(['role' => User::ROLE_ADMIN])->save();
            }
        });

        $this->audit->record('admin.granted', 'admin', $email, [], [
            'uid' => $uid,
            'email' => $email,
            'label' => trim((string) $data['label']),
        ]);

        return back()->with('status', 'Administrator '.$email.' ditambahkan ke daftar akses.');
    }

    public function destroyAdmin(Request $request, string $uid): RedirectResponse
    {
        $current = $request->user();

        if ($uid === 'super-admin-bootstrap' || ($current !== null && $current->uid === $uid)) {
            return back()->withErrors([
                'admin' => 'Anda tidak dapat mencabut akses administrator utama atau akun Anda sendiri.',
            ]);
        }

        $admin = Admin::query()->where('uid', $uid)->firstOrFail();

        DB::transaction(function () use ($admin, $current): void {
            $admin->delete();

            // Hanya uid. Mencocokkan email di sini men-demote akun yang
            // emailnya kebetulan sama dengan baris allowlist uid lain —
            // sumber kebenaran kedua yang sudah ditutup di login dan register.
            $user = User::query()->where('uid', $admin->uid)->first();
            if ($user !== null && ($current === null || $user->getKey() !== $current->getKey())) {
                $user->forceFill(['role' => User::ROLE_MEMBER])->save();
                $user->tokens()->delete();
            }
        });

        $this->audit->record('admin.revoked', 'admin', (string) $admin->uid, [
            'email' => $admin->email,
            'label' => $admin->label,
        ], [], ['by' => $current?->email]);

        return back()->with('status', 'Akses admin '.$admin->email.' dicabut.');
    }

    /**
     * POST /admin/akses/sandi — admin menyetel kata sandi sementara untuk akun.
     *
     * Jalur pemulihan resmi selama reset mandiri lewat email belum bisa dipakai
     * (MAIL_MAILER=log dan/atau APP_URL masih IP internal). Admin mengetik kata
     * sandi sementara, menyampaikannya lewat kanal aman (WhatsApp/telepon), lalu
     * pengguna menggantinya sendiri.
     *
     * Yang SENGAJA tidak dilakukan: membuat token reset dan menampilkannya di
     * respons. Token di respons berarti token masuk riwayat peramban, cache
     * proxy, dan log akses. Kata sandi tidak pernah masuk audit_logs (kunci
     * sensitif dibuang AuditLogger) maupun Log::.
     */
    public function setTemporaryPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => 'Belum ada akun dengan email '.$email.'. Minta pengguna mendaftar di /daftar-akun lebih dulu.',
            ]);
        }

        DB::transaction(function () use ($user, $data): void {
            $user->forceFill([
                'password' => $data['password'],
                'remember_token' => Str::random(60),
            ])->save();

            // Semua token API lama mati: bila kata sandi disetel karena akun
            // disalahgunakan, token yang sudah beredar harus ikut dicabut.
            $user->tokens()->delete();
        });

        // Buka kunci login SETELAH transaksi commit. Di dalam transaksi,
        // rollback akan membuka kunci tanpa kata sandi benar-benar berganti.
        // Admin biasanya dipanggil justru karena pengguna tidak bisa masuk.
        \App\Support\LoginLockout::clear((string) $user->email);

        // Kata sandi BERUBAH di tengah request admin: buang memo hash
        // middleware supaya cap sesi admin ditulis dari hash BARU bila
        // admin menyetel kata sandinya sendiri, dan untuk akun target
        // bila sesi itu kebetulan miliknya. Tanpa ini, `storeIfAuthenticated()`
        // sesudah respons menulis memo lama sebagai cap — sesi yang
        // seharusnya mati justru dicap sebagai sah dengan hash basi.
        \App\Http\Middleware\BindSessionToPassword::forgetCurrentHash($request, $user->getKey());

        $this->audit->record('admin.password_reset', 'user', (string) $user->uid, [
            'email' => $email,
        ], [], ['by' => $request->user()?->email, 'mode' => 'temporary-password']);

        return back()->with('status', 'Kata sandi sementara untuk '.$email.' sudah disetel. Sampaikan lewat kanal aman dan minta pengguna segera menggantinya.');
    }

    public function programs(): View
    {
        return view('admin.programs', [
            'programs' => Program::query()->with('batches')->withCount('batches')->orderBy('title')->get(),
        ]);
    }

    /**
     * Tambah program baru dari panel admin (form Blade).
     */
    public function storeProgram(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9-]*$/', Rule::unique('programs', 'id')],
            'reg_code' => ['required', 'string', 'max:6'],
            'title' => ['required', 'string', 'max:140'],
            'scheme' => ['required', Rule::in(['bnsp', 'mandiri'])],
            'cat' => ['required', Rule::in(['data', 'rpl', 'bisnis'])],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_uji' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'fee_latih' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'jp' => ['required', 'integer', 'min:1', 'max:1000'],
            'unit_group' => ['nullable', 'string', 'max:40'],
            'audience' => ['required', 'string', 'max:2000'],
            'outcome' => ['required', 'string', 'max:2000'],
            'delivery' => ['required', 'string', 'max:400'],
            'active' => ['nullable', 'boolean'],
            'batch_label' => ['nullable', 'string', 'max:100'],
            'batch_place' => ['nullable', 'string', 'max:120'],
            'batch_seats' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $schemeLabel = $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri';
        $catLabel = ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']];

        // OPFOR81-01: create program + batch pertama dalam SATU transaksi.
        // Tanpa ini kegagalan pada insert batch (mis. label melebihi
        // varchar(100) di MySQL strict, atau exception event `saved` ->
        // flushPublicCache) meninggalkan program yatim tanpa batch yang
        // sudah ter-commit, dan retry id yang sama kemudian 422 unique.
        DB::transaction(function () use ($data, $schemeLabel, $catLabel): void {
            $program = Program::create([
                'id' => $data['id'],
                'reg_code' => strtoupper($data['reg_code']),
                'title' => $data['title'],
                'scheme' => $data['scheme'],
                'scheme_label' => $schemeLabel,
                'scheme_code' => 'SKKNI TIK - Skema '.$data['title'],
                'cat' => $data['cat'],
                'cat_label' => $catLabel,
                'price' => (int) $data['price'],
                'fee_uji' => (int) ($data['fee_uji'] ?? 0),
                'fee_latih' => (int) ($data['fee_latih'] ?? 0),
                'jp' => (int) $data['jp'],
                'unit_group' => (string) ($data['unit_group'] ?? ''),
                'audience' => $data['audience'],
                'outcome' => $data['outcome'],
                'delivery' => $data['delivery'],
                'requirements_json' => [],
                'units_json' => [],
                'curriculum_json' => [],
                'active' => (bool) ($data['active'] ?? false),
            ]);

            if (! empty($data['batch_label']) && ! empty($data['batch_place'])) {
                $seats = (int) ($data['batch_seats'] ?? 15);

                $program->batches()->create([
                    'label' => trim((string) $data['batch_label']),
                    'mode' => 'offline',
                    'place' => trim((string) $data['batch_place']),
                    'seats' => $seats,
                    // `capacity` WAJIB terisi: tanpanya cabang `capacity > 0` di
                    // SeatQuotaService mati dan pelepasan kursi jadi tak terbatas
                    // (kursi hantu bertambah tiap siklus klaim/lepas).
                    'capacity' => $seats,
                    'sort_order' => 0,
                ]);
            }
        });

        return redirect()
            ->route('admin.programs')
            ->with('status', 'Program "'.$data['title'].'" ditambahkan.');
    }

    public function updateProgram(Request $request, string $id): RedirectResponse
    {
        $program = Program::query()->findOrFail($id);

        // Payload lengkap (form edit) vs payload cepat (harga & status saja).
        if ($request->boolean('full')) {
            $data = $request->validate([
                'title' => ['required', 'string', 'max:140'],
                'reg_code' => ['required', 'string', 'max:6'],
                'scheme' => ['required', Rule::in(['bnsp', 'mandiri'])],
                'cat' => ['required', Rule::in(['data', 'rpl', 'bisnis'])],
                'price' => ['required', 'integer', 'min:0', 'max:100000000'],
                'fee_uji' => ['nullable', 'integer', 'min:0', 'max:100000000'],
                'fee_latih' => ['nullable', 'integer', 'min:0', 'max:100000000'],
                'jp' => ['required', 'integer', 'min:1', 'max:1000'],
                'unit_group' => ['nullable', 'string', 'max:40'],
                'audience' => ['required', 'string', 'max:2000'],
                'outcome' => ['required', 'string', 'max:2000'],
                'delivery' => ['required', 'string', 'max:400'],
                'active' => ['nullable', 'boolean'],
                'batch_label' => ['nullable', 'string', 'max:100'],
                'batch_place' => ['nullable', 'string', 'max:120'],
                'batch_seats' => ['nullable', 'integer', 'min:0', 'max:1000'],
            ]);

            // W54-02/W54-03: update program + migrasi label dalam SATU
            // transaksi dengan lockForUpdate. Dulu $program->save() jalan
            // SEBELUM cek tabrakan label, sehingga 422 tetap memutasi title
            // di DB; dan tanpa lock, rename paralel bisa sama-sama lolos
            // cek tabrakan. Di sini cek tabrakan terjadi SEBELUM save di
            // dalam transaksi: ValidationException me-rollback semuanya.
            DB::transaction(function () use ($program, $data): void {
                $lockedProgram = Program::query()
                    ->whereKey($program->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $hasBatch = ! empty($data['batch_label']) && ! empty($data['batch_place']);

                $firstBatch = $hasBatch
                    ? $lockedProgram->batches()->orderBy('id')->lockForUpdate()->first()
                    : null;

                $newLabel = $hasBatch ? trim((string) $data['batch_label']) : '';
                $oldLabel = (string) ($firstBatch?->label ?? '');

                // Tolak tabrakan label SEBELUM menyentuh DB. Dua batch
                // berlabel sama membuat pencarian `first()` memilih baris
                // arbitrer.
                if ($firstBatch !== null && $oldLabel !== '' && $newLabel !== $oldLabel) {
                    $collision = ProgramBatch::query()
                        ->where('program_id', $lockedProgram->id)
                        ->where('label', $newLabel)
                        ->whereKeyNot($firstBatch->getKey())
                        ->exists();

                    if ($collision) {
                        throw ValidationException::withMessages([
                            'batch_label' => 'Batch dengan label "'.$newLabel.'" sudah ada pada program ini.',
                        ]);
                    }
                }

                $lockedProgram->fill([
                    'title' => $data['title'],
                    'reg_code' => strtoupper($data['reg_code']),
                    'scheme' => $data['scheme'],
                    'scheme_label' => $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri',
                    'cat' => $data['cat'],
                    'cat_label' => ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']],
                    'price' => (int) $data['price'],
                    'fee_uji' => (int) ($data['fee_uji'] ?? 0),
                    'fee_latih' => (int) ($data['fee_latih'] ?? 0),
                    'jp' => (int) $data['jp'],
                    'unit_group' => (string) ($data['unit_group'] ?? ''),
                    'audience' => $data['audience'],
                    'outcome' => $data['outcome'],
                    'delivery' => $data['delivery'],
                    'active' => (bool) ($data['active'] ?? false),
                ])->save();

                if ($hasBatch) {
                    $seats = (int) ($data['batch_seats'] ?? 15);

                    // `seats` adalah SISA kursi; tanpa menulis `capacity`, invariant
                    // `seats <= capacity` rusak dan penjaga over-release di
                    // SeatQuotaService (`seats < capacity`) memblokir pelepasan
                    // kursi yang sah. Hitung ulang dari kursi yang benar-benar
                    // dipegang pendaftaran aktif pada batch ini.
                    $held = Registration::query()
                        ->where('program_id', $lockedProgram->id)
                        ->where('batch_label', $firstBatch?->label ?? $newLabel)
                        ->whereIn('status', Registration::HOLDING_STATUSES)
                        ->count();

                    $batchPayload = [
                        'label' => $newLabel,
                        'place' => trim((string) $data['batch_place']),
                        'seats' => $seats,
                        'capacity' => max($seats + $held, (int) ($firstBatch->capacity ?? 0)),
                    ];

                    // Rename label WAJIB memigrasikan `registrations.batch_label`.
                    //
                    // Akuntansi kursi mencari batch lewat (program_id,label). Bila
                    // label batch diganti tanpa memindahkan baris pendaftaran, baris
                    // lama menunjuk label yang tidak ada: `SeatQuotaService::
                    // releaseSeats()` tidak menemukan batch lalu RETURN SENYAP, jadi
                    // pembatalan tidak pernah mengembalikan kursi (NEW-01 /
                    // W3A9-WEBPANEL-RENAME-ORPHAN).
                    if ($firstBatch !== null && $oldLabel !== '' && $newLabel !== $oldLabel) {
                        Registration::query()
                            ->where('program_id', $lockedProgram->id)
                            ->where('batch_label', $oldLabel)
                            ->update(['batch_label' => $newLabel]);
                    }

                    if ($firstBatch !== null) {
                        $firstBatch->fill($batchPayload)->save();
                    } else {
                        $lockedProgram->batches()->create($batchPayload + ['mode' => 'offline', 'sort_order' => 0]);
                    }
                }

                $program->setRawAttributes($lockedProgram->getAttributes(), true);
            });

            return back()->with('status', 'Program '.$program->title.' diperbarui.');
        }

        $data = $request->validate([
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_uji' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_latih' => ['required', 'integer', 'min:0', 'max:100000000'],
            'active' => ['nullable', 'boolean'],
        ]);

        $program->fill([
            'price' => (int) $data['price'],
            'fee_uji' => (int) $data['fee_uji'],
            'fee_latih' => (int) $data['fee_latih'],
            'active' => (bool) ($data['active'] ?? false),
        ])->save();

        return back()->with('status', 'Program '.$program->title.' diperbarui.');
    }

    /**
     * Toggle status tayang program tanpa membuka form penuh.
     */
    public function toggleProgram(string $id): RedirectResponse
    {
        $program = Program::query()->findOrFail($id);
        $program->active = ! $program->active;
        $program->save();

        return back()->with(
            'status',
            'Program '.$program->title.' '.($program->active ? 'diaktifkan' : 'dinonaktifkan').'.'
        );
    }

    public function destroyProgram(string $id, ProgramDeletionGuard $guard): RedirectResponse
    {
        $program = Program::query()->findOrFail($id);

        // Aturan sama dengan DELETE /api/programs/{id}: tolak bila ada
        // pendaftaran yang memegang kursi atau sertifikat yang menunjuk batch
        // program ini. Sebelumnya jalur web menolak untuk SEMUA pendaftaran
        // (termasuk yang sudah cancelled/expired) sementara API tidak menolak
        // sama sekali — dua perilaku berbeda untuk data yang sama.
        if (! $guard->canDelete($program)) {
            return back()->withErrors([
                'program' => 'Program "'.$program->title.'" masih memiliki pendaftaran aktif atau sertifikat terbit dan tidak bisa dihapus. Nonaktifkan saja agar tidak tampil di katalog.',
            ]);
        }

        $title = $program->title;
        $guard->delete($program);

        return back()->with('status', 'Program "'.$title.'" dihapus dari katalog.');
    }

    public function partners(): View
    {
        return view('admin.partners', [
            'partners' => Partner::query()->orderBy('sort_order')->orderBy('no')->get(),
            'kinds' => Partner::COLLABORATION_KINDS,
        ]);
    }

    public function storePartner(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:140'],
            'shortCode' => ['nullable', 'string', 'max:24'],
            'kind' => ['nullable', 'string', 'max:120'],
            'logoUrl' => ['nullable', 'string', 'max:3500000'],
            'logoFile' => ['nullable', 'file', 'max:2048'],
        ]);

        $submittedLogoUrl = $data['logoUrl'] ?? null;
        $data['logoUrl'] = $this->logoStorage->resolveLogoUrl($request->file('logoFile'), $data);

        try {
            $partner = Partner::createFromInput($data);
        } catch (\Throwable $e) {
            // TODO100 #59 (OPFOR124-03): jangan tinggalkan file logo yatim
            // bila create gagal; hapus hanya file baru sesi ini.
            if (($data['logoUrl'] ?? null) !== $submittedLogoUrl) {
                $this->logoStorage->deleteManagedLogo($data['logoUrl'] ?? null);
            }
            throw $e;
        }

        return back()->with('status', 'Mitra "'.$partner->name.'" ditambahkan.');
    }

    public function destroyPartner(string $id): RedirectResponse
    {
        $partner = Partner::query()->findOrFail($id);
        $name = $partner->name;
        $this->logoStorage->deleteManagedLogo($partner->logo_url);
        $partner->delete();

        return back()->with('status', 'Mitra "'.$name.'" dihapus dari daftar.');
    }
}
