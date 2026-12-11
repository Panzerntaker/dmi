<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PartnerResource;
use App\Models\Partner;
use App\Services\PartnerLogoStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
