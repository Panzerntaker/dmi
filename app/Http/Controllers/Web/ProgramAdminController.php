<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Services\ProgramDeletionGuard;
use App\Services\SeatQuotaService;
use App\Support\DbRetry;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin web — domain program (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class ProgramAdminController extends Controller
{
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
            'batch_capacity' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $schemeLabel = $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri';
        $catLabel = ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']];

        // OPFOR81-01: create program + batch pertama dalam SATU transaksi.
        // Tanpa ini kegagalan pada insert batch (mis. label melebihi
        // varchar(100) di MySQL strict, atau exception event `saved` ->
        // flushPublicCache) meninggalkan program yatim tanpa batch yang
        // sudah ter-commit, dan retry id yang sama kemudian 422 unique.
        // W33-BE-04: DbRetry TIDAK me-retry 1062/23000, jadi race unique-id
        // antara validasi `unique` dan insert harus dipetakan ke 422,
        // bukan 500 (pola sama AdminAccessController).
        try {
        DbRetry::run(fn () => DB::transaction(function () use ($data, $schemeLabel, $catLabel): void {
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
                // #22: capacity terpisah dari seats (sisa). Batch baru held=0;
                // capacity eksplisit di bawah sisa+held dinaikkan ke floor
                // invariant seats<=capacity (paritas API syncBatches).
                $capacity = isset($data['batch_capacity']) && $data['batch_capacity'] !== null
                    ? max((int) $data['batch_capacity'], $seats)
                    : $seats;

                $program->batches()->create([
                    'label' => trim((string) $data['batch_label']),
                    'mode' => 'offline',
                    'place' => trim((string) $data['batch_place']),
                    'seats' => $seats,
                    'capacity' => $capacity,
                    'sort_order' => 0,
                ]);
            }
        }));
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                throw ValidationException::withMessages([
                    'id' => 'ID program "'.$data['id'].'" sudah dipakai. Pilih ID lain.',
                ]);
            }
            throw $e;
        }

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
                'batch_capacity' => ['nullable', 'integer', 'min:0', 'max:65535'],
            ]);

            // W54-02/W54-03: update program + migrasi label dalam SATU
            // transaksi dengan lockForUpdate. Dulu $program->save() jalan
            // SEBELUM cek tabrakan label, sehingga 422 tetap memutasi title
            // di DB; dan tanpa lock, rename paralel bisa sama-sama lolos
            // cek tabrakan. Di sini cek tabrakan terjadi SEBELUM save di
            // dalam transaksi: ValidationException me-rollback semuanya.
            try {
                DbRetry::run(fn () => DB::transaction(function () use ($program, $data): void {
                // W33-BE-01: kunci SEMUA batch program (urut id) sebelum
                // program — urutan kanonik batch→program sama dengan
                // RegistrationIntakeService. Sebelumnya program→batch pertama
                // saja: inversi urutan + disiplin timpang vs API.
                $lockedBatches = ProgramBatch::query()
                    ->where('program_id', $program->getKey())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $lockedProgram = Program::query()
                    ->whereKey($program->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $hasBatch = ! empty($data['batch_label']) && ! empty($data['batch_place']);

                $firstBatch = $hasBatch
                    ? ($lockedBatches
                        ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                        ->first() ?? $lockedProgram->batches()->lockForUpdate()->first())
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

                    // `seats` adalah SISA kursi; `capacity` adalah total.
                    // #22: capacity EKSPLISIT di bawah kursi terpegang harus
                    // DITOLAK 422 (paritas API syncBatches), bukan dinaikkan
                    // diam-diam. Tanpa capacity eksplisit: warisi lama, lalu
                    // floor invariant seats<=capacity.
                    $held = Registration::query()
                        ->where('program_id', $lockedProgram->id)
                        ->where('batch_label', $firstBatch?->label ?? $newLabel)
                        ->whereIn('status', Registration::HOLDING_STATUSES)
                        ->count();

                    $capacityExplicit = array_key_exists('batch_capacity', $data)
                        && $data['batch_capacity'] !== null;
                    $capacity = $capacityExplicit
                        ? (int) $data['batch_capacity']
                        : (int) ($firstBatch->capacity ?? 0);

                    if ($capacityExplicit && $capacity < $held) {
                        throw ValidationException::withMessages([
                            'batch_capacity' => 'Kapasitas batch tidak boleh di bawah jumlah pendaftaran aktif ('.$held.').',
                        ]);
                    }

                    $capacity = max($capacity, $seats + $held);

                    $batchPayload = [
                        'label' => $newLabel,
                        'place' => trim((string) $data['batch_place']),
                        'seats' => $seats,
                        'capacity' => $capacity,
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
                }));
            } catch (QueryException $e) {
                // W37-M-01: rename label batch bisa menabrak
                // uniq_reg_active_email -> 422, bukan 500.
                if (! Registration::isDuplicateActiveEmail($e)) {
                    throw $e;
                }

                throw ValidationException::withMessages([
                    'batch_label' => 'Email peserta sudah terdaftar aktif di batch tujuan. Batalkan pendaftaran aktifnya lebih dulu, atau gunakan label batch lain.',
                ]);
            }

            return back()->with('status', 'Program '.$program->title.' diperbarui.');
        }

        $data = $request->validate([
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_uji' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_latih' => ['required', 'integer', 'min:0', 'max:100000000'],
            'active' => ['nullable', 'boolean'],
        ]);

        // W29-BE-07: price-only dalam transaksi terkunci (paritas jalur penuh).
        // W34-BE-01: kunci batch program DULU (urut id) — disiplin kanonik
        // batch→program sama dengan full update, walau jalur ini tak
        // menulis batch (penyeragaman urutan, bukan perbaikan deadlock).
        DbRetry::run(fn () => DB::transaction(function () use ($program, $data): void {
            ProgramBatch::query()
                ->where('program_id', $program->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $locked = Program::query()->whereKey($program->getKey())->lockForUpdate()->firstOrFail();
            $locked->fill([
                'price' => (int) $data['price'],
                'fee_uji' => (int) $data['fee_uji'],
                'fee_latih' => (int) $data['fee_latih'],
                'active' => (bool) ($data['active'] ?? false),
            ])->save();
            $program->setRawAttributes($locked->getAttributes(), true);
        }));

        return back()->with('status', 'Program '.$program->title.' diperbarui.');
    }

    /**
     * Toggle status tayang program tanpa membuka form penuh.
     */
    public function toggleProgram(string $id): RedirectResponse
    {
        // W29-BE-07: flip di dalam kunci agar toggle paralel tidak hilang.
        // W34-BE-01: batch dikunci dulu (urut id) — disiplin kanonik sama
        // dengan jalur cepat harga & full update.
        $program = DbRetry::run(fn (): Program => DB::transaction(function () use ($id): Program {
            ProgramBatch::query()
                ->where('program_id', $id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $locked = Program::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $locked->active = ! $locked->active;
            $locked->save();

            return $locked;
        }));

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
        try {
            $guard->delete($program);
        } catch (\RuntimeException $e) {
            // W37-H-01: blocker muncul di antara canDelete() dan lock txn.
            if (! str_starts_with($e->getMessage(), 'Program tidak dapat dihapus:')) {
                throw $e;
            }

            return back()->withErrors([
                'program' => 'Program "'.$title.'" masih memiliki pendaftaran aktif atau sertifikat terbit dan tidak bisa dihapus. Nonaktifkan saja agar tidak tampil di katalog.',
            ]);
        }

        return back()->with('status', 'Program "'.$title.'" dihapus dari katalog.');
    }

}
