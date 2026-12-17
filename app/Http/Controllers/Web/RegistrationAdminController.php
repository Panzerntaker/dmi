<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Jobs\SendRegistrationEnrolledEmailJob;
use App\Models\Program;
use App\Models\Registration;
use App\Services\AuditLogger;
use App\Services\BatchScheduleService;
use App\Services\EnrolledGroupService;
use App\Services\RegistrationExportService;
use App\Services\SeatQuotaService;
use App\Support\DbRetry;
use App\Support\MailBudget;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Database\QueryException;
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
    /** Batas baris ekspor CSV pendaftaran (W33-BE-06). */
    private const MAX_EXPORT_ROWS = 5000;

    public function __construct(
        private readonly BatchScheduleService $schedule,
        private readonly SeatQuotaService $seats,
        private readonly RegistrationExportService $exporter,
        private readonly EnrolledGroupService $enrolledGroups,
        private readonly AuditLogger $audit,
        private readonly MailBudget $mailBudget,
    ) {}

    public function registrations(Request $request): View|RedirectResponse
    {
        $rawFilter = trim(is_string($request->query('filter')) ? (string) $request->query('filter') : '');
        $legacyStatus = trim(is_string($request->query('status')) ? (string) $request->query('status') : '');
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');

        if ($rawFilter === '' && $legacyStatus !== '') {
            if ($legacyStatus === Registration::STATUS_PAID) {
                return redirect()->route('admin.enrolled', array_filter(['q' => $q !== '' ? $q : null]));
            }
            $rawFilter = $legacyStatus;
        }

        $filter = in_array($rawFilter, ['active', 'overdue', 'pending', 'confirmed', 'cancelled', 'expired'], true)
            ? $rawFilter
            : 'active';

        $todayIso = $this->schedule->todayIso();
        $programs = Program::query()->with('batches')->get()->keyBy('id');

        // OPFOR81-06: kartu hitung banner tetap agregat ringan atas kolom
        // tanggal batch (tanpa memuat model pendaftaran), sedangkan daftar
        // halaman dimuat per halaman dari SQL — bukan ->get() semua baris.
        // wave-18 L3-TERBUKTI-3: agregat per grup (bukan get semua baris
        // pending/confirmed tiap request halaman). Fase ditentukan per
        // grup dari tanggal ISO/label — sama seperti blok enrolled di
        // bawah. Menghindari muat-semua yang tumbuh linear.
        $intakeRows = Registration::query()
            ->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED])
            ->selectRaw('batch_label, batch_start_date, batch_end_date, COUNT(*) AS c')
            ->groupBy('batch_label', 'batch_start_date', 'batch_end_date')
            ->get();
        $activeIntakeCount = 0;
        $overdueIntakeCount = 0;
        foreach ($intakeRows as $irow) {
            $c = (int) $irow->c;
            $activeIntakeCount += $c;
            $range = ((string) ($irow->batch_start_date ?? '') !== '' && (string) ($irow->batch_end_date ?? '') !== '')
                ? ['startDate' => trim((string) $irow->batch_start_date), 'endDate' => trim((string) $irow->batch_end_date)]
                : $this->schedule->parseBatchLabelDates((string) $irow->batch_label);

            if ($this->schedule->classifyBatchPhase($range, $todayIso) === 'past') {
                $overdueIntakeCount += $c;
            }
        }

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
        } elseif (in_array($filter, ['pending', 'confirmed', 'cancelled', 'expired'], true)) {
            $query->where('status', $filter);
        }

        if ($q !== '') {
            $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->whereRaw("reg_code LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("full_name LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("program_title LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("batch_label LIKE ? ESCAPE '!'", [$needle]);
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
                ->paginate($perPage, ['*'], 'page', $page)
                ->withQueryString();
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
        $rawPhase = trim(is_string($request->query('phase')) ? (string) $request->query('phase') : 'all');
        $phase = in_array($rawPhase, ['all', 'active', 'ongoing', 'upcoming', 'past'], true) ? $rawPhase : 'all';
        $programId = trim(is_string($request->query('programId')) ? (string) $request->query('programId') : 'all') ?: 'all';
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');

        // Wave-12 lane 6: agregasi grup + paginasi + lookup sertifikat ter-scope
        // tinggal di EnrolledGroupService (verbatim, nol perubahan perilaku).
        return view('admin.enrolled', $this->enrolledGroups->enrolledPage(
            $phase,
            $programId,
            $q,
            (int) $request->query('page', 1),
            $request->url(),
            $request->query(),
        ));
    }

    /**
     * Ekspor CSV pendaftaran sesuai filter aktif (GET /admin/pendaftaran/ekspor).
     */
    public function exportRegistrations(Request $request): StreamedResponse
    {
        $scope = trim(is_string($request->query('scope')) ? (string) $request->query('scope') : '');
        $filter = trim(is_string($request->query('filter')) ? (string) $request->query('filter') : '');
        $status = trim(is_string($request->query('status')) ? (string) $request->query('status') : '');
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');
        $phase = trim(is_string($request->query('phase')) ? (string) $request->query('phase') : 'all');
        $programId = trim(is_string($request->query('programId')) ? (string) $request->query('programId') : 'all');
        $batchKey = trim(is_string($request->query('batchKey')) ? (string) $request->query('batchKey') : '');

        // Wave-12 lane 6: baris + penulisan CSV di RegistrationExportService.
        // Log & audit SENGAJA tetap di sini sebelum stream dimulai (test
        // mengharapkannya tercatat walau body tak pernah dibaca).
        ['rows' => $rows, 'filenamePrefix' => $filenamePrefix] = $this->exporter->exportRows(
            $scope, $filter, $status, $q, $phase, $programId, $batchKey,
        );

        $filename = $filenamePrefix.'-'.now()->format('Ymd-His').'.csv';

        // wave-18 L3-TERBUKTI-2: hitung SEKALI. Sebelumnya
        // $rows->count() (LazyCollection: traversal penuh + filter PHP)
        // dipanggil dua kali untuk log+audit, lalu stream men-traversal
        // lagi — 3x scan penuh per ekspor.
        // W34-BE-02: count pendahuluan DIBATASI take(MAX+1) — cap ditegakkan
        // tanpa traversal penuh. Stream tetap memakai $rows penuh untuk
        // kasus sah (<= MAX), jadi variabel count terpisah.
        $count = $rows->take(self::MAX_EXPORT_ROWS + 1)->count();

        // W33-BE-06: cap baris ekspor. Di atas batas ini admin harus
        // mempersempit filter (per program/batch/status) — traversal penuh
        // tanpa batas di halaman web bisa menahan worker FPM lama.
        if ($count > self::MAX_EXPORT_ROWS) {
            throw ValidationException::withMessages([
                'scope' => 'Hasil ekspor '.$count.' baris melebihi batas '.self::MAX_EXPORT_ROWS.' baris. Persempit filter (program/batch/status) lalu coba lagi.',
            ]);
        }

        Log::info('registration.exported', [
            'uid' => (string) $request->user()?->uid,
            'ip' => $request->ip(),
            'scope' => $scope !== '' ? $scope : 'all',
            'filter' => $filter,
            'batchKey' => $batchKey,
            'count' => $count,
            'filename' => $filename,
        ]);

        $this->audit->record('registration.exported', 'registration', null, [], [], [
            'scope' => $scope !== '' ? $scope : 'all',
            'filter' => $filter,
            'batchKey' => $batchKey,
            'rows' => $count,
            'filename' => $filename,
        ]);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            $this->exporter->writeCsv($out, $rows);
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function updateRegistration(Request $request, string $regCode): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Registration::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        $previousStatus = '';
        $previousNote = '';
        // Closure biasa (bukan fn panah): fn menangkap &$previousStatus by-value
        // sehingga nilai hilang — bug wave-20 awal, ditangkap AdminAuditTest.
        // W26-C-02: reaktivasi bisa menabrak uniq_reg_active_email (email sama
        // sudah holding di program+batch ini) — jalur intake sudah menangkapnya
        // ke 422; jalur admin wajib sama, bukan 500.
        try {
            $registration = DbRetry::run(function () use ($regCode, $data, &$previousStatus, &$previousNote): Registration {
            return DB::transaction(function () use ($regCode, $data, &$previousStatus, &$previousNote): Registration {
            // MARIA-P1-5: batch dulu (kanonik intake), baru registrasi.
            $peek = Registration::query()->whereKey($regCode)->firstOrFail();
            $this->seats->lockBatchByLabel($peek->program_id, $peek->batch_label);
            $registration = Registration::query()->whereKey($regCode)->lockForUpdate()->firstOrFail();
            $previousStatus = $registration->status;
            $previousNote = (string) $registration->admin_note;

            $registration->status = $data['status'];
            $registration->admin_note = trim((string) ($data['admin_note'] ?? ''));
            if ($registration->status === Registration::STATUS_PENDING && $previousStatus !== Registration::STATUS_PENDING) {
                $registration->hold_expires_at = $this->seats->holdExpiryFromNow();
            }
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
            });
        } catch (QueryException $e) {
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'status' => 'Email peserta sudah terdaftar aktif pada jadwal ini. Batalkan pendaftaran aktifnya lebih dulu, atau gunakan email lain.',
            ]);
        }

        $this->audit->record(
            'registration.status_changed',
            'registration',
            $registration->reg_code,
            ['status' => $previousStatus, 'admin_note' => $previousNote],
            ['status' => $registration->status, 'admin_note' => (string) $registration->admin_note],
        );

        if ($registration->status === Registration::STATUS_PAID && $previousStatus !== Registration::STATUS_PAID) {
            $enrolledReg = $registration->refresh();
            DB::afterCommit(function () use ($enrolledReg): void {
                SendRegistrationEnrolledEmailJob::dispatchAfterCommit($enrolledReg, $this->mailBudget);
            });
        }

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

        // W26-C-02: reschedule ke batch tujuan bisa menabrak
        // uniq_reg_active_email — seragamkan ke 422 seperti intake & update.
        try {
            DbRetry::run(function () use ($request, $regCode, $todayIso, &$movedToLabel, &$participantName): void {
            DB::transaction(function () use ($request, $regCode, $todayIso, &$movedToLabel, &$participantName): void {
            $reg0 = Registration::query()->whereKey($regCode)->firstOrFail();
            $programPeek = Program::query()->with('batches')->find($reg0->program_id);
            $nextPeek = $this->schedule->findNextAvailableBatch($programPeek, (string) $reg0->batch_label, $todayIso);
            $this->lockTwoBatchesCanonical($reg0->program_id, (string) $reg0->batch_label, $nextPeek?->label !== null ? (string) $nextPeek->label : null);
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
                // wave-14 Lane2 P3: release(old) SEBELUM claim(new) — urutan kanonik sama
                // dengan Api/RegistrationController; arah berlawanan = deadlock 1213.
                $this->seats->releaseSeats($registration->program_id, $oldLabel);
                $this->seats->claimSeat($nextBatch);
            }

            $nextDates = $this->schedule->resolveBatchDates($nextBatch);
            $noteInput = $request->input('admin_note');
            $existingNote = trim(is_string($noteInput) ? $noteInput : (string) $registration->admin_note);
            $suffix = 'Reschedule dari '.$oldLabel.' ke '.$nextBatch->label;
            $updatedNote = $existingNote !== ''
                ? (str_contains($existingNote, $suffix) ? $existingNote : $existingNote.' | '.$suffix)
                : $suffix;

            $registration->batch_label = $nextBatch->label;
            $registration->batch_place = $nextBatch->place;
            $registration->batch_start_date = $nextDates['startDate'] ?? null;
            $registration->batch_end_date = $nextDates['endDate'] ?? null;
            // wave-17 H2-F3: kolom varchar(500) — potong dari kiri, pertahankan
            // suffix reschedule terbaru; tanpa cap, save melempar 1406 di MariaDB.
            if (mb_strlen($updatedNote) > 500) {
                $updatedNote = mb_substr($updatedNote, -497).'...';
                // jaga suffix terbaru tetap utuh bila kepotong:
                if (! str_ends_with($updatedNote, $suffix)) {
                    $updatedNote = mb_substr($suffix, -500);
                }
            }
            $registration->admin_note = $updatedNote;
            // wave-17 H2-F4: pending yang dipindah mendapat hold baru.
            if ($registration->status === Registration::STATUS_PENDING) {
                $registration->hold_expires_at = $this->seats->holdExpiryFromNow();
            }
            $registration->save();

            $movedToLabel = $nextBatch->label;
            });
            });
        } catch (QueryException $e) {
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'reschedule' => 'Email peserta sudah terdaftar aktif pada batch tujuan. Batalkan pendaftaran aktifnya lebih dulu, atau gunakan email lain.',
            ]);
        }

        return back()->with('status', $participantName.' dipindahkan ke batch '.$movedToLabel.'.');
    }

    // W29-BE-08: kunci dua batch urut key terkecil dulu cegah AB-BA.
    private function lockTwoBatchesCanonical(string $programId, string $oldLabel, ?string $newLabel): void
    {
        $labels = array_values(array_unique(array_filter([$oldLabel, $newLabel], static fn ($l) => $l !== null && $l !== '')));
        if ($labels === []) {
            return;
        }
        $batches = \App\Models\ProgramBatch::query()
            ->where('program_id', $programId)
            ->whereIn('label', $labels)
            ->orderBy('id')
            ->pluck('label')
            ->all();
        $ordered = array_merge($batches, array_diff($labels, $batches));
        foreach ($ordered as $label) {
            $this->seats->lockBatchByLabel($programId, $label);
        }
    }

}