<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PartnerResource;
use App\Models\Partner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerController extends Controller
{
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
            'logoUrl' => ['nullable', 'string', 'max:500', 'regex:/^(https?:\/\/|\/images\/)/i'],
        ]);

        $partner = Partner::createFromInput($data);

        return response()->json(new PartnerResource($partner), 201);
    }

    /**
     * DELETE /api/partners/{id} (admin) -> 204
     */
    public function destroy(string $id): JsonResponse
    {
        $partner = Partner::query()->findOrFail($id);
        $partner->delete();

        return response()->json(null, 204);
    }
}
