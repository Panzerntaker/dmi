<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramResource;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\Registration;
use App\Services\ProgramDeletionGuard;
use App\Support\DbRetry;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProgramController extends Controller
{
    /** Kunci cache server varian publik GET /api/programs (W33-BE-08). */
    public const API_PROGRAMS_CACHE_KEY = 'dmi:api:programs:public:v1';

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

        // W33-BE-08: varian publik (bukan includeInactive) memakai cache
        // server 30 detik — selaras header max-age=30. Mutasi program
        // mem-flush kunci ini lewat Program::flushPublicCache().
        if (! $includeInactive) {
            $payload = Cache::remember(self::API_PROGRAMS_CACHE_KEY, 30, function (): array {
                $cached = Program::query()
                    ->where('active', true)
                    ->with('batches')
                    ->orderBy('title')
                    ->get();

                return ProgramResource::collection($cached)->resolve();
            });

            return response()->json($payload)
                ->header('X-Public-Cache', '30')
                ->header('Cache-Control', 'public, max-age=30');
        }

        $programs = Program::query()
            ->with('batches')
            ->orderBy('title')
            ->get();

        // Cache publik singkat untuk tampilan tamu (TODO100 #42/103-04):
        // payload memuat seats live, jadi max-age kecil + stale-while
        // revalidate tidak disematkan. Varian admin (includeInactive)
        // tidak pernah ter-cache bersama.
        return response()->json(ProgramResource::collection($programs));
    }

    /**
     * POST /api/programs (admin) -> Program
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateProgram($request);

        // W33-BE-04: race unique-id antara validasi dan insert -> 422, bukan 500.
        try {
            $program = DbRetry::run(fn (): Program => DB::transaction(function () use ($data): Program {
                $program = new Program($this->mapToColumns($data));
                $program->save();
                $this->syncBatches($program, $data);

                return $program;
            }));
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                throw ValidationException::withMessages([
                    'id' => 'ID program "'.$data['id'].'" sudah dipakai. Pilih ID lain.',
                ]);
            }
            throw $e;
        }

        return response()->json(new ProgramResource($program->load('batches')->refresh()), 201);
    }

    /**
     * PUT /api/programs/{id} (admin) -> Program
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $program = Program::query()->findOrFail($id);
        $data = $this->validateProgram($request, $id);

        try {
            DbRetry::run(fn () => DB::transaction(function () use ($program, $data): void {
            // Kunci baris program selama rename batch berjalan (W54-03):
            // tanpa lock, dua PUT paralel bisa sama-sama lolos cek tabrakan
            // label lalu menimpa migrasi `registrations.batch_label` satu
            // sama lain. Baris batch ikut dikunci di syncBatches().
            // W33-BE-01: batch dikunci DULU di sini (urut id) sebelum program
            // — urutan kanonik batch→program sama dengan intake. syncBatches
            // tetap mengunci ulang (lockForUpdate kedua = no-op se-transaksi).
            $lockedBatches = \App\Models\ProgramBatch::query()
                ->where('program_id', $program->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            unset($lockedBatches);

            $locked = Program::query()
                ->whereKey($program->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->fill($this->mapToColumns($data, $locked));
            $locked->save();
            $this->syncBatches($locked, $data);

            // Pertahankan instance pemanggil tetap segar untuk respons.
            $program->setRawAttributes($locked->getAttributes(), true);
            }));
        } catch (QueryException $e) {
            // W37-M-01: rename label batch bisa menabrak
            // uniq_reg_active_email -> 422, bukan 500.
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'batches.*.label' => 'Email peserta sudah terdaftar aktif di batch tujuan. Batalkan pendaftaran aktifnya lebih dulu, atau gunakan label batch lain.',
            ]);
        }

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

        try {
            $guard->delete($program);
        } catch (\RuntimeException $e) {
            // W37-H-01: blocker muncul di antara canDelete() dan lock txn.
            if (! str_starts_with($e->getMessage(), 'Program tidak dapat dihapus:')) {
                throw $e;
            }

            return response()->json([
                'message' => 'Program tidak dapat dihapus karena masih memiliki data terkait. Nonaktifkan saja atau pindahkan datanya lebih dulu.',
            ], 409);
        }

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
            // Cap 100M paritas web: feeUji+feeLatih <= 200M jauh di bawah
            // unsignedInteger total_price; cap 4294967295 lama memungkinkan
            // jumlah komponen overflow -> 500 saat intake (W37 overflow).
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'feeUji' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'feeLatih' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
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
            // wave-18 L4: endDate < startDate harus 422 dengan error di
            // batches.*.endDate, bukan tersimpan terbalik.
            'batches.*.endDate' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:batches.*.startDate'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapToColumns(array $data, ?Program $existing = null): array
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
            // W36-BE-01: tanpa key `active`, store samakan web (false);
            // update pertahankan nilai tersimpan — jangan aktifkan diam-diam.
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : (bool) ($existing?->active ?? false),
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
        // Kunci baris batch program ini di dalam transaksi pemanggil
        // (W54-03): rename tidak boleh balapan dengan rename/intake paralel
        // yang membaca label lama yang sama. Di SQLite lockForUpdate() no-op
        // (db terkunci upaya tulis), di MySQL baris terkunci sampai commit.
        $existing = $program->batches()->orderBy('id')->lockForUpdate()->get();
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

            // TODO100 #23/#80 (OPFOR121): capacity EKSPLISIT di bawah kursi
            // yang masih dipegang pendaftaran aktif harus DITOLAK 422, bukan
            // dibulatkan diam-diam. Floor max() berikut hanya berlaku untuk
            // capacity implisit (tidak dikirim / diwarisi) dan untuk `seats`.
            if (array_key_exists('capacity', $batch) && $batch['capacity'] !== null && $capacity < $held) {
                throw ValidationException::withMessages([
                    'batches.'.$index.'.capacity' => 'Kapasitas batch tidak boleh di bawah jumlah pendaftaran aktif ('.$held.').',
                ]);
            }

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
                    // Tolak tabrakan label (W54-01): dua batch berlabel sama
                    // membuat pencarian `first()` memilih baris arbitrer.
                    // Cek terhadap SEMUA batch program ini — bukan hanya
                    // target rename — dan harus penuh, karena mapping byLabel
                    // saja tidak menangkap tabrakan dengan batch yang sudah
                    // di-resolve lebih dulu oleh iterasi ini.
                    $collision = $existing->contains(
                        fn ($b) => (string) $b->getKey() !== (string) $target->getKey()
                            && strtolower(trim((string) $b->label)) === strtolower(trim($label))
                    );

                    // Batch baru yang dibuat dalam iterasi ini belum masuk
                    // $existing; label duplikat antar-baris payload juga
                    // ditolak (Laravel `distinct` di validate hanya menangkap
                    // bila klien mengirimnya — cek di sini sumber kebenaran).
                    if (! $collision) {
                        foreach ($keepIds as $keepId) {
                            $keptLabel = (string) ($program->batches()->whereKey($keepId)->value('label') ?? '');
                            if (strtolower(trim($keptLabel)) === strtolower(trim($label))) {
                                $collision = true;
                                break;
                            }
                        }
                    }

                    if ($collision) {
                        throw ValidationException::withMessages([
                            'batches.'.$index.'.label' => 'Batch dengan label "'.$label.'" sudah ada pada program ini.',
                        ]);
                    }

                    Registration::query()
                        ->where('program_id', $program->id)
                        ->where('batch_label', $oldLabel)
                        ->update(['batch_label' => $label]);
                }

                $target->fill($payload)->save();
                $keepIds[] = $target->getKey();
            } else {
                // Batch baru dengan label yang sudah ada pada batch lain
                // (termasuk yang baru dibuat dalam iterasi ini) ditolak —
                // sama seperti rename (W54-01). Tanpa cek ini, unique index
                // (program_id,label) akan melempar SQLSTATE, bukan 422.
                // wave-17 H4-H1: bandingkan case-insensitive — unique
                // (program_id,label) di MariaDB_ci menolak varian kapital
                // yang lolos === lalu melempar 500, bukan 422.
                $duplicate = $existing->contains(
                    fn ($b) => strtolower(trim((string) $b->label)) === strtolower(trim($label))
                );

                if (! $duplicate) {
                    foreach ($keepIds as $keepId) {
                        $keptLabel = (string) ($program->batches()->whereKey($keepId)->value('label') ?? '');
                        if (strtolower(trim($keptLabel)) === strtolower(trim($label))) {
                            $duplicate = true;
                            break;
                        }
                    }
                }

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'batches.'.$index.'.label' => 'Batch dengan label "'.$label.'" sudah ada pada program ini.',
                    ]);
                }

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
