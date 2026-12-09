<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProgramResource;
use App\Models\Program;
use App\Services\ProgramDeletionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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

        $includeInactive = $viewer !== null
            && $viewer->isAdmin()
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
            'batches.*.label' => ['required', 'string', 'max:100'],
            'batches.*.mode' => ['required', 'string', 'max:120'],
            'batches.*.place' => ['required', 'string', 'max:120'],
            'batches.*.seats' => ['required', 'integer', 'min:0', 'max:65535'],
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
     * Ganti daftar batch milik program.
     *
     * Bila key `batches` TIDAK dikirim (PUT parsial), daftar batch yang ada
     * dipertahankan apa adanya. Sebelumnya `$data['batches'] ?? []` membuat
     * setiap update tanpa batch menghapus seluruh jadwal beserta kuota kursinya.
     *
     * @param  array<string, mixed>  $data  payload tervalidasi
     */
    private function syncBatches(Program $program, array $data): void
    {
        if (! array_key_exists('batches', $data)) {
            return;
        }

        $batches = is_array($data['batches']) ? array_values($data['batches']) : [];

        $program->batches()->delete();

        foreach ($batches as $index => $batch) {
            $program->batches()->create([
                'label' => $batch['label'],
                'mode' => $batch['mode'],
                'place' => $batch['place'],
                'seats' => (int) $batch['seats'],
                'sort_order' => $index,
            ]);
        }
    }
}
