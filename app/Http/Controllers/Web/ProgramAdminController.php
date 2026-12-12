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
        ]);

        $schemeLabel = $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri';
        $catLabel = ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']];

        // OPFOR81-01: create program + batch pertama dalam SATU transaksi.
        // Tanpa ini kegagalan pada insert batch (mis. label melebihi
        // varchar(100) di MySQL strict, atau exception event `saved` ->
        // flushPublicCache) meninggalkan program yatim tanpa batch yang
        // sudah ter-commit, dan retry id yang sama kemudian 422 unique.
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
        }));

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
            DbRetry::run(fn () => DB::transaction(function () use ($program, $data): void {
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
            }));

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

}
