<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramResource;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\Registration;
use App\Services\ProgramDeletionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProgramController extends Controller
{
    /**
     * GET /api/programs (publik) -> Program[]
     *
     * Route ini sengaja tanpa middleware `auth:sanctum` karena harus dapat
     * diakses tamu. Konsekuensinya $request->user() KOSONG walau header
     * Authorization valid, sehingga admin yang mengirim ?includeInactive=1
     * tetap harus dicek lewat guard sanctum secara eksplisit.
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = auth('sanctum')->user();

        // Otoritas sama dengan EnsureAdmin (role + baris allowlist ber-uid).
        $includeInactive = $viewer !== null
            && \App\Models\Admin::grantsAdmin($viewer)
            && $request->boolean('includeInactive');

        $programs = Program::query()
            ->when(! $includeInactive, fn ($q) => $q->where('active', true))
            ->with('batches')
            ->orderBy('title')
            ->get();

        return response()->json(ProgramResource::collection($programs));
    }

    /**
     * POST /api/programs (admin) -> Program
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateProgram($request);

        $program = DB::transaction(function () use ($data): Program {
            $program = new Program($this->mapToColumns($data));
            $program->save();
            $this->syncBatches($program, $data);

            return $program;
        });

        return response()->json(new ProgramResource($program->load('batches')->refresh()), 201);
    }

    /**
     * PUT /api/programs/{id} (admin) -> Program
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $program = Program::query()->findOrFail($id);
        $data = $this->validateProgram($request, $id);

        DB::transaction(function () use ($program, $data): void {
            $program->fill($this->mapToColumns($data));
            $program->save();
            $this->syncBatches($program, $data);
        });

        return response()->json(new ProgramResource($program->load('batches')->refresh()));
    }

    /**
     * DELETE /api/programs/{id} (admin) -> 204
     *
     * Menolak 409 bila program masih punya pendaftaran yang memegang kursi
     * (pending/confirmed/paid) atau sertifikat yang menunjuk batch program ini.
     * Tanpa penjaga itu, penghapusan meninggalkan baris pendaftaran yatim
     * (`registrations.program_id` tidak ber-FK) dan memutus sertifikat dari
     * batch-nya (`certificates.batch_id` nullOnDelete).
     */
    public function destroy(string $id, ProgramDeletionGuard $guard): JsonResponse
    {
        $program = Program::query()->findOrFail($id);

        if (! $guard->canDelete($program)) {
            // Pesan generik: tidak menyebut jumlah pendaftar/sertifikat, supaya
            // endpoint ini tidak bisa dipakai menghitung isi program orang lain.
            return response()->json([
                'message' => 'Program tidak dapat dihapus karena masih memiliki data terkait. Nonaktifkan saja atau pindahkan datanya lebih dulu.',
            ], 409);
        }

        $guard->delete($program);

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProgram(Request $request, ?string $existingId = null): array
    {
        return $request->validate([
            'id' => [
                'required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9-]*$/',
                $existingId === null ? Rule::unique('programs', 'id') : Rule::in([$existingId]),
            ],
            'regCode' => ['required', 'string', 'max:6'],
            'title' => ['required', 'string', 'max:140'],
            'scheme' => ['required', Rule::in(['bnsp', 'mandiri'])],
            'schemeLabel' => ['required', 'string', 'max:120'],
            'schemeCode' => ['required', 'string', 'max:200'],
            'cat' => ['required', Rule::in(['data', 'rpl', 'bisnis'])],
            'catLabel' => ['required', 'string', 'max:80'],
            'price' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'feeUji' => ['sometimes', 'integer', 'min:0'],
            'feeLatih' => ['sometimes', 'integer', 'min:0'],
            'jp' => ['required', 'integer', 'min:1', 'max:65535'],
            'unitGroup' => ['sometimes', 'string', 'max:40'],
            'audience' => ['required', 'string', 'max:2000'],
            'outcome' => ['required', 'string', 'max:2000'],
            'delivery' => ['required', 'string', 'max:400'],
            'req' => ['sometimes', 'array'],
            'req.*' => ['string', 'max:500'],
            'units' => ['sometimes', 'array'],
            'units.*.code' => ['required', 'string', 'max:60'],
            'units.*.title' => ['required', 'string', 'max:200'],
            'units.*.type' => ['required', 'string', 'max:40'],
            'curriculum' => ['sometimes', 'array'],
            'curriculum.*.day' => ['required', 'string', 'max:120'],
            'curriculum.*.items' => ['array'],
            'curriculum.*.items.*' => ['string', 'max:500'],
            'batches' => ['sometimes', 'array', 'max:20'],
            // `id` opsional: bila dikirim, batch dicocokkan berdasarkan id
            // (bukan label), sehingga rename label tidak membuat batch baru
            // dan tidak memutus `certificates.batch_id`.
            'batches.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'batches.*.label' => ['required', 'string', 'max:100'],
            'batches.*.mode' => ['required', 'string', 'max:120'],
            'batches.*.place' => ['required', 'string', 'max:120'],
            'batches.*.seats' => ['required', 'integer', 'min:0', 'max:65535'],
            // `capacity` = kuota total. Bila tidak dikirim, `seats` diperlakukan
            // sebagai kuota total (admin mengisi "jumlah kursi").
            'batches.*.capacity' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'batches.*.startDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'batches.*.endDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapToColumns(array $data): array
    {
        return [
            'id' => $data['id'],
            'reg_code' => $data['regCode'],
            'title' => $data['title'],
            'scheme' => $data['scheme'],
            'scheme_label' => $data['schemeLabel'],
            'scheme_code' => $data['schemeCode'],
            'cat' => $data['cat'],
            'cat_label' => $data['catLabel'],
            'price' => (int) $data['price'],
            'fee_uji' => (int) ($data['feeUji'] ?? 0),
            'fee_latih' => (int) ($data['feeLatih'] ?? 0),
            'jp' => (int) $data['jp'],
            'unit_group' => $data['unitGroup'] ?? '',
            'audience' => $data['audience'],
            'outcome' => $data['outcome'],
            'delivery' => $data['delivery'],
            'requirements_json' => array_values($data['req'] ?? []),
            'units_json' => array_values($data['units'] ?? []),
            'curriculum_json' => array_values($data['curriculum'] ?? []),
            'active' => (bool) ($data['active'] ?? true),
        ];
    }

    /**
     * Sinkronkan daftar batch milik program TANPA menghapus-lalu-membuat-ulang.
     *
     * Versi lama melakukan `$program->batches()->delete()` lalu `create()` untuk
     * setiap batch. Tiga kerusakan yang diakibatkannya, semuanya terbukti:
     *
     *  1. `certificates.batch_id` memakai FK `nullOnDelete`, jadi setiap batch
     *     yang dihapus memutus sertifikat dari batch-nya secara permanen.
     *  2. `registrations.batch_label` (string, tanpa FK) menunjuk label yang
     *     sudah tidak ada -> `SeatQuotaService` tidak menemukan batch sehingga
     *     pelepasan kursi jadi no-op.
     *  3. `create()` tidak mengisi `capacity`, sehingga penjaga over-release di
     *     `releaseSeats()` (`seats < capacity`) mati untuk batch baru.
     *
     * Sekarang: cocokkan per `id` bila klien mengirimnya, jika tidak per
     * `(program_id,label)`; perbarui baris yang ada; dan tolak penghapusan
     * batch yang masih memegang kursi (registrasi HOLDING) atau dirujuk
     * sertifikat — 422, bukan hapus diam-diam.
     *
     * Bila key `batches` TIDAK dikirim (PUT parsial), daftar batch dipertahankan
     * apa adanya.
     *
     * @param  array<string, mixed>  $data  payload tervalidasi
     */
    private function syncBatches(Program $program, array $data): void
    {
        if (! array_key_exists('batches', $data)) {
            return;
        }

        $batches = is_array($data['batches']) ? array_values($data['batches']) : [];
        $existing = $program->batches()->get();
        $byId = $existing->keyBy('id');
        $byLabel = $existing->keyBy('label');

        $schedule = app(\App\Services\BatchScheduleService::class);
        $keepIds = [];

        foreach ($batches as $index => $batch) {
            $rawId = $batch['id'] ?? null;
            $label = trim((string) $batch['label']);

            /** @var \App\Models\ProgramBatch|null $target */
            $target = null;
            if ($rawId !== null && $rawId !== '') {
                $target = $byId->get((int) $rawId);
            }
            if ($target === null) {
                $target = $byLabel->get($label);
            }

            $seats = (int) $batch['seats'];

            // Jumlah kursi yang benar-benar dipegang pendaftaran aktif pada batch
            // ini. Dipakai untuk dua hal: memastikan `capacity` tidak pernah di
            // bawah kursi terpakai, dan menghitung kapasitas saat klien tidak
            // mengirim `capacity`.
            $held = Registration::query()
                ->where('program_id', $program->id)
                ->where('batch_label', $target?->label ?? $label)
                ->whereIn('status', Registration::HOLDING_STATUSES)
                ->count();

            $capacity = isset($batch['capacity']) && $batch['capacity'] !== null
                ? (int) $batch['capacity']
                : (int) ($target->capacity ?? 0);

            // `seats` dari klien adalah SISA kursi. Kapasitas total minimal
            // sisa + terpakai, supaya penjaga `seats < capacity` tidak langsung
            // memblokir pelepasan kursi yang sah.
            $capacity = max($capacity, $seats + $held);

            $payload = [
                'label' => $label,
                'mode' => (string) $batch['mode'],
                'place' => (string) $batch['place'],
                'seats' => $seats,
                'capacity' => $capacity,
                'sort_order' => $index,
            ];

            $dates = $schedule->parseBatchLabelDates($label);
            $payload['start_date'] = $batch['startDate'] ?? ($target->start_date ?? ($dates['startDate'] ?? null));
            $payload['end_date'] = $batch['endDate'] ?? ($target->end_date ?? ($dates['endDate'] ?? null));

            if ($target !== null) {
                // Rename label lewat `id` WAJIB memigrasikan
                // `registrations.batch_label`. Akuntansi kursi mencari batch
                // lewat (program_id,label); label lama yang ditinggalkan membuat
                // `SeatQuotaService::releaseSeats()` tidak menemukan batch lalu
                // return senyap — pembatalan tidak mengembalikan kursi (NEW-01).
                $oldLabel = (string) $target->label;

                if ($oldLabel !== $label) {
                    Registration::query()
                        ->where('program_id', $program->id)
                        ->where('batch_label', $oldLabel)
                        ->update(['batch_label' => $label]);
                }

                $target->fill($payload)->save();
                $keepIds[] = $target->getKey();
            } else {
                $created = $program->batches()->create($payload);
                $keepIds[] = $created->getKey();
            }
        }

        // Batch yang tidak ada di payload: hapus HANYA bila kosong. Batch yang
        // masih memegang kursi atau dirujuk sertifikat ditolak 422 — lebih baik
        // admin mendapat error daripada sertifikat kehilangan batch_id.
        foreach ($existing as $batch) {
            if (in_array($batch->getKey(), $keepIds, true)) {
                continue;
            }

            $held = Registration::query()
                ->where('program_id', $program->id)
                ->where('batch_label', $batch->label)
                ->whereIn('status', Registration::HOLDING_STATUSES)
                ->count();

            $certificates = Certificate::query()->where('batch_id', $batch->getKey())->count();

            if ($held > 0 || $certificates > 0) {
                throw ValidationException::withMessages([
                    'batches' => 'Batch "'.$batch->label.'" tidak bisa dihapus: masih ada '
                        .$held.' pendaftaran aktif dan '.$certificates.' sertifikat yang merujuknya. '
                        .'Pindahkan datanya lebih dulu, atau biarkan batch itu ada.',
                ]);
            }

            $batch->delete();
        }
    }
}
