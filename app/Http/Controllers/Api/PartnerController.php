<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PartnerResource;
use App\Models\Partner;
use App\Services\PartnerLogoStorageService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PartnerController extends Controller
{
    public function __construct(private readonly PartnerLogoStorageService $logoStorage) {}

    /**
     * GET /api/partners (publik) -> PartnerInstitution[]
     */
    public function index(): JsonResponse
    {
        $partners = Partner::query()->orderBy('sort_order')->orderBy('no')->get();

        return response()->json(PartnerResource::collection($partners));
    }

    /**
     * POST /api/partners (admin) -> PartnerInstitution
     */
    public function store(Request $request): JsonResponse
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
        } catch (QueryException $e) {
            // W34: race slug/id antara exists-loop dan insert (dua POST
            // paralel) -> 422, bukan 500. File logo sesi ini tetap dibersihkan.
            if (($data['logoUrl'] ?? null) !== $submittedLogoUrl) {
                $this->logoStorage->deleteManagedLogo($data['logoUrl'] ?? null);
            }
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                throw ValidationException::withMessages([
                    'name' => 'Mitra dengan nama/kode tersebut sudah ada. Muat ulang halaman lalu coba lagi.',
                ]);
            }
            throw $e;
        } catch (\Throwable $e) {
            // TODO100 #59 (OPFOR124-03): create gagal setelah file logo
            // ditulis — hapus file baru sesi ini saja (bukan logoUrl yang
            // diteruskan pengguna), lalu lempar ulang apa adanya.
            if (($data['logoUrl'] ?? null) !== $submittedLogoUrl) {
                $this->logoStorage->deleteManagedLogo($data['logoUrl'] ?? null);
            }
            throw $e;
        }

        return response()->json(new PartnerResource($partner), 201);
    }

    /**
     * DELETE /api/partners/{id} (admin) -> 204
     */
    public function destroy(string $id): JsonResponse
    {
        $partner = Partner::query()->findOrFail($id);
        // wave-17 H4-H5: hapus record dulu, lalu file logo.
        $partner->delete();
        $this->logoStorage->deleteManagedLogo($partner->logo_url);

        return response()->json(null, 204);
    }
}
