<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InquiryResource;
use App\Models\Inquiry;
use App\Rules\NotDisposableEmail;
use App\Services\IdentifierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pesan kontak admisi.
 *
 * Keamanan: `id` dan `status` awal ("new") ditentukan server, bukan dari body.
 */
class InquiryController extends Controller
{
    public function __construct(private readonly IdentifierService $ids)
    {
    }

    /**
     * POST /api/inquiries (publik) -> Inquiry
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', new NotDisposableEmail],
            'topic' => ['sometimes', 'nullable', 'string', 'max:100'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        $inquiry = Inquiry::create([
            'id' => $this->ids->makeInquiryId(),
            'full_name' => trim((string) $data['name']),
            'email' => strtolower(trim((string) $data['email'])),
            'topic' => trim((string) ($data['topic'] ?? '')),
            'message' => trim((string) $data['message']),
            'status' => Inquiry::STATUS_NEW,
        ]);

        return response()->json(new InquiryResource($inquiry), 201);
    }

    /**
     * GET /api/inquiries (admin) -> Inquiry[]
     */
    public function index(): JsonResponse
    {
        $inquiries = Inquiry::query()->orderByDesc('created_at')->get();

        return response()->json(InquiryResource::collection($inquiries));
    }

    /**
     * PATCH /api/inquiries/{id} (admin) — body { status } -> Inquiry
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Inquiry::STATUSES)],
        ]);

        $inquiry = Inquiry::query()->whereKey($id)->firstOrFail();
        $inquiry->status = $data['status'];
        $inquiry->save();

        return response()->json(new InquiryResource($inquiry->refresh()));
    }
}
